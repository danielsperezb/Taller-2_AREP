<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class HeaderParser
{
    /**
     * @return array{headers:array<string,string|list<string>>, all_headers:array<string,list<string>>, raw:string}
     */
    public function parse(string $raw): array
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        // Unfold
        $unfolded = preg_replace("/\n[ \t]+/", ' ', $raw) ?? $raw;
        $lines = explode("\n", $unfolded);

        /** @var array<string,list<string>> $all */
        $all = [];
        foreach ($lines as $line) {
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $name = trim($name);
            $value = trim($value);
            if ($name === '') {
                continue;
            }
            $all[$name][] = $this->decodeValue($value);
        }

        $headers = [];
        foreach ($all as $name => $values) {
            $headers[$name] = count($values) === 1 ? $values[0] : $values;
        }

        // Normalized convenience keys (case-insensitive lookup helpers)
        $canon = [];
        foreach ($headers as $name => $value) {
            $canon[strtolower($name)] = $value;
        }

        $get = static function (string $key) use ($canon) {
            return $canon[strtolower($key)] ?? null;
        };

        $interesting = [
            'From', 'To', 'Cc', 'Bcc', 'Subject', 'Date', 'Message-ID',
            'Return-Path', 'Reply-To', 'Received', 'Authentication-Results',
            'DKIM-Signature', 'MIME-Version', 'Content-Type', 'Content-Transfer-Encoding',
        ];

        $selected = [];
        foreach ($interesting as $key) {
            $v = $get($key);
            if ($v !== null) {
                $selected[$key] = $v;
            }
        }

        // SPF often inside Authentication-Results; also capture Received-SPF
        if ($get('Received-SPF') !== null) {
            $selected['SPF'] = $get('Received-SPF');
        }

        foreach ($all as $name => $values) {
            $lname = strtolower($name);
            if (str_starts_with($lname, 'x-') || str_starts_with($lname, 'list-') || str_starts_with($lname, 'arc-')) {
                $selected[$name] = count($values) === 1 ? $values[0] : $values;
            }
            if (!isset($selected[$name]) && !in_array($name, $interesting, true)) {
                $selected[$name] = count($values) === 1 ? $values[0] : $values;
            }
        }

        return [
            'headers' => $selected,
            'all_headers' => $all,
            'raw' => $raw,
        ];
    }

    private function decodeValue(string $value): string
    {
        if (function_exists('imap_mime_header_decode')) {
            $parts = @imap_mime_header_decode($value);
            if (is_array($parts)) {
                $out = '';
                foreach ($parts as $p) {
                    $charset = ($p->charset === 'default') ? 'UTF-8' : $p->charset;
                    $text = $p->text;
                    if (strtoupper((string) $charset) !== 'UTF-8') {
                        $converted = @mb_convert_encoding($text, 'UTF-8', (string) $charset);
                        $text = $converted !== false ? $converted : $text;
                    }
                    $out .= $text;
                }
                return $out;
            }
        }
        return $value;
    }

    public static function headerValue(array $headers, string $name): string
    {
        foreach ($headers as $k => $v) {
            if (strcasecmp((string) $k, $name) === 0) {
                if (is_array($v)) {
                    return implode("\n", array_map('strval', $v));
                }
                return (string) $v;
            }
        }
        return '';
    }

    public static function extractDomain(string $value): string
    {
        if (preg_match('/@([A-Za-z0-9.-]+\.[A-Za-z]{2,})/', $value, $m)) {
            return strtolower($m[1]);
        }
        if (preg_match('/<([^>]+)>/', $value, $m)) {
            return self::extractDomain($m[1]);
        }
        return '';
    }
}
