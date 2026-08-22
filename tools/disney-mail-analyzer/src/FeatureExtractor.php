<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class FeatureExtractor
{
    private Normalizer $normalizer;

    public function __construct(?Normalizer $normalizer = null)
    {
        $this->normalizer = $normalizer ?? new Normalizer();
    }

    /**
     * @param array<string,mixed> $message
     * @return array<string,mixed>
     */
    public function extract(array $message): array
    {
        $headers = $message['headers'] ?? [];
        $htmlInfo = $message['html_analysis'] ?? [];
        $urls = $message['urls'] ?? [];
        $mime = $message['mime'] ?? [];

        $headerNames = array_keys($headers);
        sort($headerNames);

        $xNames = [];
        $xCategorical = [];
        foreach ($headers as $name => $value) {
            if (stripos((string) $name, 'X-') === 0) {
                $xNames[] = (string) $name;
                $val = is_array($value) ? implode('|', $value) : (string) $value;
                // Keep short categorical-looking values
                if (strlen($val) <= 120 && !preg_match('/\s{2,}|\n/', $val)) {
                    $xCategorical[(string) $name] = $this->normalizer->normalizeText($val)['normalized'];
                    // Also keep original if looks non-dynamic (no long tokens)
                    if (!preg_match('/[A-Fa-f0-9]{20,}/', $val) && !preg_match('/\d{10,}/', $val)) {
                        $xCategorical[(string) $name . '::__raw'] = $val;
                    }
                }
            }
        }
        sort($xNames);

        $urlHosts = [];
        $urlPaths = [];
        $paramNames = [];
        $paramCats = [];
        $urlCategories = [];
        $urlStructures = [];
        foreach ($urls as $u) {
            $urlHosts[] = $u['host'] ?? '';
            $urlPaths[] = ($u['host'] ?? '') . ($u['path'] ?? '/');
            $urlCategories[] = $u['category'] ?? 'unknown';
            $urlStructures[] = $this->normalizer->normalizeUrlStructure($u);
            foreach (($u['params'] ?? []) as $pk => $pv) {
                $paramNames[] = (string) $pk;
                $lpk = strtolower((string) $pk);
                if ($this->isInterestingParam($lpk)) {
                    // categorical: keep if short and not token-like
                    if (is_string($pv) && strlen($pv) <= 80 && !preg_match('/^[A-Fa-f0-9]{16,}$/', $pv) && !preg_match('/^\d{10,}$/', $pv)) {
                        $paramCats[$pk] = $pv;
                    } else {
                        $paramCats[$pk] = '[DYNAMIC]';
                    }
                }
            }
        }

        $subjectNorm = $this->normalizer->normalizeText((string) ($message['subject'] ?? ''))['normalized'];
        $textNorm = $this->normalizer->normalizeText((string) ($message['text_plain'] ?? ($htmlInfo['text_derived'] ?? '')))['normalized'];
        $otpContextNorm = $this->normalizer->normalizeText((string) ($message['otp_context'] ?? ''))['normalized'];

        $locale = null;
        $src = $message['src_value'] ?? null;
        $srcTemplate = null;
        $srcLocale = null;
        if (is_string($src) && preg_match('/^([A-Za-z0-9]+)_([A-Z]{2})_([A-Z]{2}(?:-\d+)?)$/', $src, $m)) {
            $srcTemplate = $m[1];
            $srcLocale = $m[2] . '_' . $m[3];
            $locale = ['region' => $m[2], 'lang' => $m[3]];
        } elseif (is_string($src) && preg_match('/_([A-Z]{2})_([A-Z]{2}(?:-\d+)?)$/', $src, $m)) {
            $locale = ['region' => $m[1], 'lang' => $m[2]];
            $srcLocale = $m[1] . '_' . $m[2];
            $srcTemplate = preg_replace('/_[A-Z]{2}_[A-Z]{2}(?:-\d+)?$/', '', $src);
        }

        $specialHeaders = [];
        $specialKeys = [
            'X-Template-ID', 'X-Campaign-ID', 'X-Campaign', 'X-Message-Type', 'X-Notification-Type',
            'X-Event-Type', 'X-Transaction-ID', 'X-Flow', 'X-Purpose', 'X-Challenge', 'X-Source',
        ];
        foreach ($headers as $name => $value) {
            $lname = strtolower((string) $name);
            foreach ($specialKeys as $sk) {
                if (strcasecmp((string) $name, $sk) === 0) {
                    $specialHeaders[$sk] = is_array($value) ? implode('|', $value) : (string) $value;
                }
            }
            foreach (['template', 'campaign', 'login', 'signin', 'sign-in', 'password', 'reset', 'credential', 'auth', 'authentication', 'verify', 'verification', 'challenge', 'otp', 'passcode', 'account', 'security', 'transaction', 'event', 'flow', 'purpose', 'notification'] as $kw) {
                if (str_contains($lname, $kw)) {
                    $specialHeaders[(string) $name] = is_array($value) ? implode('|', $value) : (string) $value;
                }
            }
        }

        $language = $this->guessLanguage($textNorm . ' ' . $subjectNorm);

        return [
            'header_names' => $headerNames,
            'headers_normalized' => $this->normalizer->normalizeHeaders($headers),
            'x_header_names' => $xNames,
            'x_categorical' => $xCategorical,
            'special_headers' => $specialHeaders,
            'return_path_domain' => HeaderParser::extractDomain(HeaderParser::headerValue($headers, 'Return-Path')),
            'from_domain' => HeaderParser::extractDomain(HeaderParser::headerValue($headers, 'From') ?: (string) ($message['from'] ?? '')),
            'message_id_domain' => HeaderParser::extractDomain(HeaderParser::headerValue($headers, 'Message-ID')),
            'mime_version' => HeaderParser::headerValue($headers, 'MIME-Version'),
            'content_type_structure' => $this->contentTypeStructure(HeaderParser::headerValue($headers, 'Content-Type')),
            'dom_structural' => (string) ($htmlInfo['dom_fingerprint_source'] ?? ''),
            'tag_frequency' => $htmlInfo['tag_frequency'] ?? [],
            'class_names' => $htmlInfo['classes'] ?? [],
            'id_names' => $htmlInfo['ids'] ?? [],
            'data_attrs' => $htmlInfo['data_attrs'] ?? [],
            'comments_count' => count($htmlInfo['comments'] ?? []),
            'style_blocks_norm' => array_map(fn ($s) => $this->normalizer->normalizeText((string) $s)['normalized'], $htmlInfo['style_blocks'] ?? []),
            'font_names' => $htmlInfo['font_names'] ?? [],
            'text_template' => $this->templateFingerprintSource($textNorm),
            'html_length_bucket' => $htmlInfo['approx_length_bucket'] ?? 'empty',
            'hierarchy' => (string) ($htmlInfo['hierarchy_fingerprint_source'] ?? ''),
            'url_hosts' => array_values(array_unique(array_filter($urlHosts))),
            'url_paths' => array_values(array_unique(array_filter($urlPaths))),
            'url_param_names' => array_values(array_unique($paramNames)),
            'url_param_categorical' => $paramCats,
            'url_categories' => array_values(array_unique($urlCategories)),
            'url_structures' => array_values(array_unique($urlStructures)),
            'subject_normalized' => $subjectNorm,
            'src_value' => $src,
            'src_template' => $srcTemplate,
            'src_locale' => $srcLocale,
            'locale' => $locale,
            'language' => $language,
            'otp_context_normalized' => $otpContextNorm,
            'mime_tree' => $this->mimeTreeSignature($mime),
            'part_count' => (int) ($mime['part_count'] ?? 0),
            'encodings' => $mime['encodings'] ?? [],
            'content_types' => $mime['content_types'] ?? [],
            'boundaries_norm' => array_map(fn ($b) => preg_replace('/[0-9a-f]{8,}/i', '[HEX]', (string) $b), $mime['boundaries'] ?? []),
            'has_attachments' => !empty($mime['attachments']),
            'account_id' => $message['account_id'] ?? null,
            'date' => $message['date'] ?? $message['internal_date'] ?? null,
        ];
    }

    private function isInterestingParam(string $name): bool
    {
        foreach (['flow', 'action', 'purpose', 'event', 'type', 'template', 'campaign', 'source', 'ref', 'redirect', 'challenge', 'auth', 'login', 'password', 'reset', 'verification', 'token_type'] as $kw) {
            if (str_contains($name, $kw)) {
                return true;
            }
        }
        return false;
    }

    private function contentTypeStructure(string $ct): string
    {
        $ct = strtolower($ct);
        $main = trim(explode(';', $ct)[0]);
        $hasBoundary = str_contains($ct, 'boundary=');
        return $main . ($hasBoundary ? ';boundary=[BOUNDARY]' : '');
    }

    private function templateFingerprintSource(string $normalizedText): string
    {
        $t = mb_strtolower($normalizedText);
        $t = preg_replace('/\s+/', ' ', $t) ?? $t;
        // Keep first ~800 chars of normalized template
        return mb_substr($t, 0, 800);
    }

    private function mimeTreeSignature(array $mime): string
    {
        $types = $mime['content_types'] ?? [];
        return implode('>', $types);
    }

    private function guessLanguage(string $text): string
    {
        $t = mb_strtolower($text);
        $es = 0;
        $en = 0;
        foreach (['código', 'acceso', 'contraseña', 'verificar', 'cuenta', 'hola', 'gracias'] as $w) {
            if (str_contains($t, $w)) {
                $es++;
            }
        }
        foreach (['password', 'verify', 'account', 'hello', 'thanks', 'sign in', 'one-time'] as $w) {
            if (str_contains($t, $w)) {
                $en++;
            }
        }
        if ($es === 0 && $en === 0) {
            return 'unknown';
        }
        return $es >= $en ? 'es' : 'en';
    }
}
