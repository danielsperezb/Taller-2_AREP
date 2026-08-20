<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

/**
 * Parser MIME tolerante a errores.
 */
final class MimeParser
{
    private Logger $logger;

    public function __construct(Logger $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @param resource $inbox
     * @param object|false|null $structure
     * @return array<string,mixed>
     */
    public function parse($inbox, int $msgNo, $structure, ImapReader $reader): array
    {
        $result = [
            'text_plain' => '',
            'html' => '',
            'parts' => [],
            'attachments' => [],
            'inline_images' => [],
            'mime_tree' => [],
            'part_count' => 0,
            'encodings' => [],
            'content_types' => [],
            'boundaries' => [],
            'errors' => [],
        ];

        try {
            if (!$structure) {
                $raw = $reader->fetchBodyPeek($inbox, $msgNo);
                $result['text_plain'] = $raw;
                $result['parts'][] = [
                    'type' => 'text/plain',
                    'encoding' => '8bit',
                    'charset' => 'UTF-8',
                    'section' => '1',
                    'size' => strlen($raw),
                ];
                $result['part_count'] = 1;
                $result['content_types'][] = 'text/plain';
                return $result;
            }

            $this->walk($inbox, $msgNo, $structure, '', $reader, $result);
            $result['part_count'] = count($result['parts']);
            $result['encodings'] = array_values(array_unique($result['encodings']));
            $result['content_types'] = array_values(array_unique($result['content_types']));
            $result['boundaries'] = array_values(array_unique($result['boundaries']));
        } catch (\Throwable $e) {
            $result['errors'][] = $e->getMessage();
            $this->logger->warn("MIME error msg={$msgNo}: " . $e->getMessage());
        }

        return $result;
    }

    /**
     * Parse from raw RFC822 string (for tests / offline).
     *
     * @return array<string,mixed>
     */
    public function parseRaw(string $raw): array
    {
        $result = [
            'text_plain' => '',
            'html' => '',
            'parts' => [],
            'attachments' => [],
            'inline_images' => [],
            'mime_tree' => [],
            'part_count' => 0,
            'encodings' => [],
            'content_types' => [],
            'boundaries' => [],
            'errors' => [],
        ];

        try {
            $parts = preg_split("/\r?\n\r?\n/", $raw, 2);
            $headerRaw = $parts[0] ?? '';
            $body = $parts[1] ?? '';
            $ct = '';
            if (preg_match('/^Content-Type:\s*(.+)$/mi', $headerRaw, $m)) {
                $ct = trim($m[1]);
            }
            $cte = '7bit';
            if (preg_match('/^Content-Transfer-Encoding:\s*(.+)$/mi', $headerRaw, $m)) {
                $cte = strtolower(trim($m[1]));
            }
            $charset = 'UTF-8';
            if (preg_match('/charset="?([^";\s]+)"?/i', $ct, $m)) {
                $charset = $m[1];
            }

            if (preg_match('/multipart\//i', $ct) && preg_match('/boundary="?([^";]+)"?/i', $ct, $bm)) {
                $boundary = $bm[1];
                $result['boundaries'][] = $boundary;
                $this->parseMultipartRaw($body, $boundary, $result);
            } else {
                $decoded = $this->decodeTransfer($body, $cte);
                $decoded = $this->convertCharset($decoded, $charset);
                $type = strtolower(trim(explode(';', $ct)[0] ?: 'text/plain'));
                if (str_contains($type, 'html')) {
                    $result['html'] = $decoded;
                    $result['content_types'][] = 'text/html';
                } else {
                    $result['text_plain'] = $decoded;
                    $result['content_types'][] = 'text/plain';
                }
                $result['parts'][] = [
                    'type' => $type,
                    'encoding' => $cte,
                    'charset' => $charset,
                    'section' => '1',
                    'size' => strlen($decoded),
                ];
                $result['encodings'][] = $cte;
            }
            $result['part_count'] = count($result['parts']);
        } catch (\Throwable $e) {
            $result['errors'][] = $e->getMessage();
        }

        return $result;
    }

    /**
     * @param array<string,mixed> $result
     */
    private function parseMultipartRaw(string $body, string $boundary, array &$result): void
    {
        $chunks = preg_split('/--' . preg_quote($boundary, '/') . '(?:--)?\r?\n/', $body) ?: [];
        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '' || $chunk === '--') {
                continue;
            }
            $split = preg_split("/\r?\n\r?\n/", $chunk, 2);
            $h = $split[0] ?? '';
            $b = $split[1] ?? '';
            $ct = 'text/plain';
            if (preg_match('/^Content-Type:\s*(.+)$/mi', $h, $m)) {
                $ct = trim($m[1]);
            }
            $cte = '7bit';
            if (preg_match('/^Content-Transfer-Encoding:\s*(.+)$/mi', $h, $m)) {
                $cte = strtolower(trim($m[1]));
            }
            $charset = 'UTF-8';
            if (preg_match('/charset="?([^";\s]+)"?/i', $ct, $m)) {
                $charset = $m[1];
            }
            $cid = null;
            if (preg_match('/^Content-ID:\s*<?([^>\s]+)>?/mi', $h, $m)) {
                $cid = trim($m[1]);
            }
            $disposition = null;
            if (preg_match('/^Content-Disposition:\s*(.+)$/mi', $h, $m)) {
                $disposition = trim($m[1]);
            }

            if (preg_match('/multipart\//i', $ct) && preg_match('/boundary="?([^";]+)"?/i', $ct, $bm)) {
                $result['boundaries'][] = $bm[1];
                $this->parseMultipartRaw($b, $bm[1], $result);
                continue;
            }

            $type = strtolower(trim(explode(';', $ct)[0]));
            $decoded = $this->decodeTransfer($b, $cte);
            if (str_starts_with($type, 'text/')) {
                $decoded = $this->convertCharset($decoded, $charset);
            }

            $result['parts'][] = [
                'type' => $type,
                'encoding' => $cte,
                'charset' => $charset,
                'content_id' => $cid,
                'disposition' => $disposition,
                'size' => strlen($decoded),
            ];
            $result['encodings'][] = $cte;
            $result['content_types'][] = $type;

            if ($type === 'text/html') {
                $result['html'] .= $decoded;
            } elseif ($type === 'text/plain') {
                $result['text_plain'] .= $decoded;
            } elseif (str_starts_with($type, 'image/')) {
                $result['inline_images'][] = ['type' => $type, 'content_id' => $cid];
            } elseif ($disposition && stripos($disposition, 'attachment') !== false) {
                $result['attachments'][] = ['type' => $type, 'disposition' => $disposition];
            }
        }
    }

    /**
     * @param resource $inbox
     * @param array<string,mixed> $result
     */
    private function walk($inbox, int $msgNo, object $structure, string $prefix, ImapReader $reader, array &$result): void
    {
        $type = $this->typeToString($structure);
        $encodingName = $this->encodingName((int) ($structure->encoding ?? 0));
        $params = $this->paramsToAssoc($structure->parameters ?? null);
        $dparams = $this->paramsToAssoc($structure->dparameters ?? null);
        $charset = $params['charset'] ?? 'UTF-8';
        $boundary = $params['boundary'] ?? null;
        if ($boundary) {
            $result['boundaries'][] = $boundary;
        }

        $node = [
            'type' => $type,
            'encoding' => $encodingName,
            'charset' => $charset,
            'section' => $prefix === '' ? '1' : $prefix,
            'disposition' => isset($structure->disposition) ? strtolower((string) $structure->disposition) : null,
            'id' => isset($structure->id) ? trim((string) $structure->id, '<>') : null,
            'children' => [],
        ];

        if (!empty($structure->parts) && is_array($structure->parts)) {
            $result['content_types'][] = $type;
            $result['encodings'][] = $encodingName;
            foreach ($structure->parts as $i => $part) {
                $section = $prefix === '' ? (string) ($i + 1) : $prefix . '.' . ($i + 1);
                $childResult = ['mime_tree' => []];
                // reuse walk into main result but track tree
                $before = count($result['parts']);
                $this->walk($inbox, $msgNo, $part, $section, $reader, $result);
                // children placeholders counted via parts; keep flat tree summary
                $node['children'][] = [
                    'section' => $section,
                    'type' => $this->typeToString($part),
                ];
                unset($before, $childResult);
            }
            $result['mime_tree'][] = $node;
            return;
        }

        $section = $prefix === '' ? '1' : $prefix;

        // No descargar cuerpos binarios (imágenes/adjuntos): solo metadatos
        $isBinary = str_starts_with($type, 'image/')
            || str_starts_with($type, 'audio/')
            || str_starts_with($type, 'video/')
            || str_starts_with($type, 'application/')
            || (($node['disposition'] ?? '') === 'attachment');

        $decoded = '';
        $rawLen = (int) ($structure->bytes ?? 0);
        if (!$isBinary) {
            $raw = $reader->fetchBodyPeek($inbox, $msgNo, $section);
            $decoded = $this->decodeTransfer($raw, $encodingName);
            if (str_starts_with($type, 'text/')) {
                $decoded = $this->convertCharset($decoded, (string) $charset);
            }
            $rawLen = strlen($decoded);
        }

        $partInfo = [
            'type' => $type,
            'encoding' => $encodingName,
            'charset' => $charset,
            'section' => $section,
            'size' => $rawLen,
            'content_id' => $node['id'],
            'disposition' => $node['disposition'],
            'filename' => $dparams['filename'] ?? $params['name'] ?? null,
            'body_skipped' => $isBinary,
        ];
        $result['parts'][] = $partInfo;
        $result['content_types'][] = $type;
        $result['encodings'][] = $encodingName;
        $result['mime_tree'][] = $node;

        if (!$isBinary) {
            if ($type === 'text/html') {
                $result['html'] .= $decoded;
            } elseif ($type === 'text/plain') {
                $result['text_plain'] .= $decoded;
            }
        } elseif (str_starts_with($type, 'image/')) {
            $result['inline_images'][] = $partInfo;
        } elseif (($node['disposition'] ?? '') === 'attachment') {
            $result['attachments'][] = $partInfo;
        }
    }

    private function typeToString(object $structure): string
    {
        $primary = ['text', 'multipart', 'message', 'application', 'audio', 'image', 'video', 'other'];
        $p = $primary[$structure->type ?? 0] ?? 'other';
        $sub = strtolower((string) ($structure->subtype ?? 'plain'));
        return strtolower($p . '/' . $sub);
    }

    private function encodingName(int $encoding): string
    {
        return match ($encoding) {
            0 => '7bit',
            1 => '8bit',
            2 => 'binary',
            3 => 'base64',
            4 => 'quoted-printable',
            5 => 'other',
            default => 'unknown',
        };
    }

    /**
     * @param mixed $params
     * @return array<string,string>
     */
    private function paramsToAssoc($params): array
    {
        $out = [];
        if (!is_array($params)) {
            return $out;
        }
        foreach ($params as $p) {
            if (isset($p->attribute, $p->value)) {
                $out[strtolower((string) $p->attribute)] = (string) $p->value;
            }
        }
        return $out;
    }

    public function decodeTransfer(string $data, string $encoding): string
    {
        $encoding = strtolower(trim($encoding));
        return match ($encoding) {
            'base64' => base64_decode(preg_replace('/\s+/', '', $data) ?? $data, true) ?: $data,
            'quoted-printable' => quoted_printable_decode($data),
            '7bit', '8bit', 'binary', 'other', 'unknown' => $data,
            default => $data,
        };
    }

    public function convertCharset(string $text, string $charset): string
    {
        $charset = strtoupper(trim($charset, " \"'"));
        if ($charset === '' || $charset === 'UTF-8' || $charset === 'UTF8' || $charset === 'DEFAULT') {
            return $text;
        }
        $map = [
            'ISO-8859-1' => 'ISO-8859-1',
            'WINDOWS-1252' => 'Windows-1252',
            'CP1252' => 'Windows-1252',
            'US-ASCII' => 'ASCII',
        ];
        $from = $map[$charset] ?? $charset;
        $converted = @mb_convert_encoding($text, 'UTF-8', $from);
        return $converted !== false ? $converted : $text;
    }
}
