<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

/**
 * Inventario profundo de identificadores en una muestra pequeña.
 * No infiere login vs password; solo cuenta qué campos existen y si varían.
 */
final class IdentifierInventory
{
    /**
     * @param list<array<string,mixed>> $messages
     * @return array<string,mixed>
     */
    public function build(array $messages): array
    {
        $subjects = [];
        $froms = [];
        $src = [];
        $xHeaders = [];
        $headerNames = [];
        $urlParams = [];
        $urlHosts = [];
        $otpCount = 0;
        $special = [];

        foreach ($messages as $msg) {
            $subj = trim((string) ($msg['subject'] ?? ''));
            if ($subj !== '') {
                $subjects[$subj] = ($subjects[$subj] ?? 0) + 1;
            }
            $from = trim((string) ($msg['from'] ?? ''));
            if ($from !== '') {
                $froms[$from] = ($froms[$from] ?? 0) + 1;
            }
            $srcVal = trim((string) ($msg['src_value'] ?? ''));
            if ($srcVal !== '') {
                $src[$srcVal] = ($src[$srcVal] ?? 0) + 1;
            }
            if (!empty($msg['otp']) || !empty($msg['otp_masked'])) {
                $otpCount++;
            }

            foreach (($msg['headers'] ?? []) as $name => $value) {
                $headerNames[(string) $name] = ($headerNames[(string) $name] ?? 0) + 1;
                if (stripos((string) $name, 'X-') === 0) {
                    $val = is_array($value) ? implode(' | ', $value) : (string) $value;
                    $val = $this->short($val);
                    $xHeaders[(string) $name][$val] = ($xHeaders[(string) $name][$val] ?? 0) + 1;
                }
            }

            foreach (($msg['features']['special_headers'] ?? []) as $k => $v) {
                $special[(string) $k][$this->short((string) $v)] = ($special[(string) $k][$this->short((string) $v)] ?? 0) + 1;
            }

            foreach (($msg['urls'] ?? []) as $u) {
                $host = (string) ($u['host'] ?? '');
                if ($host !== '') {
                    $urlHosts[$host] = ($urlHosts[$host] ?? 0) + 1;
                }
                foreach (($u['params'] ?? []) as $pk => $pv) {
                    $urlParams[(string) $pk][$this->short((string) $pv)] = ($urlParams[(string) $pk][$this->short((string) $pv)] ?? 0) + 1;
                }
            }
        }

        arsort($subjects);
        arsort($froms);
        arsort($src);
        arsort($headerNames);
        arsort($urlHosts);

        $xSummary = [];
        foreach ($xHeaders as $name => $values) {
            arsort($values);
            $xSummary[] = [
                'name' => $name,
                'unique_values' => count($values),
                'coverage' => array_sum($values),
                'values' => array_slice($values, 0, 15, true),
                'likely_identifier' => count($values) >= 2 && count($values) <= 12 && array_sum($values) >= 10,
            ];
        }
        usort($xSummary, static fn ($a, $b) => $b['coverage'] <=> $a['coverage']);

        $paramSummary = [];
        foreach ($urlParams as $name => $values) {
            arsort($values);
            $paramSummary[] = [
                'name' => $name,
                'unique_values' => count($values),
                'coverage' => array_sum($values),
                'values' => array_slice($values, 0, 12, true),
                'likely_identifier' => count($values) >= 2 && count($values) <= 12,
            ];
        }
        usort($paramSummary, static fn ($a, $b) => $b['coverage'] <=> $a['coverage']);

        return [
            'sample_size' => count($messages),
            'with_otp' => $otpCount,
            'otp_rate_pct' => count($messages) > 0 ? round($otpCount * 100 / count($messages), 1) : 0,
            'unique_subjects' => count($subjects),
            'subjects' => array_slice($subjects, 0, 30, true),
            'unique_from' => count($froms),
            'from' => $froms,
            'unique_src' => count($src),
            'src_values' => $src,
            'header_names' => array_slice($headerNames, 0, 80, true),
            'x_headers' => $xSummary,
            'special_headers' => $special,
            'url_hosts' => array_slice($urlHosts, 0, 40, true),
            'url_params' => array_slice($paramSummary, 0, 40),
            'candidate_identifiers' => $this->pickCandidates($xSummary, $paramSummary, $src, $subjects),
        ];
    }

    private function short(string $v): string
    {
        $v = trim($v);
        if (strlen($v) > 140) {
            return substr($v, 0, 137) . '…';
        }
        return $v;
    }

    /**
     * @param list<array<string,mixed>> $xSummary
     * @param list<array<string,mixed>> $paramSummary
     * @param array<string,int> $src
     * @param array<string,int> $subjects
     * @return list<array<string,mixed>>
     */
    private function pickCandidates(array $xSummary, array $paramSummary, array $src, array $subjects): array
    {
        $out = [];
        if (count($src) >= 1) {
            $prefixes = [];
            foreach ($src as $val => $cnt) {
                $p = preg_replace('/_[A-Z]{2}_.+$/', '', (string) $val) ?: (string) $val;
                $prefixes[$p] = ($prefixes[$p] ?? 0) + $cnt;
            }
            if (count($prefixes) >= 2) {
                $out[] = [
                    'field' => 'SRC_TEMPLATE',
                    'why' => 'Prefijo SRC (plantilla) con ' . count($prefixes) . ' valores: ' . implode(', ', array_keys($prefixes)),
                    'values' => $prefixes,
                ];
            }
            $out[] = [
                'field' => 'SRC',
                'why' => 'Aparece con ' . count($src) . ' valores distintos en la muestra (incluye locale)',
                'values' => $src,
            ];
        }
        if (count($subjects) >= 2) {
            $out[] = [
                'field' => 'Subject',
                'why' => count($subjects) . ' asuntos distintos (posible plantilla/flujo, o idioma)',
                'values' => array_slice($subjects, 0, 12, true),
            ];
        }
        foreach ($xSummary as $row) {
            if (!empty($row['likely_identifier'])) {
                $out[] = [
                    'field' => $row['name'],
                    'why' => 'Header X-* con ' . $row['unique_values'] . ' valores y coverage ' . $row['coverage'],
                    'values' => $row['values'],
                ];
            }
        }
        foreach ($paramSummary as $row) {
            $n = strtolower((string) $row['name']);
            $interesting = false;
            foreach (['flow', 'template', 'campaign', 'purpose', 'event', 'type', 'auth', 'login', 'reset', 'verify'] as $kw) {
                if (str_contains($n, $kw)) {
                    $interesting = true;
                    break;
                }
            }
            if ($interesting || !empty($row['likely_identifier'])) {
                $out[] = [
                    'field' => 'url.param.' . $row['name'],
                    'why' => 'Parámetro URL con ' . $row['unique_values'] . ' valores',
                    'values' => $row['values'],
                ];
            }
        }
        return array_slice($out, 0, 20);
    }
}
