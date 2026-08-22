<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class Normalizer
{
    /**
     * @return array{original:string,normalized:string}
     */
    public function normalizeText(string $text): array
    {
        $normalized = $text;

        // Order matters: more specific first
        $normalized = preg_replace('/\b[A-Fa-f0-9]{8}-[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4}-[A-Fa-f0-9]{12}\b/', '[UUID]', $normalized) ?? $normalized;
        $normalized = preg_replace('/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/', '[EMAIL]', $normalized) ?? $normalized;
        $normalized = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[IP]', $normalized) ?? $normalized;
        $normalized = preg_replace('/\b\d{6}\b/', '[OTP]', $normalized) ?? $normalized;
        $normalized = preg_replace('/\b20\d{2}[-\/]\d{2}[-\/]\d{2}(?:[T\s]\d{2}:\d{2}(?::\d{2})?(?:Z|[+\-]\d{2}:?\d{2})?)?\b/', '[TIMESTAMP]', $normalized) ?? $normalized;
        $normalized = preg_replace('/\b(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun),?\s+\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\s+\d{4}\s+\d{2}:\d{2}:\d{2}\s+[+\-]\d{4}\b/i', '[TIMESTAMP]', $normalized) ?? $normalized;
        $normalized = preg_replace('/\b[A-Fa-f0-9]{32,}\b/', '[HASH]', $normalized) ?? $normalized;
        $normalized = preg_replace('/\b[A-Za-z0-9_\-]{24,}\b/', '[TOKEN]', $normalized) ?? $normalized;
        $normalized = preg_replace('/\b\d{10,}\b/', '[NUMERIC_ID]', $normalized) ?? $normalized;
        $normalized = preg_replace('/Message-ID:\s*<[^>]+>/i', 'Message-ID: [MESSAGE_ID]', $normalized) ?? $normalized;
        $normalized = preg_replace('/DKIM-Signature:.*$/mi', 'DKIM-Signature: [DKIM_SIGNATURE]', $normalized) ?? $normalized;
        $normalized = preg_replace('/Received:.*?;\s*[A-Za-z]{3},.*$/mi', 'Received: [RECEIVED_TIME]', $normalized) ?? $normalized;
        $normalized = preg_replace('/cid:[A-Za-z0-9.@_\-]+/i', 'cid:[CID]', $normalized) ?? $normalized;
        $normalized = preg_replace('/[?&]((?:utm_|gclid|fbclid|mc_|trk|tracking)[^=]*)=[^&\s\"\']+/i', '&$1=[TRACKING_ID]', $normalized) ?? $normalized;

        return ['original' => $text, 'normalized' => $normalized];
    }

    /**
     * @param array<string,mixed> $headers
     * @return array<string,string>
     */
    public function normalizeHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $name => $value) {
            if (is_array($value)) {
                $value = implode("\n", array_map('strval', $value));
            }
            $n = strtolower((string) $name);
            $val = (string) $value;
            if (str_starts_with($n, 'dkim-')) {
                $out[(string) $name] = '[DKIM_SIGNATURE]';
                continue;
            }
            if ($n === 'message-id') {
                $out[(string) $name] = '[MESSAGE_ID]';
                continue;
            }
            if ($n === 'received') {
                $out[(string) $name] = '[RECEIVED_TIME]';
                continue;
            }
            if ($n === 'date') {
                $out[(string) $name] = '[TIMESTAMP]';
                continue;
            }
            $out[(string) $name] = $this->normalizeText($val)['normalized'];
        }
        return $out;
    }

    public function normalizeUrlStructure(array $url): string
    {
        $params = array_keys($url['params'] ?? []);
        sort($params);
        return strtolower(($url['host'] ?? '') . ($url['path'] ?? '/') . '?' . implode('&', $params));
    }
}
