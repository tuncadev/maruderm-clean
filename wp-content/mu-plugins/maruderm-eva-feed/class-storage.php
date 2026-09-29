<?php
namespace Maruderm\Eva;
if (! defined('ABSPATH')) { exit; }

final class Storage
{
    public function directory(bool $create = false): string
    {
        $root = realpath(ABSPATH);
        if ($root === false) { throw new \RuntimeException('Cannot resolve WordPress root.'); }
        $base = defined('MARUDERM_EVA_STORAGE_DIR') ? (string) MARUDERM_EVA_STORAGE_DIR : dirname($root) . '/.maruderm-private';
        if (! str_starts_with($base, '/') || str_contains($base, '..')) {
            throw new \RuntimeException('EVA storage requires an absolute private path.');
        }
        $path = rtrim($base, '/') . '/eva-' . substr(hash('sha256', home_url()), 0, 16);
        for ($part = $path; $part !== '/'; $part = dirname($part)) {
            if (is_link($part)) { throw new \RuntimeException('EVA storage symlinks are forbidden.'); }
        }
        $ancestor = $path;
        while (! file_exists($ancestor)) { $ancestor = dirname($ancestor); }
        $resolved = realpath($ancestor) . substr($path, strlen($ancestor));
        $documentRoot = ! empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
        foreach (array_filter([$root, $documentRoot]) as $publicRoot) {
            if ($resolved === $publicRoot || str_starts_with($resolved, rtrim($publicRoot, '/') . '/')) {
                throw new \RuntimeException('EVA storage must be outside the web root.');
            }
        }
        if ($create && ! is_dir($path) && ! mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new \RuntimeException('Cannot create private EVA storage.');
        }
        if ($create && ! chmod($path, 0700)) { throw new \RuntimeException('Cannot protect EVA storage.'); }
        return $path;
    }

    public function path(string $name, bool $create = false): string
    {
        if (! in_array($name, ['products.xml', 'generation.lock'], true)) { throw new \RuntimeException('Unsupported EVA file.'); }
        $path = $this->directory($create) . '/' . $name;
        if (is_link($path)) { throw new \RuntimeException('EVA storage file symlink is forbidden.'); }
        return $path;
    }

    public function read(): string
    {
        $path = $this->path('products.xml');
        if (! is_file($path)) { return ''; }
        $xml = file_get_contents($path);
        if ($xml === false) { throw new \RuntimeException('Cannot read previous EVA XML.'); }
        return $xml;
    }

    public function write(string $xml): void
    {
        $path = $this->path('products.xml', true);
        $temp = tempnam(dirname($path), '.eva-');
        if ($temp === false) { throw new \RuntimeException('Cannot create temporary EVA XML.'); }
        try {
            if (! chmod($temp, 0600) || file_put_contents($temp, $xml) !== strlen($xml) || ! rename($temp, $path)) {
                throw new \RuntimeException('Cannot publish complete EVA XML.');
            }
        } finally {
            if (is_file($temp)) { unlink($temp); }
        }
    }
}
