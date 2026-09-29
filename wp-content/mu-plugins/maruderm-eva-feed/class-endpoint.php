<?php
namespace Maruderm\Eva;
if (! defined('ABSPATH')) { exit; }

final class Endpoint
{
    public function __construct(private Settings $settings, private Storage $storage) {}

    public function access(string $path, string $method): ?int
    {
        $base = rtrim((string) parse_url(home_url('/'), PHP_URL_PATH), '/') . '/eva-feed';
        if ($path !== $base && ! str_starts_with($path, $base . '/')) { return null; }
        if ($path !== $base . '/products.xml' || ! $this->settings->get()['enabled']) { return 404; }
        return in_array($method, ['GET', 'HEAD'], true) ? 200 : 405;
    }

    public function serve(): void
    {
        $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $status = $this->access($path, $method);
        if ($status === null) { return; }
        nocache_headers();
        header('Cache-Control: public, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
        if ($status !== 200) { status_header($status); if ($status === 405) { header('Allow: GET, HEAD'); } exit; }
        try {
            $path = $this->storage->path('products.xml');
            $handle = is_file($path) ? fopen($path, 'rb') : false;
            if ($handle === false) { status_header(503); header('Retry-After: 900'); exit; }
            $stat = fstat($handle);
            if (! $stat || $stat['size'] < 1 || time() - $stat['mtime'] > (int) $this->settings->get()['max_age_hours'] * 3600) {
                fclose($handle); status_header(503); header('Retry-After: 900'); exit;
            }
            status_header(200);
            header('Content-Type: application/xml; charset=UTF-8');
            header('Content-Length: ' . $stat['size']);
            if ($method === 'GET') { fpassthru($handle); }
            fclose($handle);
        } catch (\Throwable $error) { status_header(503); header('Retry-After: 900'); }
        exit;
    }
}
