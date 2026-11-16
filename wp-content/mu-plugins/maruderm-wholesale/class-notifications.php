<?php
namespace Maruderm\Wholesale;
defined('ABSPATH') || exit;

final class Notifications
{
    public const HOOK = 'maruderm_wholesale_notification_dispatch';

    public function __construct(
        private NotificationConfig $config,
        private NotificationQueue $queue,
        private UserLock $lock,
        private ?ApplicationStore $applications = null,
        private ?EnquiryRepository $enquiries = null,
        private ?QuoteRepository $quotes = null
    ) {}

    public function sources(ApplicationStore $applications, EnquiryRepository $enquiries, QuoteRepository $quotes): void
    {
        $this->applications = $applications;
        $this->enquiries = $enquiries;
        $this->quotes = $quotes;
        add_action(self::HOOK, [$this, 'dispatch']);
    }

    public function application(int $customerId, array $record): void
    {
        $status = $record['status'];
        if (! in_array($status, ApplicationStore::STATES, true)) {
            return;
        }
        $language = str_starts_with(get_user_locale($customerId), 'ru') ? 'ru' : 'uk';
        $event = ['customerId' => $customerId, 'sourceId' => $customerId,
            'revision' => $record['revision'], 'language' => $language, 'status' => $status,
            'recordedAt' => $status === 'pending' ? ($record['submittedAt'] ?? '') : ($record['reviewedAt'] ?? '')];
        foreach ($status === 'pending' ? ['application_staff', 'application_customer'] : ['decision_customer'] as $kind) {
            $this->capture(['kind' => $kind] + $event);
        }
    }

    public function enquiry(array $record): void
    {
        foreach (['enquiry_staff', 'enquiry_customer'] as $kind) {
            $this->capture(['kind' => $kind, 'customerId' => $record['customerId'], 'sourceId' => $record['id'],
                'revision' => 'submitted', 'status' => 'submitted', 'language' => $record['language'],
                'recordedAt' => $record['submittedAt']]);
        }
    }

    public function quote(array $record, array $enquiry): void
    {
        foreach ($record['versions'] as $version) {
            if ($version['status'] === 'sent') {
                $this->capture(['kind' => 'quote_customer', 'customerId' => $enquiry['customerId'],
                    'sourceId' => $enquiry['id'], 'revision' => (string) $version['version'],
                    'status' => 'sent', 'language' => $enquiry['language'], 'recordedAt' => $version['recordedAt']]);
            }
        }
    }

    private function capture(array $event): void
    {
        // Capturing must never roll back or obscure a committed application/enquiry/quote.
        try {
            $cutoff = $this->config->cutoff();
            $time = strtotime($event['recordedAt'] ?? '');
            if ($cutoff !== null && ($time === false || $time < $cutoff)) {
                return; // No accidental historical backfill at enablement.
            }
            $this->queue->capture($event, $this->config->ready());
        } catch (\Throwable) {
            $this->queue->unhealthy();
        }
    }

    public function dispatch(string $key, bool $manual = false): void
    {
        if ($manual && ! current_user_can(AccessPolicy::REVIEW)) {
            return;
        }
        $row = $this->queue->read($key);
        if ($row === null || ! $this->applications || ! $this->enquiries || ! $this->quotes) {
            return;
        }
        $this->lock->run((int) $row['event']['customerId'], function () use ($key, $manual): array {
            $row = $this->queue->read($key);
            if ($row === null || ! in_array($row['state'], $manual
                ? ['queued', 'disabled', 'failed', 'schedule_failed'] : ['queued'], true)) {
                return [];
            }
            if (! $this->config->ready()) {
                $this->queue->write($key, array_replace($row, ['state' => 'disabled']));
                return [];
            }
            $transportInvoked = false;
            try {
                $message = $this->message($row['event']);
                if ($message === null) {
                    $this->queue->write($key, array_replace($row, ['state' => 'suppressed']));
                    return [];
                }
                $row['state'] = 'submitting';
                ++$row['attempts'];
                // Durable fence BEFORE transport. Crash/uncertain write cannot auto-send twice.
                if (! $this->queue->write($key, $row)) {
                    return [];
                }
                $transportInvoked = true;
                $accepted = wp_mail($message['to'], $message['subject'], $message['body'], ['Content-Type: text/plain; charset=UTF-8']);
                $row['state'] = $accepted ? 'submitted' : 'failed';
                // wp_mail true means transport accepted only; NEVER evidence of inbox delivery.
                $this->queue->write($key, $row);
            } catch (\Throwable) {
                // The in-memory row may already say submitted when its receipt write throws.
                // Once transport was invoked, never turn an unknown/accepted attempt into a
                // retryable failure. A second storage exception leaves the durable fence intact.
                try {
                    $this->queue->write($key, array_replace($row, ['state' => $transportInvoked ? 'uncertain' : 'failed']));
                } catch (\Throwable) {
                    $this->queue->unhealthy();
                }
                // Raw provider/exception text can contain secrets and is never persisted.
            }
            return [];
        });
    }

    private function message(array $event): ?array
    {
        $at = strtotime($event['recordedAt']);
        if ($at === false || $at < $this->config->cutoff()) {
            return null;
        }
        $user = get_userdata($event['customerId']);
        $application = $this->applications->get($event['customerId']);
        if (! $user instanceof \WP_User || ! is_email($user->user_email) || is_wp_error($application)) {
            return null;
        }
        $kind = $event['kind'];
        $ru = $event['language'] === 'ru';
        $base = 'https://maruderm.sale' . ($ru ? '/ru' : '');
        $staff = str_ends_with($kind, '_staff');
        $to = $staff ? $this->config->value('MARUDERM_WHOLESALE_STAFF_EMAIL') : $user->user_email;
        if (str_starts_with($kind, 'application_') || $kind === 'decision_customer') {
            if (($application['revision'] ?? '') !== $event['revision'] || $application['status'] !== $event['status']) {
                return null; // A newer decision must not be contradicted by delayed mail.
            }
            $subject = match ($event['status']) {
                'pending' => $ru ? 'Заявка на оптовое сотрудничество получена' : 'Заявку на оптову співпрацю отримано',
                'approved' => $ru ? 'Оптовый доступ одобрен' : 'Оптовий доступ схвалено',
                'rejected' => $ru ? 'Решение по заявке на сотрудничество' : 'Рішення щодо заявки на співпрацю',
                'revoked' => $ru ? 'Оптовый доступ отозван' : 'Оптовий доступ відкликано',
                default => '',
            };
            $url = $staff ? admin_url('admin.php?page=maruderm-wholesale') : $base . '/account';
        } else {
            if ($application['status'] !== 'approved') {
                return null;
            }
            $enquiry = $this->enquiries->owned($event['sourceId'], $event['customerId']);
            if (is_wp_error($enquiry) || $enquiry === null) {
                return null;
            }
            $subject = $ru ? 'Оптовый запрос получен' : 'Оптовий запит отримано';
            if ($kind === 'quote_customer') {
                $quote = $this->quotes->read($enquiry);
                if (is_wp_error($quote)) {
                    return null;
                }
                $version = $quote['versions'][(int) $event['revision'] - 1] ?? null;
                if (! $version || $version['status'] !== 'sent' || (string) $version['version'] !== $event['revision']) {
                    return null;
                }
                $subject = $ru ? 'Новое коммерческое предложение' : 'Нова комерційна пропозиція';
            }
            $url = $staff ? admin_url('admin.php?page=maruderm-wholesale-enquiries&enquiry=' . $event['sourceId'])
                : $base . '/account/enquiries/' . $event['sourceId'];
        }
        if ($subject === '') {
            return null;
        }
        // Links only. No quote prices, business details, private notes, bearer token or email query param.
        $body = $subject . ".\n\n" . ($ru ? 'Откройте защищённый кабинет и войдите в свой аккаунт:' : 'Відкрийте захищений кабінет і увійдіть у свій обліковий запис:')
            . "\n" . $url . "\n\nMaruderm Wholesale";
        return ['to' => $to, 'subject' => $subject, 'body' => $body];
    }
}
