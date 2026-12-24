<?php
require_once __DIR__ . '/class-create-evidence.php';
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
    private float $monotonicDeadline = 0;
    private ?array $lease = null;
    // Reserve the configured transport timeout before entering a write.
    private const WRITE_WINDOW = 20;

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
        if ($this->lease !== null) { return; }
        try {
            if (! get_option(self::ENABLED, false)) { return; }
            if (! $this->acquireLease()) { return; }
            $report = $this->syncLocked(new Maruderm_Eva_Order_Client(), false);
            $state = $this->readStateOption(self::STATE);
            foreach ($report['orders'] as $row) {
                if (in_array($row['action'], ['review', 'error'], true)) {
                    $state['review'][$row['eva']] = $row;
                } else { unset($state['review'][$row['eva']]); }
            }
            unset($state['error']);
            $state['checked_at'] = gmdate('c');
            if (self::cleanRun($report)) { $state['last_verified_sync_at'] = $state['checked_at']; }
            $state['last_run'] = $report;
            $this->persistPending($state);
        } catch (Throwable $e) {
            // This is one callback in a shared cron hook. Preflight failures,
            // state reporting failures and cleanup failures must not stop peers.
            $this->logRunFailure($e);
            try {
                // A former owner must not overwrite the successor's state.
                if ($this->ownsLease()) {
                    $state = $this->readStateOption(self::STATE);
                    $state['error'] = $e->getMessage();
                    $this->persistPending($state);
                }
            } catch (Throwable $stateError) {
                $this->logRunFailure($stateError);
            }
        } finally {
            try { $this->releaseLease(); }
            catch (Throwable $releaseError) { $this->logRunFailure($releaseError); }
        }
    }

    private function logRunFailure(Throwable $error): void
    {
        try { wc_get_logger()->error($error->getMessage(), ['source' => self::LOG]); }
        catch (Throwable $logError) { error_log('EVA order sync: blocked; WooCommerce logger unavailable'); }
    }

    /** Preview performs reads only. Writes are followed by read-back; failed writes are never retried in the same run. */
    public function sync(object $client, bool $preview = true): array
    {
        if ($preview) { return $this->syncLocked($client, true); }
        if ($this->lease !== null) { throw new RuntimeException('EVA: синхронізація вже виконується'); }
        try {
            if (! $this->acquireLease()) { throw new RuntimeException('EVA: синхронізація вже виконується'); }
            return $this->syncLocked($client, false);
        } finally { $this->releaseLease(); }
    }

    private function syncLocked(object $client, bool $preview): array
    {
        $this->deadline = microtime(true) + 170;
        $this->monotonicDeadline = hrtime(true) / 1e9 + 170;
        $since = (string) get_option(self::SINCE, '');
        if (strtotime($since) === false || $since === '') { throw new RuntimeException('Не задано дату початку імпорту EVA'); }
        if (! $preview) { $this->assertLease(); }
        $state = $this->readStateOption(self::STATE);
        $links = $this->readStateOption(self::LINKS);
        $report = ['preview' => $preview, 'orders' => []];
        $collectionInterrupted = false;

        $cursor = max(strtotime($since), (int) ($state['eva_cursor'] ?? 0) - self::OVERLAP);
        $retry = array_keys($state['retry'] ?? []);
        $scan = $this->changedOrders($client, $cursor);
        $holds = $state['import_holds'] ?? [];
        $reviews = array_key_exists('creation_reviews', $state) ? $state['creation_reviews'] : [];
        if (! is_array($reviews)) { throw new RuntimeException('Некоректний стан перевірки створення KeyCRM'); }
        $state['creation_reviews'] = $reviews;
        // Persist enumerated work separately from the committed cursor. A later complete
        // scan must still handle these IDs even if they no longer appear in its listing.
        $pending = $state['collection_pending'] ?? [];
        if (! is_array($pending)) { throw new RuntimeException('Некоректний стан черги EVA'); }
        foreach (array_keys($pending) as $id) {
            if ($pending[$id] !== true || (string) $id === '') { throw new RuntimeException('Некоректний стан черги EVA'); }
        }
        $pending = array_diff_key($pending + $scan['ids'], $holds, $reviews);
        $state['collection_pending'] = $pending;
        $report['discovery_incomplete'] = ! $scan['complete'];
        $report['creation_review_pending'] = $reviews !== [];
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
        $heldQueue = $this->importHoldQueue(array_diff_key($holds, $reviews), $links, (string) ($state['import_hold_after'] ?? ''));
        $reviewQueue = $this->importHoldQueue($reviews, [], (string) ($state['creation_review_after'] ?? ''));
        $freshQueue = array_filter(array_unique(array_merge($retry, array_keys($pending))),
            static fn($id) => ! isset($holds[$id]) && ! array_key_exists($id, $reviews));
        // Before any side-effecting call, persist all unattempted fresh/retry work.
        $state['collection_pending'] = array_fill_keys($freshQueue, true);
        if (! $preview) { $this->persistPending($state); }
        // Always admit fresh/retry work first; a historical hold cannot consume more than a small rotating batch.
        $queue = array_merge($freshQueue, $heldQueue, $reviewQueue);
        $heldRechecks = array_fill_keys($heldQueue, true);
        $crmManual = null;
        foreach ($queue as $evaId) {
            $evaId = (string) $evaId;
            if ($this->outOfTime()) { break; }
            if (! $preview) { $this->assertLease(); }
            // A create attempt has its own read-only review lane. Never regenerate the
            // expectation from a changed EVA order or blindly POST again, even if missing.
            if (array_key_exists($evaId, $state['creation_reviews'])) {
                $state['creation_review_after'] = $evaId;
                $row = ['eva' => $evaId];
                try {
                    $crmId = $this->verifyCreationReview($client, $evaId, $state, $preview);
                    if ((isset($links[$evaId]) && (int) $links[$evaId]['crm'] !== $crmId)
                        || $this->crmClaimedByOther($crmId, $evaId, $links, $state['creation_reviews'])) {
                        throw new RuntimeException($this->recordClaimConflict($state, $evaId, [$crmId], $links));
                    }
                    $links[$evaId] = ['crm' => $crmId, 'closed' => false];
                    // The original intent cannot disappear from a later state save until
                    // the positively verified link itself is durably recorded.
                    if (! $preview) { $this->persistLinks($links); }
                    unset($state['creation_reviews'][$evaId], $state['retry'][$evaId], $state['collection_pending'][$evaId]);
                    $row += ['crm' => $crmId, 'action' => $preview ? 'would_verify' : 'verified', 'reason' => 'Створення KeyCRM підтверджено'];
                } catch (Throwable $e) {
                    $row += ['action' => 'review', 'reason' => 'Створення KeyCRM не підтверджено: потрібна точна перевірка'];
                    if (in_array($e->getCode(), [401, 403, 429], true)) { $collectionInterrupted = true; }
                }
                $report['orders'][] = $row;
                if ($collectionInterrupted) { break; }
                continue;
            }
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
                    $crmId = (int) $existing['id'];
                    if ($this->crmClaimedByOther($crmId, $evaId, $links, $state['creation_reviews'])) {
                        $row += ['action' => 'review', 'reason' => $this->recordClaimConflict($state, $evaId, [$crmId], $links)];
                    } else {
                        $links[$evaId] = ['crm' => $crmId, 'closed' => false];
                        $row += ['crm' => $crmId, 'action' => 'linked', 'reason' => 'Знайдено за source_uuid'];
                    }
                } elseif ($cancelled) {
                    $row += ['action' => 'skipped', 'reason' => 'Скасовано на EVA до імпорту'];
                } else {
                    $candidates = [];
                    if ($hold === null || Maruderm_Eva_Order_Policy::sourceTracking($eva) !== '') {
                        // Keep claimed/reserved rows visible to the matching algorithm.
                        // The cached read is not ownership evidence: a prior queue item
                        // can claim a candidate since the read, and hiding that candidate
                        // would turn a collision into permission to create another order.
                        $crmManual ??= $this->manualCrmOrders($client);
                        $candidates = Maruderm_Eva_Order_Mapper::candidates($eva, $crmManual, $hold !== null);
                    }
                    $conflicts = array_values(array_filter($candidates,
                        fn($id) => $this->crmClaimedByOther((int) $id, $evaId, $links, $state['creation_reviews'])));
                    if ($conflicts) {
                        $row += ['action' => 'review', 'reason' => $this->recordClaimConflict($state, $evaId, $conflicts, $links)];
                    } elseif (count($candidates) > 1) {
                        throw new RuntimeException('Кілька замовлень KeyCRM схожі на це замовлення EVA');
                    } elseif ($candidates && count($this->reviewLinks($state['creation_reviews'])) !== count($state['creation_reviews'])) {
                        throw new RuntimeException('Непідтверджене створення KeyCRM: ручне зв’язування призупинено');
                    } elseif ($candidates) {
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
                                // A POST may add a new UUID-less/uncertain record after the
                                // cached manual list was fetched, even when its outcome is unknown.
                                $crmManual = null;
                                $crmId = $this->create($client, $payload, $state);
                                if ($this->crmClaimedByOther($crmId, $evaId, $links, $state['creation_reviews'])) {
                                    throw new RuntimeException($this->recordClaimConflict($state, $evaId, [$crmId], $links));
                                }
                                $links[$evaId] = ['crm' => $crmId, 'closed' => false];
                                $this->persistLinks($links);
                                unset($state['creation_reviews'][$evaId]);
                                $row += ['crm' => $crmId, 'action' => 'created', 'reason' => 'Створено в KeyCRM'];
                            }
                        }
                    }
                }
                unset($state['retry'][$evaId], $state['collection_pending'][$evaId]);
            } catch (Throwable $e) {
                if (array_key_exists($evaId, $state['creation_reviews'])) {
                    $row = array_merge($row, ['action' => 'review', 'reason' => 'Створення KeyCRM не підтверджено: потрібна точна перевірка']);
                    unset($state['retry'][$evaId]);
                } else {
                    $row = array_merge($row, ['action' => 'error', 'reason' => $e->getMessage()]);
                    $state['retry'][$evaId] = true;
                }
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
        $report['creation_review_pending'] = $state['creation_reviews'] !== [];
        if (! $preview) {
            if (! $report['budget_exhausted'] && ! $collectionInterrupted && ! $report['queue_incomplete'] && $scan['newest']) {
                $state['eva_cursor'] = max((int) ($state['eva_cursor'] ?? 0), $scan['newest']);
            }
            $this->persistLinks($links);
            $this->persistPending($state);
        }
        return $report;
    }

    private function persistLinks(array $links): void
    {
        $this->persistFencedOption(self::LINKS, $links);
    }

    private function persistPending(array $state): void
    {
        $this->persistFencedOption(self::STATE, $state);
    }

    /** Read the durable row independently of WordPress's persistent object cache. */
    private function readStateOption(string $name): array
    {
        global $wpdb;
        if (! in_array($name, [self::STATE, self::LINKS], true)) {
            throw new LogicException('Unsupported EVA state option');
        }
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
        if (! empty($wpdb->last_error)) { throw new RuntimeException('EVA: не вдалося прочитати стан'); }
        if ($raw === null) { return []; }
        if (! is_string($raw)) { throw new RuntimeException('EVA: некоректний стан'); }
        $value = @unserialize($raw, ['allowed_classes' => false]);
        if (! is_array($value) || ! hash_equals(maybe_serialize($value), $raw)) {
            throw new RuntimeException('EVA: некоректний стан');
        }
        return $value;
    }

    /**
     * A single InnoDB statement fences the write against the exact lease row.
     * A PHP precheck alone is not enough: a paused process could otherwise
     * overwrite a successor's intent before its postcheck notices lease loss.
     * FOR UPDATE is intended to lock the lease row through statement completion.
     * This SQL/isolation contract requires real-engine staging validation.
     */
    private function persistFencedOption(string $name, array $state): void
    {
        global $wpdb;
        if (! in_array($name, [self::STATE, self::LINKS], true)) {
            throw new LogicException('Unsupported EVA state option');
        }
        $this->assertLease();
        $this->assertFencedStore();
        $serialized = maybe_serialize($state);
        $sql = "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
                SELECT %s, %s, 'off' FROM {$wpdb->options} AS eva_lease
                WHERE eva_lease.option_name = %s
                  AND BINARY eva_lease.option_value = BINARY %s
                  AND UNIX_TIMESTAMP() < %d
                FOR UPDATE
                ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'off'";
        $result = $wpdb->query($wpdb->prepare($sql, $name, $serialized, self::LOCK, maybe_serialize($this->lease), $this->lease['expires']));
        // No ordinary update_option fallback, even on SQL or lease failure.
        if ($result === false) { throw new RuntimeException('EVA: не вдалося зберегти захищений стан'); }
        wp_cache_delete($name, 'options');
        // Existing installs may have autoloaded these rows, or cached their absence.
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        $this->assertLease();
        if ($this->readStateOption($name) !== $state) {
            throw new RuntimeException('EVA: не вдалося підтвердити захищений стан');
        }
    }

    /** Fail closed on unsupported storage: deployment must validate the actual DB contract. */
    private function assertFencedStore(): void
    {
        global $wpdb;
        $engine = $wpdb->get_var($wpdb->prepare(
            "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s", $wpdb->options));
        $autocommit = $wpdb->get_var("SELECT @@session.autocommit");
        // Autocommit alone does not rule out an explicit outer transaction.
        // Unknown capability is a release blocker, not permission to POST
        // after reading back an uncommitted intent on the same connection.
        $prior = $wpdb->suppress_errors(true);
        try { $inTransaction = $wpdb->get_var("SELECT @@session.in_transaction"); }
        finally { $wpdb->suppress_errors($prior); }
        $unique = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM (SELECT INDEX_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND NON_UNIQUE = 0
             GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME = 'option_name') = 1 AND MAX(SUB_PART IS NOT NULL) = 0) AS eva_unique",
            $wpdb->options));
        if ($engine !== 'InnoDB' || (string) $autocommit !== '1' || (string) $inTransaction !== '0' || (int) $unique < 1) {
            throw new RuntimeException('EVA: непідтримувана конфігурація сховища');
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
        $reviews = $state['creation_reviews'] ?? [];
        $reserved = array_column($this->reviewLinks($reviews), 'crm');
        $unknownReviewIdentity = count($reserved) !== count($reviews);
        $open = array_keys(array_filter(array_diff_key($links, $reviews),
            static fn($l) => empty($l['closed']) && ! in_array((int) ($l['crm'] ?? 0), $reserved, true)));
        sort($open);
        $start = (string) ($state['reconcile_after'] ?? '');
        $queue = array_merge(array_filter($open, fn($id) => strcmp((string) $id, $start) > 0), array_filter($open, fn($id) => strcmp((string) $id, $start) <= 0));
        $rows = [];
        foreach (array_slice($queue, 0, self::RECONCILE_BATCH) as $evaId) {
            $evaId = (string) $evaId;
            if ($this->outOfTime()) { break; }
            if (! $preview) { $this->assertLease(); }
            $crmId = (int) $links[$evaId]['crm'];
            $row = ['eva' => $evaId, 'crm' => $crmId];
            try {
                for ($step = 0; $step < 2; $step++) {
                    [$crm, $eva] = $this->pair($client, $crmId, $evaId);
                    if ($unknownReviewIdentity && (string) ($crm['source_uuid'] ?? '') === '') {
                        // A UUID-less manually linked CRM order cannot be distinguished
                        // from an unresolved create whose CRM identity was never returned.
                        $row += ['action' => 'review', 'reason' => 'Непідтверджене створення KeyCRM: ручний зв’язок потребує перевірки'];
                        break;
                    }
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
            $this->assertDispatch();
            $client->eva('PATCH', '/orders/' . rawurlencode($evaId) . '/status', $body, fn() => $this->assertDispatch());
            $verified = $client->eva('GET', '/orders/' . rawurlencode($evaId))['data'];
            if ((int) ($verified['status'] ?? 0) !== $decision['target']) {
                throw new RuntimeException('Статус EVA не підтверджено після запису');
            }
        } else {
            $this->assertDispatch();
            $client->crm('PUT', '/order/' . $crmId, ['status_id' => $decision['target']], fn() => $this->assertDispatch());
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
        $this->assertDispatch();
        $client->crm('PUT', '/order/' . $crmId . '/payment/' . (int) $payment['id'], ['status' => 'paid', 'payment_date' => gmdate('Y-m-d H:i:s')], fn() => $this->assertDispatch());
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
        $list = $client->crm('GET', '/order?limit=50&filter[source_id]=' . Maruderm_Eva_Order_Policy::SOURCE_ID . '&filter[source_uuid]=' . rawurlencode($evaId) . '&page=1');
        $rows = $list['data'] ?? null;
        // An exact unique identity must fit in a single complete page. Missing or
        // contradictory pagination, unfiltered rows or multiple results are not absence.
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 1
            || Maruderm_Eva_Create_Evidence::positiveInt($list['last_page'] ?? null) !== 1
            || (array_key_exists('current_page', $list) && Maruderm_Eva_Create_Evidence::positiveInt($list['current_page']) !== 1)
            || (array_key_exists('total', $list) && ! (is_int($list['total']) || is_string($list['total'])))
            || (array_key_exists('total', $list) && (string) $list['total'] !== (string) count($rows))) {
            throw new RuntimeException('Неоднозначний або неповний пошук KeyCRM за source_uuid');
        }
        if ($rows === []) { return null; }
        $order = $rows[0];
        if (! is_array($order) || ($order['source_uuid'] ?? null) !== $evaId
            || Maruderm_Eva_Create_Evidence::positiveInt($order['source_id'] ?? null) !== Maruderm_Eva_Order_Policy::SOURCE_ID
            || Maruderm_Eva_Create_Evidence::positiveInt($order['id'] ?? null) === null) {
            throw new RuntimeException('Невідповідність ідентифікатора при пошуку KeyCRM');
        }
        return $order;
    }

    /** IDs with unresolved create verification may not be adopted under another source ID. */
    private function reviewLinks(array $reviews): array
    {
        $reserved = [];
        foreach ($reviews as $id => $review) {
            $crm = is_array($review) ? Maruderm_Eva_Create_Evidence::positiveInt($review['crm_id'] ?? null) : null;
            if ($crm !== null) { $reserved[$id] = ['crm' => $crm, 'closed' => false]; }
        }
        return $reserved;
    }

    /** Ownership is live run state, never inferred from a source-wide cached listing. */
    private function crmClaimedByOther(int $crmId, string $evaId, array $links, array $reviews): bool
    {
        foreach ([$links, $this->reviewLinks($reviews)] as $claims) {
            foreach ($claims as $id => $link) {
                if ((string) $id !== $evaId && (int) ($link['crm'] ?? 0) === $crmId) { return true; }
            }
        }
        return false;
    }

    /** Hold the competing source and any existing links until exact tracking/identity evidence resolves them. */
    private function recordClaimConflict(array &$state, string $evaId, array $crmIds, array $links): string
    {
        $reason = 'Замовлення KeyCRM вже пов’язано або зарезервовано для іншого замовлення EVA';
        self::recordImportHold($state, $evaId, $reason);
        foreach ($links as $id => $link) {
            if ((string) $id !== $evaId && in_array((int) ($link['crm'] ?? 0), $crmIds, true)) {
                self::recordImportHold($state, (string) $id, $reason);
            }
        }
        return $reason;
    }

    private function manualCrmOrders(object $client): array
    {
        $orders = [];
        for ($page = 1; $page <= 5; $page++) {
            $list = $client->crm('GET', '/order?limit=50&page=' . $page . '&filter[source_id]=' . Maruderm_Eva_Order_Policy::SOURCE_ID . '&include=shipping,products.offer,buyer');
            foreach ($list['data'] ?? [] as $order) {
                if ((int) ($order['status_id'] ?? 0) !== 19) { $orders[] = $order; }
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

    /** Persist immutable intent before POST. An uncertain attempt can only be read back. */
    private function create(object $client, array $payload, array &$state): int
    {
        $expected = Maruderm_Eva_Create_Evidence::expected($payload);
        $evaId = $expected['source_uuid'];
        if (array_key_exists($evaId, $state['creation_reviews'])) {
            throw new RuntimeException('Створення KeyCRM вже очікує підтвердження');
        }
        $this->assertDispatch();
        $state['creation_reviews'][$evaId] = ['expected' => $expected, 'since' => time()];
        $this->persistPending($state);
        $this->assertDispatch();
        $response = $client->crm('POST', '/order', $payload, fn() => $this->assertDispatch());
        if (array_key_exists('id', $response)) {
            $id = Maruderm_Eva_Create_Evidence::positiveInt($response['id']);
            if ($id === null) { throw new RuntimeException('Некоректний ідентифікатор створення KeyCRM'); }
            $state['creation_reviews'][$evaId]['crm_id'] = $id;
            $this->persistPending($state);
        }
        $id = $this->verifyCreationReview($client, $evaId, $state, false);
        wc_get_logger()->info(sprintf('EVA %s → KeyCRM #%d created', $evaId, $id), ['source' => self::LOG]);
        return $id;
    }

    /** Retry by exact original identity and expectation. No provider mutation or absence-to-POST fallback. */
    private function verifyCreationReview(object $client, string $evaId, array &$state, bool $preview): int
    {
        $review = $state['creation_reviews'][$evaId] ?? null;
        $expected = is_array($review) ? ($review['expected'] ?? null) : null;
        if (! is_array($expected) || ($expected['source_uuid'] ?? null) !== $evaId
            || ($expected['source_id'] ?? null) !== Maruderm_Eva_Order_Policy::SOURCE_ID) {
            throw new RuntimeException('Немає точних доказів створення KeyCRM');
        }
        $known = Maruderm_Eva_Create_Evidence::positiveInt($review['crm_id'] ?? null);
        if (array_key_exists('crm_id', $review) && $known === null) { throw new RuntimeException('Некоректний ідентифікатор створення KeyCRM'); }
        $found = $this->crmBySourceUuid($client, $evaId);
        if (! $found) { throw new RuntimeException('Замовлення KeyCRM не знайдено після створення'); }
        $id = Maruderm_Eva_Create_Evidence::positiveInt($found['id']);
        if ($id === null || ($known !== null && $known !== $id)) {
            throw new RuntimeException('Невідповідність ідентифікатора створення KeyCRM');
        }
        if ($known === null) {
            $state['creation_reviews'][$evaId]['crm_id'] = $id;
            if (! $preview) { $this->persistPending($state); }
        }
        $verified = $client->crm('GET', '/order/' . $id . '?include=products.offer');
        if (! Maruderm_Eva_Create_Evidence::matches($expected, $verified, $id)) {
            throw new RuntimeException('Замовлення KeyCRM створено з розбіжностями: потрібна точна перевірка');
        }
        return $id;
    }

    private function outOfTime(): bool
    {
        return microtime(true) >= $this->deadline || hrtime(true) / 1e9 >= $this->monotonicDeadline;
    }

    private function acquireLease(): bool
    {
        if ($this->lease !== null) { return false; }
        global $wpdb;
        $this->assertFencedStore();
        $dbNow = $wpdb->get_var("SELECT UNIX_TIMESTAMP()");
        if (! empty($wpdb->last_error) || (! is_string($dbNow) && ! is_int($dbNow)) || ! ctype_digit((string) $dbNow)
            || (int) $dbNow <= 0 || (int) $dbNow > PHP_INT_MAX - 240) {
            throw new RuntimeException('EVA: не вдалося перевірити час сховища');
        }
        $lock = ['owner' => wp_generate_uuid4(), 'expires' => (int) $dbNow + 240];
        $raw = $this->leaseValue();
        if ($raw !== null) {
            $old = @unserialize($raw, ['allowed_classes' => false]);
            if (is_array($old) && is_string($old['owner'] ?? null) && is_int($old['expires'] ?? null)
                && $old['expires'] > 0 && hash_equals($raw, maybe_serialize($old))) {
                $this->expireLease($old);
            }
        }
        // WP add_option uses an ON DUPLICATE KEY UPDATE; contention must
        // never overwrite a successor. Insert-only under the unique option_name.
        $inserted = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::LOCK, maybe_serialize($lock)));
        if ($inserted !== 1) { return false; }
        $this->lease = $lock;
        wp_cache_delete(self::LOCK, 'options');
        wp_cache_delete('notoptions', 'options');
        if (! $this->ownsLease()) { $this->releaseLease(); return false; }
        return true;
    }

    private function releaseLease(): void
    {
        $lock = $this->lease;
        $this->lease = null;
        if ($lock !== null) { $this->unlock($lock); }
    }

    /** Read the actual option row, not a possibly stale persistent object cache. */
    private function leaseValue(): ?string
    {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK));
        return empty($wpdb->last_error) && is_string($value) ? $value : null;
    }

    private function ownsLease(int $reserve = 0): bool
    {
        global $wpdb;
        if ($this->lease === null || $this->lease['expires'] <= time() + $reserve) { return false; }
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s AND UNIX_TIMESTAMP() < %d",
            self::LOCK, $this->lease['expires'] - $reserve));
        return empty($wpdb->last_error) && is_string($value) && hash_equals(maybe_serialize($this->lease), $value);
    }

    private function assertLease(): void
    {
        if (! $this->ownsLease()) { throw new RuntimeException('EVA: право синхронізації втрачено'); }
    }

    /** Check both before durable intent and at the last transport dispatch point. */
    private function assertDispatch(): void
    {
        if (! $this->ownsLease(self::WRITE_WINDOW)) { throw new RuntimeException('EVA: право синхронізації втрачено або спливає'); }
        $this->assertFencedStore();
        if (! $this->ownsLease(self::WRITE_WINDOW)) { throw new RuntimeException('EVA: право синхронізації втрачено або спливає'); }
        if (microtime(true) + self::WRITE_WINDOW >= $this->deadline
            || hrtime(true) / 1e9 + self::WRITE_WINDOW >= $this->monotonicDeadline
            || time() + self::WRITE_WINDOW >= $this->lease['expires']) {
            throw new RuntimeException('EVA: недостатньо часу для безпечного запису');
        }
    }

    private static function cleanRun(mixed $report): bool
    {
        return self::completedObservedRun($report)
            && (! array_key_exists('creation_review_pending', $report) || $report['creation_review_pending'] === false)
            && ! in_array('error', array_column($report['orders'], 'action'), true);
    }

    private static function completedObservedRun(mixed $report): bool
    {
        if (! is_array($report) || ($report['preview'] ?? null) !== false || ! is_array($report['orders'] ?? null)
            || ! array_is_list($report['orders'])) { return false; }
        if (array_key_exists('creation_review_pending', $report) && ! is_bool($report['creation_review_pending'])) { return false; }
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
        $reviews = array_key_exists('creation_reviews', $state) ? $state['creation_reviews'] : [];
        $dates = $state['import_hold_since'] ?? [];
        if (! is_array($reviews) || (array_key_exists('import_holds', $state) && ! is_array($holds))) { $holds = null; }
        elseif (is_array($holds) || $reviews !== []) {
            $holds = is_array($holds) ? $holds : [];
            if (! is_array($dates)) { $dates = []; }
            foreach ($reviews as $id => $review) {
                $started = is_array($review) ? ($review['since'] ?? null) : null;
                if (array_key_exists($id, $holds)) {
                    $prior = $dates[$id] ?? null;
                    $started = is_int($prior) && is_int($started) ? min($prior, $started) : null;
                }
                $holds[$id] = true;
                // Unknown original age remains unknown, not a newly invented timestamp.
                $dates[$id] = $started;
            }
        }
        $oldest = null;
        if (is_array($holds) && $holds !== []) {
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
        $creationReviews = is_array($state['creation_reviews'] ?? null) ? count($state['creation_reviews']) : null;
        $warning = ! empty($state['review']) || ! empty($state['error']) || $discoveryIncomplete || ! empty($state['creation_reviews']);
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
            . ' · Непідтверджене створення KeyCRM: ' . ($creationReviews ?? 'невідомо')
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

    /** Only the database can determine whether a different owner's lease has expired. */
    private function expireLease(array $lock): void
    {
        global $wpdb;
        $removed = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = BINARY %s AND UNIX_TIMESTAMP() >= %d",
            self::LOCK, maybe_serialize($lock), $lock['expires']));
        if ($removed === false) { throw new RuntimeException('EVA: не вдалося перевірити прострочене право'); }
        if ($removed === 1) { wp_cache_delete(self::LOCK, 'options'); }
    }

    private function unlock(array $lock): void
    {
        global $wpdb;
        $removed = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND BINARY option_value = BINARY %s",
            self::LOCK, maybe_serialize($lock)));
        if ($removed === false) { throw new RuntimeException('EVA: не вдалося звільнити право синхронізації'); }
        if ($removed === 1) {
            wp_cache_delete(self::LOCK, 'options');
        }
    }
}
