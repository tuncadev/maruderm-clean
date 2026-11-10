<?php
if (! defined('ABSPATH')) { exit; }

final class Maruderm_Checkbox_Shift_Config
{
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
