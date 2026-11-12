<?php
if (! defined('ABSPATH')) { exit; }

final class Maruderm_Checkbox_Shift_Config
{
    public const SCHEDULE_OPTION = 'maruderm_checkbox_opening_schedule';
    private array $values;

    public function __construct(?array $values = null)
    {
        if ($values !== null) { $this->values = $values; return; }
        $this->values = [];
        // Same precedence as other project integrations: process environment wins over project files.
        foreach (['.env', 'env.local', '.env.local'] as $file) {
            $path = ABSPATH . $file;
            foreach (is_readable($path) ? file($path, FILE_IGNORE_NEW_LINES) : [] as $line) {
                if (preg_match('/^\s*(CHECKBOX_SHIFT_[A-Z_]+|ENV)\s*=\s*(.*?)\s*$/', $line, $match)) {
                    $this->values[$match[1]] = trim($match[2], "\"'");
                }
            }
        }
        foreach (['ENV', 'CHECKBOX_SHIFT_ENABLED', 'CHECKBOX_SHIFT_LICENSE_KEY', 'CHECKBOX_SHIFT_PIN_CODE', 'CHECKBOX_SHIFT_FISCAL_NUMBER'] as $key) {
            $value = getenv($key);
            if ($value !== false) { $this->values[$key] = $value; }
        }
    }

    public function value(string $key): string { return trim((string) ($this->values[$key] ?? '')); }
    public function enabled(): bool { return $this->value('CHECKBOX_SHIFT_ENABLED') === 'true'; }

    public static function validTime(string $value): bool
    {
        return preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $value) === 1;
    }

    public function openingTime(DateTimeImmutable $now): string
    {
        $schedule = get_option(self::SCHEDULE_OPTION, []);
        if (! is_array($schedule)) { return '00:30'; }
        $time = ($schedule['effective_from'] ?? '') > $now->format('Y-m-d')
            ? ($schedule['previous_time'] ?? '00:30') : ($schedule['time'] ?? '00:30');
        return is_string($time) && self::validTime($time) ? $time : '00:30';
    }

    public function openingAt(DateTimeImmutable $now): DateTimeImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $this->openingTime($now)));
        return $now->setTime($hour, $minute);
    }

    public function windowEnd(DateTimeImmutable $now): DateTimeImmutable
    {
        // Never carry an opening window into the next fiscal calendar day.
        return min($this->openingAt($now)->modify('+30 minutes'), $now->modify('tomorrow')->setTime(0, 0));
    }

    public function saveOpeningTime(string $time, DateTimeImmutable $now): bool
    {
        if (! self::validTime($time)) { return false; }
        $now = $now->setTimezone(new DateTimeZone('Europe/Kyiv'));
        $schedule = ['time' => $time, 'previous_time' => $this->openingTime($now),
            'effective_from' => $now->modify('tomorrow')->format('Y-m-d')];
        update_option(self::SCHEDULE_OPTION, $schedule, false);
        return get_option(self::SCHEDULE_OPTION) === $schedule;
    }

    public function missing(): array
    {
        return array_values(array_filter(['CHECKBOX_SHIFT_LICENSE_KEY', 'CHECKBOX_SHIFT_PIN_CODE', 'CHECKBOX_SHIFT_FISCAL_NUMBER'],
            fn (string $key): bool => $this->value($key) === ''));
    }

    public function production(): bool
    {
        // Fail closed even if a cloned database or an absent ENV would otherwise imply production.
        return $this->value('ENV') === 'prod'
            && (! class_exists('Maruderm_Environment') || ! Maruderm_Environment::isLocal())
            && untrailingslashit(home_url()) === 'https://wp.maruderm.com.ua';
    }

    public function stateKey(): string
    {
        return 'maruderm_checkbox_shift_' . substr(hash('sha256', $this->value('CHECKBOX_SHIFT_LICENSE_KEY')), 0, 16);
    }
}
