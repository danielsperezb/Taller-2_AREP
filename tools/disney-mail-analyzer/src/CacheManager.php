<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class CacheManager
{
    private string $dir;
    private bool $enabled;

    public function __construct(string $dir, bool $enabled = true)
    {
        $this->dir = $dir;
        $this->enabled = $enabled;
        if ($enabled && !is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
    }

    public function key(string $accountId, int $uid, int $size, string $date): string
    {
        return hash('sha256', $accountId . '|' . $uid . '|' . $size . '|' . $date);
    }

    public function get(string $key): ?array
    {
        if (!$this->enabled) {
            return null;
        }
        $path = $this->dir . '/message_' . $key . '.json';
        if (!is_file($path)) {
            return null;
        }
        $json = file_get_contents($path);
        if ($json === false) {
            return null;
        }
        $data = json_decode($json, true);
        return is_array($data) ? $data : null;
    }

    public function put(string $key, array $data): void
    {
        if (!$this->enabled) {
            return;
        }
        $path = $this->dir . '/message_' . $key . '.json';
        // Never cache secrets
        unset($data['raw_eml']);
        file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function clear(): void
    {
        foreach (glob($this->dir . '/message_*.json') ?: [] as $f) {
            @unlink($f);
        }
    }

    /** @return list<array<string,mixed>> */
    public function loadAll(): array
    {
        $out = [];
        foreach (glob($this->dir . '/message_*.json') ?: [] as $f) {
            $json = file_get_contents($f);
            if ($json === false) {
                continue;
            }
            $data = json_decode($json, true);
            if (is_array($data)) {
                $out[] = $data;
            }
        }
        return $out;
    }
}
