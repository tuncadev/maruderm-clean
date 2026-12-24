<?php
/** Imports EVA orders into KeyCRM source 9 and keeps stages aligned, on the existing five-minute host runner. */
final class Maruderm_Eva_Order_Synchronizer
{
    public const ENABLED = 'maruderm_eva_order_sync_enabled';
    /** ISO-8601 UTC; EVA orders created earlier are never imported. Required before enabling. */
    public const SINCE = 'maruderm_eva_order_sync_since';
    public const STATE = 'maruderm_eva_order_sync_state';
    /** EVA order ID => ['crm' => KeyCRM ID, 'closed' => bool]. Authoritative for hand-entered orders without source_uuid. */
    public const LINKS = 'maruderm_eva_order_sync_links';
    /** Owner 2026-10-20: managers paste the KeyCRM TTN into EVA by hand, so pushing 11/12 to EVA is opt-in. */
    public const PUSH = 'maruderm_eva_order_sync_push_enabled';
    private const LOCK = 'maruderm_eva_order_sync_lock';
    private const LOG = 'maruderm-eva-order-sync';
    private const OVERLAP = 600;
    private const RECONCILE_BATCH = 20;
    private const IMPORT_HOLD_RECHECK_BATCH = 5;

    private float $deadline = 0;

    public function register(): void
    {
        add_action('maruderm_keycrm_sync_new_ttn_statuses', [$this, 'run'], 25);
        add_action('admin_notices', [$this, 'notice']);
        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('eva-orders preview', function () {
                WP_CLI::line(wp_json_encode($this->sync(new Maruderm_Eva_Order_Client(), true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            });
        }
    }

    public function run(): void
    {
        if (! get_option(self::ENABLED, false)) { return; }
        $lock = ['owner' => wp_generate_uuid4(), 'expires' => time() + 240];
        $old = get_option(self::LOCK);
        if (is_array($old) && ($old['expires'] ?? 0) < time()) { $this->unlock($old); }
        if (! add_option(self::LOCK, $lock, '', false)) { return; }
        try {
            $report = $this->sync(new Maruderm_Eva_Order_Client(), false);
            $state = get_option(self::STATE, []);
            foreach ($report['orders'] as $row) {
                if (in_array($row['action'], ['review', 'error'], true)) {
                    $state['review'][$row['eva']] = $row;
                } else { unset($state['review'][$row['eva']]); }
            }
            unset($state['error']);
            $state['checked_at'] = gmdate('c');
            if (self::cleanRun($report)) { $state['last_verified_sync_at'] = $state['checked_at']; }
            $state['last_run'] = $report;
            update_option(self::STATE, $state, false);
        } catch (Throwable $e) {
            $state = get_option(self::STATE, []);
            $state['error'] = $e->getMessage();
            update_option(self::STATE, $state, false);
            wc_get_logger()->error($e->getMessage(), ['source' => self::LOG]);
        } finally { $this->unlock($lock); }
    }

    /** Preview performs reads only. Writes are followed by read-back; failed writes are never retried in the same run. */
    public function sync(object $client, bool $preview = true): array
    {
        $this->deadline = microtime(true) + 170;
        $since = (string) get_option(self::SINCE, '');
        if (strtotime($since) === false || $since === '') { throw new RuntimeException('Не задано дату початку імпорту EVA'); }
        $state = get_option(self::STATE, []);
        $links = get_option(self::LINKS, []);
        $report = ['preview' => $preview, 'orders' => []];
        $collectionInterrupted = false;

        $cursor = max(strtotime($since), (int) ($state['eva_cursor'] ?? 0) - self::OVERLAP);
        $retry = array_keys($state['retry'] ?? []);
        $scan = $this->changedOrders($client, $cursor);
        $holds = $state['import_holds'] ?? [];
        // Persist enumerated work separately from the committed cursor. A later complete
        // scan must still handle these IDs even if they no longer appear in its listing.
        $pending = $state['collection_pending'] ?? [];
        if (! is_array($pending)) { throw new RuntimeException('Некоректний стан черги EVA'); }
        foreach (array_keys($pending) as $id) {
            if ($pending[$id] !== true || (string) $id === '') { throw new RuntimeException('Некоректний стан черги EVA'); }
        }
        $pending = array_diff_key($pending + $scan['ids'], $holds);
        $state['collection_pending'] = $pending;
        $report['discovery_incomplete'] = ! $scan['complete'];
        if (! $scan['complete']) {
            // Offset is diagnostic, not a safe continuation: provider order/snapshot
            // semantics are not established. Never advance or perform new actions.
            $state['discovery_progress'] = $scan['progress'];
            $report['discovery_reason'] = $scan['progress']['reason'];
            $report['queue_incomplete'] = $pending !== [];
            $report['budget_exhausted'] = $this->outOfTime();
            $report['collection_interrupted'] = $scan['interrupted'];
            if (! $preview) { $this->persistPending($state); }
            return $report;
        }
        unset($state['discovery_progress']);
        $heldQueue = $this->importHoldQueue($holds, $links, (string) ($state['import_hold_after'] ?? ''));
        $freshQueue = array_filter(array_unique(array_merge($retry, array_keys($pending))), static fn($id) => ! isset($holds[$id]));
        // Before any side-effecting call, persist all unattempted fresh/retry work.
        $state['collection_pending'] = array_fill_keys($freshQueue, true);
        if (! $preview) { $this->persistPending($state); }
        // Always admit fresh/retry work first; a historical hold cannot consume more than a small rotating batch.
        $queue = array_merge($freshQueue, $heldQueue);
        $heldRechecks = array_fill_keys($heldQueue, true);
        $crmUnlinked = null;
        foreach ($queue as $evaId) {
            $evaId = (string) $evaId;
            if ($this->outOfTime()) { break; }
            if (isset($heldRechecks[$evaId])) { $state['import_hold_after'] = $evaId; }
            if (isset($links[$evaId])) {
                $links[$evaId]['closed'] = false;
                unset($state['collection_pending'][$evaId]);
                continue;
            }
            $row = ['eva' => $evaId];
            try {
                $eva = $client->eva('GET', '/orders/' . rawurlencode($evaId))['data'];
                if ((string) ($eva['id'] ?? '') !== $evaId) { throw new RuntimeException('Невідповідність ідентифікатора EVA'); }
                if ((strtotime((string) ($eva['created'] ?? '')) ?: 0) < strtotime($since)) {
                    unset($state['retry'][$evaId], $state['collection_pending'][$evaId]);
                    continue;
                }
                $cancelled = in_array(Maruderm_Eva_Order_Policy::sourceStatus($eva), [Maruderm_Eva_Order_Policy::EVA_CANCELED_BUYER, Maruderm_Eva_Order_Policy::EVA_CANCELED_SELLER], true);
                if (! $cancelled && ($reason = Maruderm_Eva_Order_Policy::createHold($eva)) !== null) {
                    // Do not turn a previously shipped/ambiguous order into a New import on a later status regression.
                    self::recordImportHold($state, $evaId, $reason);
                }
                $hold = $state['import_holds'][$evaId] ?? null;
                $existing = $this->crmBySourceUuid($client, $evaId);
                if ($existing) {
                    $links[$evaId] = ['crm' => (int) $existing['id'], 'closed' => false];
                    $row += ['crm' => (int) $existing['id'], 'action' => 'linked', 'reason' => 'Знайдено за source_uuid'];
                } elseif ($cancelled) {
                    $row += ['action' => 'skipped', 'reason' => 'Скасовано на EVA до імпорту'];
                } else {
                    $candidates = [];
                    if ($hold === null || Maruderm_Eva_Order_Policy::sourceTracking($eva) !== '') {
                        $crmUnlinked ??= $this->unlinkedCrmOrders($client, $links);
                        $candidates = Maruderm_Eva_Order_Mapper::candidates($eva, $crmUnlinked, $hold !== null);
                    }
                    if (count($candidates) > 1) {
                        throw new RuntimeException('Кілька замовлень KeyCRM схожі на це замовлення EVA');
                    }
                    if ($candidates) {
                        $row += ['crm' => $candidates[0], 'action' => $preview ? 'would_adopt' : 'adopted', 'reason' => 'Замовлення внесено вручну'];
                        // Links persist only outside preview; the in-memory link lets preview show the follow-up decision.
                        $links[$evaId] = ['crm' => $candidates[0], 'closed' => false];
                    } elseif ($hold !== null) {
                        $row += ['action' => 'review', 'reason' => $hold];
                    } else {
                        $offers = $this->offers($client, $eva);
                        $payload = Maruderm_Eva_Order_Mapper::payload($eva, $offers);
                        if ($preview) {
                            $row += ['action' => 'would_create', 'reason' => 'Нове замовлення EVA', 'skus' => array_column($payload['products'], 'sku')];
                        } else {
                            // Offer discovery can take time. Re-read the exact EVA order before the side-effecting POST.
                            $fresh = $client->eva('GET', '/orders/' . rawurlencode($evaId))['data'];
                            if ((string) ($fresh['id'] ?? '') !== $evaId) { throw new RuntimeException('Невідповідність ідентифікатора EVA'); }
                            $reason = Maruderm_Eva_Order_Policy::createHold($fresh);
                            if ($reason !== null) {
                                self::recordImportHold($state, $evaId, $reason);
                                $row += ['action' => 'review', 'reason' => $reason];
                            } elseif (Maruderm_Eva_Order_Mapper::payload($fresh, $offers) !== $payload) {
                                throw new RuntimeException('Замовлення змінилося під час перевірки; повторна перевірка наступним запуском');
                            } else {
                                $crmId = $this->create($client, $payload);
                                $links[$evaId] = ['crm' => $crmId, 'closed' => false];
                                $row += ['crm' => $crmId, 'action' => 'created', 'reason' => 'Створено в KeyCRM'];
                            }
                        }
                    }
                }
                unset($state['retry'][$evaId], $state['collection_pending'][$evaId]);
            } catch (Throwable $e) {
                $row = array_merge($row, ['action' => 'error', 'reason' => $e->getMessage()]);
                $state['retry'][$evaId] = true;
                // Attempted failures already have durable retry ownership at final save.
                // Unattempted successors stay in the separately persisted pending queue.
                unset($state['collection_pending'][$evaId]);
                if (in_array($e->getCode(), [401, 403, 429], true)) {
                    $report['orders'][] = $row;
                    $collectionInterrupted = true;
                    break;
                }
            }
            $report['orders'][] = $row;
        }

        if (! $collectionInterrupted && ! $this->outOfTime()) {
            $report['orders'] = array_merge($report['orders'], $this->reconcile($client, $links, $state, $preview, $collectionInterrupted));
        }
        $report['budget_exhausted'] = $this->outOfTime();
        $report['collection_interrupted'] = $collectionInterrupted;
        $report['queue_incomplete'] = $state['collection_pending'] !== [];
        if (! $preview) {
            if (! $report['budget_exhausted'] && ! $collectionInterrupted && ! $report['queue_incomplete'] && $scan['newest']) {
                $state['eva_cursor'] = max((int) ($state['eva_cursor'] ?? 0), $scan['newest']);
            }
            update_option(self::LINKS, $links, false);
            if (get_option(self::LINKS, []) !== $links) {
                // Pending state and old cursor remain available for source_uuid recovery.
                throw new RuntimeException('Не вдалося зберегти зв’язки EVA');
            }
            $this->persistPending($state);
        }
        return $report;
    }

    /** Persist and verify before work; false from update_option also means unchanged. */
    private function persistPending(array $state): void
    {
        update_option(self::STATE, $state, false);
        if (get_option(self::STATE, []) !== $state) {
            throw new RuntimeException('Не вдалося зберегти стан черги EVA');
        }
    }

    private static function recordImportHold(array &$state, string $id, string $reason): void
    {
        if (isset($state['import_holds'][$id])) { return; }
        $state['import_holds'][$id] = $reason;
        $state['import_hold_since'][$id] = time();
    }

    /** @return list<string> Unlinked holds, rotated independently of the EVA incremental cursor. */
    private function importHoldQueue(array $holds, array $links, string $after): array
    {
        $ids = array_map('strval', array_keys(array_diff_key($holds, $links)));
        sort($ids, SORT_STRING);
        $later = array_filter($ids, static fn(string $id) => strcmp($id, $after) > 0);
        $earlier = array_filter($ids, static fn(string $id) => strcmp($id, $after) <= 0);
        return array_slice(array_merge($later, $earlier), 0, self::IMPORT_HOLD_RECHECK_BATCH);
    }

    private function reconcile(object $client, array &$links, array &$state, bool $preview, bool &$collectionInterrupted): array
    {
        $open = array_keys(array_filter($links, fn($l) => empty($l['closed'])));
        sort($open);
        $start = (string) ($state['reconcile_after'] ?? '');
        $queue = array_merge(array_filter($open, fn($id) => strcmp((string) $id, $start) > 0), array_filter($open, fn($id) => strcmp((string) $id, $start) <= 0));
        $rows = [];
        foreach (array_slice($queue, 0, self::RECONCILE_BATCH) as $evaId) {
            $evaId = (string) $evaId;
            if ($this->outOfTime()) { break; }
            $crmId = (int) $links[$evaId]['crm'];
            $row = ['eva' => $evaId, 'crm' => $crmId];
            try {
                for ($step = 0; $step < 2; $step++) {
                    [$crm, $eva] = $this->pair($client, $crmId, $evaId);
                    $decision = Maruderm_Eva_Order_Policy::decide($crm, $eva);
                    if (isset($state['import_holds'][$evaId])) {
                        $evaTtn = Maruderm_Eva_Order_Policy::sourceTracking($eva);
                        $crmTtn = trim((string) ($crm['shipping']['tracking_code'] ?? ''));
                        if ($decision['action'] !== 'matched' || $evaTtn === '' || $crmTtn === '' || ! hash_equals($evaTtn, $crmTtn)) {
                            $row += ['action' => 'review', 'reason' => $state['import_holds'][$evaId]];
                            break;
                        }
                        unset($state['import_holds'][$evaId], $state['import_hold_since'][$evaId]);
                    }
                    if ($decision['action'] === 'push_eva' && ! get_option(self::PUSH, false)) {
                        $decision = ['target' => null, 'action' => 'manual', 'reason' => 'Оновіть статус на EVA вручну: ' . $decision['reason']];
                    }
                    $row = ['eva' => $evaId, 'crm' => $crmId, 'eva_status' => (int) $eva['status'], 'crm_status' => (int) $crm['status_id']] + $decision;
                    if ($preview || ! in_array($decision['action'], ['push_eva', 'cancel_crm'], true)) { break; }
                    $this->apply($client, $crmId, $evaId, $crm, $eva, $decision);
                    $row['action'] = $decision['action'] === 'push_eva' ? 'eva_updated' : 'crm_updated';
                }
                if (in_array($row['action'], ['matched', 'waiting', 'manual'], true) && Maruderm_Eva_Order_Policy::codReceipt($crm)) {
                    $row['payment'] = $preview ? 'would_mark_paid' : $this->markPaid($client, $crmId, $evaId, $crm);
                }
                // Completed orders stay queued until NovaPay's COD receipt is recorded.
                $paid = ! array_filter($crm['payments'] ?? [], fn($p) => ! in_array($p['status'] ?? '', ['paid', 'canceled'], true));
                if ($row['action'] === 'matched' && ((int) $crm['status_id'] === 19 || ((int) $crm['status_id'] === 12 && ($paid || ($row['payment'] ?? '') === 'paid')))) {
                    $links[$evaId]['closed'] = true;
                }
            } catch (Throwable $e) {
                $row = array_merge($row, ['action' => 'error', 'reason' => $e->getMessage()]);
                if (in_array($e->getCode(), [401, 403, 429], true)) {
                    $rows[] = $row;
                    $collectionInterrupted = true;
                    break;
                }
            }
            $rows[] = $row;
            $state['reconcile_after'] = $evaId;
        }
        return $rows;
    }

    /** Re-reads both orders immediately before writing and verifies the result afterwards. */
    private function apply(object $client, int $crmId, string $evaId, array $crm, array $eva, array $decision): void
    {
        [$freshCrm, $freshEva] = $this->pair($client, $crmId, $evaId);
        if (($freshCrm['status_id'] ?? null) !== ($crm['status_id'] ?? null) || ($freshEva['status'] ?? null) !== ($eva['status'] ?? null)
            || Maruderm_Eva_Order_Policy::decide($freshCrm, $freshEva) !== $decision) {
            throw new RuntimeException('Замовлення змінилося під час перевірки; повторна перевірка наступним запуском');
        }
        if ($decision['action'] === 'push_eva') {
            $body = ['status' => $decision['target']];
            if (! empty($decision['tracking_number'])) { $body['tracking_number'] = $decision['tracking_number']; }
            $client->eva('PATCH', '/orders/' . rawurlencode($evaId) . '/status', $body);
            $verified = $client->eva('GET', '/orders/' . rawurlencode($evaId))['data'];
            if ((int) ($verified['status'] ?? 0) !== $decision['target']) {
                throw new RuntimeException('Статус EVA не підтверджено після запису');
            }
        } else {
            $client->crm('PUT', '/order/' . $crmId, ['status_id' => $decision['target']]);
            $verified = $client->crm('GET', '/order/' . $crmId);
            if ((int) ($verified['status_id'] ?? 0) !== $decision['target']) {
                throw new RuntimeException('Статус KeyCRM не підтверджено після запису');
            }
        }
        wc_get_logger()->info(sprintf('EVA %s / KeyCRM #%d: %s → %d', $evaId, $crmId, $decision['action'], $decision['target']), ['source' => self::LOG]);
    }

    /** Updates the single existing COD payment; never creates a payment or changes the fulfillment stage. */
    private function markPaid(object $client, int $crmId, string $evaId, array $crm): string
    {
        [$fresh] = $this->pair($client, $crmId, $evaId);
        $payment = Maruderm_Eva_Order_Policy::codReceipt($fresh);
        $expected = Maruderm_Eva_Order_Policy::codReceipt($crm);
        if (! $payment || (int) $payment['id'] !== (int) $expected['id'] || ($fresh['status_id'] ?? null) !== ($crm['status_id'] ?? null)) {
            throw new RuntimeException('Оплата змінилася під час перевірки; повторна перевірка наступним запуском');
        }
        $client->crm('PUT', '/order/' . $crmId . '/payment/' . (int) $payment['id'], ['status' => 'paid', 'payment_date' => gmdate('Y-m-d H:i:s')]);
        $verified = $client->crm('GET', '/order/' . $crmId . '?include=payments');
        $after = array_values(array_filter($verified['payments'] ?? [], fn($p) => (int) ($p['id'] ?? 0) === (int) $payment['id']));
        if (count($verified['payments'] ?? []) !== 1 || ($after[0]['status'] ?? '') !== 'paid') {
            throw new RuntimeException('Оплату KeyCRM не підтверджено після запису');
        }
        wc_get_logger()->info(sprintf('EVA %s / KeyCRM #%d: COD payment %d marked paid', $evaId, $crmId, (int) $payment['id']), ['source' => self::LOG]);
        return 'paid';
    }

    private function pair(object $client, int $crmId, string $evaId): array
    {
        $crm = $client->crm('GET', '/order/' . $crmId . '?include=shipping.lastHistory,payments');
        $eva = $client->eva('GET', '/orders/' . rawurlencode($evaId))['data'];
        $uuid = (string) ($crm['source_uuid'] ?? '');
        if ((int) ($crm['id'] ?? 0) !== $crmId || (int) ($crm['source_id'] ?? 0) !== Maruderm_Eva_Order_Policy::SOURCE_ID
            || ($uuid !== '' && $uuid !== $evaId) || (string) ($eva['id'] ?? '') !== $evaId) {
            throw new RuntimeException('Невідповідність зв’язку EVA і KeyCRM');
        }
        return [$crm, $eva];
    }

    /**
     * Uses the observed data/pagination.count envelope. No provider ordering or
     * snapshot guarantees are assumed for resuming an incomplete offset scan.
     */
    private function changedOrders(object $client, int $cursor): array
    {
        $ids = [];
        $newest = 0;
        $expected = null;
        $offset = 0;
        $result = static function (bool $complete, string $reason = '', bool $interrupted = false) use (&$ids, &$newest, &$expected, &$offset, $cursor): array {
            return [
                'ids' => $ids, 'newest' => $newest, 'complete' => $complete, 'interrupted' => $interrupted,
                'progress' => ['start_cursor' => $cursor, 'next_offset' => $offset,
                    'expected_count' => $expected, 'seen_count' => count($ids), 'reason' => $reason],
            ];
        };
        for ($pages = 0; $pages < 10; $pages++) {
            if ($this->outOfTime()) { return $result(false, 'budget_exhausted'); }
            try {
                $page = $client->eva('GET', '/orders?limit=100&offset=' . $offset . '&updated_from=' . rawurlencode(gmdate('Y-m-d\TH:i:s\Z', $cursor)));
            } catch (Throwable $e) {
                // Preserve the existing first-request failure handling. Once a page is
                // accepted, return partial evidence so its IDs can be durably retained.
                if ($offset === 0) { throw $e; }
                return $result(false, 'provider_interrupted', true);
            }
            // Trust only the collecting process's clock at response receipt. Provider
            // clock skew tolerance is not documented, so none is silently inferred.
            $collectedAt = microtime(true);
            $rows = $page['data'] ?? null;
            $rawCount = $page['pagination']['count'] ?? null;
            $count = is_int($rawCount) || is_string($rawCount)
                ? filter_var($rawCount, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;
            if (! is_array($rows) || ! array_is_list($rows) || $count === false
                || count($rows) > 100 || ($expected !== null && $expected !== $count)
                || $offset + count($rows) > $count) {
                return $result(false, 'invalid_pagination');
            }
            $expected = $count;
            $pageIds = [];
            $pageNewest = $newest;
            foreach ($rows as $order) {
                $id = is_array($order) && is_string($order['id'] ?? null) ? $order['id'] : '';
                $instant = is_array($order) ? ($order['updated'] ?? null) : null;
                [$updated, $reason] = self::discoveryUpdateInstant($instant, $cursor, $collectedAt);
                if ($updated === null) { return $result(false, $reason); }
                if ($id === '' || isset($ids[$id]) || isset($pageIds[$id])) {
                    return $result(false, 'invalid_or_duplicate_row');
                }
                $pageIds[$id] = true;
                $pageNewest = max($pageNewest, $updated);
            }
            $ids += $pageIds;
            $newest = $pageNewest;
            $offset += count($rows);
            if ($offset === $expected) { return $result(true); }
            if (count($rows) < 100) { return $result(false, 'premature_end'); }
        }
        return $result(false, 'page_limit');
    }

    /** @return array{0: ?int, 1: string} Absolute source instant or sanitized failure reason. */
    private static function discoveryUpdateInstant(mixed $instant, int $cursor, float $collectedAt): array
    {
        if (! is_string($instant) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $instant)) {
            return [null, 'invalid_or_duplicate_row'];
        }
        $parsed = date_parse($instant);
        $updated = strtotime($instant);
        if ($parsed['error_count'] !== 0 || $parsed['warning_count'] !== 0 || $updated === false || $updated <= 0) {
            return [null, 'invalid_or_duplicate_row'];
        }
        // Keep fractional seconds for bound checks even though the stored cursor uses seconds.
        $sourceInstant = $updated + (float) $parsed['fraction'];
        if ($sourceInstant < $cursor) { return [null, 'updated_before_cursor']; }
        if ($sourceInstant > $collectedAt) { return [null, 'future_updated_at']; }
        return [$updated, ''];
    }

    private function crmBySourceUuid(object $client, string $evaId): ?array
    {
        $list = $client->crm('GET', '/order?limit=50&filter[source_id]=' . Maruderm_Eva_Order_Policy::SOURCE_ID . '&filter[source_uuid]=' . rawurlencode($evaId));
        $matches = array_values(array_filter($list['data'] ?? [], fn($o) => (string) ($o['source_uuid'] ?? '') === $evaId
            && (int) ($o['source_id'] ?? 0) === Maruderm_Eva_Order_Policy::SOURCE_ID));
        if (count($matches) > 1) { throw new RuntimeException('Кілька замовлень KeyCRM з одним номером EVA'); }
        return $matches[0] ?? null;
    }

    private function unlinkedCrmOrders(object $client, array $links): array
    {
        $linked = array_flip(array_map(fn($l) => (int) $l['crm'], $links));
        $orders = [];
        for ($page = 1; $page <= 5; $page++) {
            $list = $client->crm('GET', '/order?limit=50&page=' . $page . '&filter[source_id]=' . Maruderm_Eva_Order_Policy::SOURCE_ID . '&include=shipping,products.offer,buyer');
            foreach ($list['data'] ?? [] as $order) {
                if (! isset($linked[(int) ($order['id'] ?? 0)]) && (int) ($order['status_id'] ?? 0) !== 19) { $orders[] = $order; }
            }
            if ($page >= (int) ($list['last_page'] ?? 1)) { break; }
        }
        return $orders;
    }

    private function offers(object $client, array $eva): array
    {
        $offers = [];
        foreach ($eva['items'] ?? [] as $item) {
            $sku = trim((string) ($item['article'] ?? ''));
            if ($sku === '' || isset($offers[$sku])) { continue; }
            $found = array_values(array_filter($client->crm('GET', '/offers?limit=5&include=product&filter[sku]=' . rawurlencode($sku))['data'] ?? [],
                fn($o) => (string) ($o['sku'] ?? '') === $sku && empty($o['is_archived'])));
            if (count($found) === 1) {
                $offers[$sku] = $found[0];
                $offers[$sku]['order_name_uk'] = $this->ukrainianName($sku);
            }
        }
        return $offers;
    }

    /** Resolve the published Ukrainian sellable by exact SKU, independently of the current admin language. */
    private function ukrainianName(string $sku): string
    {
        if (! function_exists('pll_get_post_language') || ! function_exists('wc_get_product')) {
            throw new RuntimeException('Для українських назв потрібні WooCommerce та Polylang');
        }
        $ids = get_posts(['post_type' => ['product', 'product_variation'], 'post_status' => 'publish',
            'fields' => 'ids', 'numberposts' => -1, 'suppress_filters' => true,
            'meta_query' => [['key' => '_sku', 'value' => $sku, 'compare' => '=']]]);
        $names = [];
        foreach ($ids as $id) {
            $product = wc_get_product($id);
            if (! $product instanceof WC_Product || trim($product->get_sku('edit')) !== $sku) { continue; }
            $parentId = $product->get_parent_id();
            if (pll_get_post_language($parentId ?: $id, 'slug') !== 'uk') { continue; }
            if ($parentId && get_post_status($parentId) !== 'publish') { continue; }
            $names[] = trim($product->get_name('edit'));
        }
        if (count($names) !== 1) {
            throw new RuntimeException('Немає однозначного українського товару WooCommerce за артикулом ' . $sku);
        }
        return $names[0];
    }

    /** KeyCRM rejects a duplicate source_uuid, and an uncertain outcome is resolved by the next run's lookup. */
    private function create(object $client, array $payload): int
    {
        $client->crm('POST', '/order', $payload);
        $created = $this->crmBySourceUuid($client, $payload['source_uuid']);
        if (! $created) { throw new RuntimeException('Замовлення KeyCRM не знайдено після створення'); }
        $verified = $client->crm('GET', '/order/' . (int) $created['id'] . '?include=products.offer');
        $skus = array_map(fn($p) => (string) ($p['offer']['sku'] ?? $p['sku'] ?? ''), $verified['products'] ?? []);
        sort($skus);
        $expected = array_column($payload['products'], 'sku');
        sort($expected);
        $names = array_map(fn($p) => [(string) ($p['offer']['sku'] ?? $p['sku'] ?? ''), (string) ($p['name'] ?? '')], $verified['products'] ?? []);
        $expectedNames = array_map(fn($p) => [$p['sku'], $p['name']], $payload['products']);
        sort($names);
        sort($expectedNames);
        if ($skus !== $expected || $names !== $expectedNames || abs((float) ($verified['grand_total'] ?? 0) - (float) $payload['payments'][0]['amount']) > 0.009) {
            throw new RuntimeException('Замовлення KeyCRM #' . (int) $created['id'] . ' створено з розбіжностями: перевірте вручну');
        }
        wc_get_logger()->info(sprintf('EVA %s → KeyCRM #%d created', $payload['source_uuid'], (int) $created['id']), ['source' => self::LOG]);
        return (int) $created['id'];
    }

    private function outOfTime(): bool
    {
        return microtime(true) > $this->deadline;
    }

    private static function cleanRun(mixed $report): bool
    {
        return self::completedObservedRun($report) && ! in_array('error', array_column($report['orders'], 'action'), true);
    }

    private static function completedObservedRun(mixed $report): bool
    {
        if (! is_array($report) || ($report['preview'] ?? null) !== false || ! is_array($report['orders'] ?? null)
            || ! array_is_list($report['orders'])) { return false; }
        foreach (['budget_exhausted', 'collection_interrupted', 'discovery_incomplete', 'queue_incomplete'] as $flag) {
            if (array_key_exists($flag, $report) && $report[$flag] !== false) { return false; }
        }
        foreach ($report['orders'] as $row) {
            if (! is_array($row) || ! is_string($row['action'] ?? null) || trim($row['action']) === '') { return false; }
        }
        return true;
    }

    /** The local queue and last clean check only. Missing/corrupt evidence remains unknown. */
    public static function healthSummary(mixed $state, int $now): array
    {
        $state = is_array($state) ? $state : [];
        $last = $state['last_verified_sync_at'] ?? (self::cleanRun($state['last_run'] ?? null) ? ($state['checked_at'] ?? null) : null);
        $verified = self::checkedTimestamp($last, $now);
        $holds = array_key_exists('import_holds', $state) ? $state['import_holds'] : ($verified !== null ? [] : null);
        $retry = array_key_exists('retry', $state) ? $state['retry'] : ($verified !== null ? [] : null);
        $oldest = null;
        if (is_array($holds) && $holds !== []) {
            $dates = $state['import_hold_since'] ?? [];
            $oldest = $now;
            foreach ($holds as $id => $_) {
                $started = is_array($dates) ? ($dates[$id] ?? null) : null;
                if (! is_int($started) || $started <= 0 || $started > $now) { $oldest = null; break; }
                $oldest = min($oldest, $started);
            }
        }
        return [
            'open_holds' => is_array($holds) ? count($holds) : null,
            'oldest_hold_age_seconds' => $oldest === null ? null : $now - $oldest,
            'retry_without_hold' => is_array($retry) && is_array($holds) ? count(array_diff_key($retry, $holds)) : null,
            'last_verified_sync_at' => $verified,
        ];
    }

    /** An observer needs the last completed attempt, even when that attempt recorded order errors. */
    public static function observerSummary(mixed $state, int $now): array
    {
        $report = is_array($state) ? ($state['last_run'] ?? null) : null;
        $hasObservation = self::completedObservedRun($report);
        return self::healthSummary($state, $now) + [
            'observed_sync_at' => $hasObservation ? self::checkedTimestamp($state['checked_at'] ?? null, $now) : null,
        ];
    }

    private static function checkedTimestamp(mixed $value, int $now): ?int
    {
        $at = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value)
            ? strtotime($value) : false;
        return $at !== false && $at > 0 && $at <= $now ? $at : null;
    }

    public function notice(): void
    {
        if (! current_user_can('manage_woocommerce')) { return; }
        $state = get_option(self::STATE, []);
        $state = is_array($state) ? $state : [];
        $discoveryIncomplete = isset($state['discovery_progress']);
        $pending = is_array($state['collection_pending'] ?? null) ? count($state['collection_pending']) : null;
        $warning = ! empty($state['review']) || ! empty($state['error']) || $discoveryIncomplete;
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $orders = in_array($screen->id ?? '', ['woocommerce_page_wc-orders', 'edit-shop_order'], true);
        if (! $warning && (! $orders || ! get_option(self::ENABLED, false))) { return; }
        $summary = self::healthSummary($state, time());
        $age = $summary['oldest_hold_age_seconds'];
        $oldest = $summary['open_holds'] === 0 ? 'немає' : ($age !== null ? intdiv($age, 60) . ' хв' : 'невідомо');
        $at = $summary['last_verified_sync_at'];
        $kind = $warning || ! empty($summary['open_holds']) || ! empty($summary['retry_without_hold']) ? 'warning' : 'info';
        echo '<div class="notice notice-' . $kind . '"><p><strong>EVA ↔ KeyCRM</strong> · ' . esc_html(
            'Призупинені імпорти: ' . ($summary['open_holds'] ?? 'невідомо')
            . ' · Найдавніший: ' . $oldest
            . ' · Повторні спроби без призупинення: ' . ($summary['retry_without_hold'] ?? 'невідомо')
            . ' · Необроблені виявлені замовлення: ' . ($pending ?? 'невідомо')
            . ($discoveryIncomplete ? ' · Неповний пошук EVA: автоматичну обробку призупинено' : '')
            . ' · Остання успішна перевірка: ' . ($at !== null ? gmdate('Y-m-d H:i:s', $at) . ' UTC' : 'невідомо')
        ) . '</p>';
        if (! $warning) { echo '</div>'; return; }
        echo '<ul>';
        foreach ($state['review'] ?? [] as $row) {
            $crm = empty($row['crm']) ? '' : ' / KeyCRM #' . $row['crm'];
            echo '<li>' . esc_html('EVA ' . $row['eva'] . $crm . ': ' . $row['reason']) . '</li>';
        }
        if (! empty($state['error'])) { echo '<li>' . esc_html($state['error']) . '</li>'; }
        echo '</ul></div>';
    }

    private function unlock(array $lock): void
    {
        global $wpdb;
        if ($wpdb->delete($wpdb->options, ['option_name' => self::LOCK, 'option_value' => maybe_serialize($lock)], ['%s', '%s'])) {
            wp_cache_delete(self::LOCK, 'options');
        }
    }
}
