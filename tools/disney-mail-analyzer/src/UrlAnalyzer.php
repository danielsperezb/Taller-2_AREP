<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class UrlAnalyzer
{
    private const MAX_RECURSION = 3;

    /**
     * @param list<array{attr?:string,value?:string}> $assets
     * @return list<array<string,mixed>>
     */
    public function extractAll(string $html, string $text, array $assets = [], string $headers = ''): array
    {
        $candidates = [];

        foreach ($assets as $a) {
            if (!empty($a['value'])) {
                $candidates[] = ['raw' => (string) $a['value'], 'source' => $a['attr'] ?? 'attr'];
            }
        }

        $blob = $html . "\n" . $text . "\n" . $headers;
        // Unescape common encodings
        $blob = html_entity_decode($blob, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $blob = str_replace('=\n', '', $blob);
        $blob = preg_replace('/=\r?\n/', '', $blob) ?? $blob;

        if (preg_match_all('#https?://[^\s\"\'<>\\\\]+#i', $blob, $m)) {
            foreach ($m[0] as $u) {
                $candidates[] = ['raw' => rtrim($u, ').,;]>\"\''), 'source' => 'text'];
            }
        }

        $urls = [];
        $seen = [];
        foreach ($candidates as $c) {
            foreach ($this->expandRecursive((string) $c['raw'], 0) as $expanded) {
                $parsed = $this->parseOne($expanded, (string) $c['source']);
                if ($parsed === null) {
                    continue;
                }
                $key = $parsed['full_url'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $urls[] = $parsed;
            }
        }
        return $urls;
    }

    /**
     * @return list<string>
     */
    private function expandRecursive(string $url, int $depth): array
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $url = str_replace(['&amp;', '&quot;'], ['&', '"'], $url);
        if ($url === '') {
            return [];
        }

        // Fix quoted-printable artifacts in URLs
        $url = preg_replace('/=3D/i', '=', $url) ?? $url;
        $url = preg_replace('/=\r?\n/', '', $url) ?? $url;

        $out = [$url];
        if ($depth >= self::MAX_RECURSION) {
            return $out;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['query'])) {
            return $out;
        }
        parse_str($parts['query'], $q);
        foreach ($q as $v) {
            if (!is_string($v)) {
                continue;
            }
            $candidate = $v;
            if (preg_match('#^https?%3A%2F%2F#i', $candidate) || str_contains($candidate, '%2F')) {
                $candidate = urldecode($candidate);
            }
            if (preg_match('#^https?://#i', $candidate)) {
                $out = array_merge($out, $this->expandRecursive($candidate, $depth + 1));
            }
        }
        return $out;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function parseOne(string $url, string $source = 'unknown'): ?array
    {
        $url = trim($url);
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            // relative skip for classification later unless scheme present
            if (preg_match('#^//#', $url)) {
                $url = 'https:' . $url;
            } else {
                return null;
            }
        }

        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            return null;
        }

        $query = [];
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
            // flatten non-scalar
            $flat = [];
            foreach ($query as $k => $v) {
                if (is_array($v)) {
                    $flat[$k] = json_encode($v);
                } else {
                    $flat[$k] = (string) $v;
                }
            }
            $query = $flat;
        }

        $category = $this->classify($parts['host'], $parts['path'] ?? '/', $query, $source);

        return [
            'full_url' => $url,
            'scheme' => $parts['scheme'] ?? 'https',
            'host' => strtolower($parts['host']),
            'path' => $parts['path'] ?? '/',
            'query' => $parts['query'] ?? '',
            'fragment' => $parts['fragment'] ?? '',
            'params' => $query,
            'category' => $category,
            'source' => $source,
        ];
    }

    /**
     * @param array<string,string> $params
     */
    public function classify(string $host, string $path, array $params, string $source): string
    {
        $host = strtolower($host);
        $path = strtolower($path);
        $joinedParams = strtolower(implode(' ', array_keys($params)));

        if ($source === 'src' || preg_match('/\.(png|jpe?g|gif|webp|svg)(\?|$)/i', $path)) {
            if (str_contains($path, 'pixel') || str_contains($host, 'track') || isset($params['uid']) || str_contains($joinedParams, 'open')) {
                return 'pixel';
            }
            return 'imagen';
        }
        if (preg_match('/\.(css)(\?|$)/i', $path) || str_contains($host, 'fonts.')) {
            return str_contains($host, 'font') ? 'fuente' : 'CSS';
        }
        if (str_contains($host, 'track') || str_contains($path, '/track') || str_contains($path, 'click') || str_contains($host, 'demdex') || str_contains($host, 'omtrdc')) {
            return 'tracking';
        }
        if (str_contains($path, 'privacy') || str_contains($host, 'privacy')) {
            return 'privacidad';
        }
        if (str_contains($path, 'terms') || str_contains($path, 'legal')) {
            return 'términos';
        }
        if (str_contains($path, 'help') || str_contains($path, 'support')) {
            return 'ayuda';
        }
        if (str_contains($path, 'account') || str_contains($host, 'account')) {
            return 'account';
        }
        if (str_contains($path, 'auth') || str_contains($path, 'login') || str_contains($path, 'signin') || str_contains($joinedParams, 'challenge')) {
            return 'auth';
        }
        if (isset($params['redirect']) || isset($params['url']) || isset($params['returnUrl']) || isset($params['continue'])) {
            return 'redirect';
        }
        if ($source === 'href' || $source === 'action') {
            return 'navegación';
        }
        return 'unknown';
    }
}
