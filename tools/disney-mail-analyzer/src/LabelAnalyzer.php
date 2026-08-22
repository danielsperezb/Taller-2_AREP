<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class LabelAnalyzer
{
    /**
     * @param array<string,string> $labels key "imap1:UID"
     * @param list<array<string,mixed>> $messages
     * @param array<string,mixed> $disc
     * @return array<string,mixed>
     */
    public function analyze(array $labels, array $messages, array $disc): array
    {
        if ($labels === []) {
            return [
                'enabled' => false,
                'message' => 'Sin labels.json o vacío.',
                'metrics' => [],
                'strength' => 'INSUFFICIENT_DATA',
                'proposed_classifier' => null,
            ];
        }

        $labeled = [];
        foreach ($messages as $i => $msg) {
            $key = ($msg['account_id'] ?? '') . ':' . ($msg['uid'] ?? '');
            if (isset($labels[$key])) {
                $labeled[] = [
                    'index' => $i,
                    'key' => $key,
                    'label' => $labels[$key],
                    'message' => $msg,
                ];
            }
        }

        $support = count($labeled);
        if ($support < 5) {
            $strength = 'INSUFFICIENT_DATA';
        } elseif ($support < 10) {
            $strength = 'WEAK';
        } elseif ($support < 20) {
            $strength = 'MODERATE';
        } else {
            $strength = 'STRONG';
        }

        $metrics = [];
        $best = null;
        foreach (($disc['features'] ?? []) as $feat) {
            if (($feat['discriminative_score'] ?? 0) < 50) {
                continue;
            }
            $field = $feat['field'];
            $predictions = [];
            $valueToLabel = [];
            foreach ($labeled as $row) {
                $val = $this->getFieldValue($row['message'], $field);
                if ($val === null || $val === '') {
                    continue;
                }
                $valueToLabel[$val][] = $row['label'];
            }
            $mapping = [];
            foreach ($valueToLabel as $val => $labs) {
                $c = array_count_values($labs);
                arsort($c);
                $mapping[$val] = (string) key($c);
            }

            $tp = $fp = $fn = 0;
            $byClass = [];
            foreach ($labeled as $row) {
                $val = $this->getFieldValue($row['message'], $field);
                $pred = $mapping[$val] ?? 'unknown';
                $true = $row['label'];
                $byClass[$true]['support'] = ($byClass[$true]['support'] ?? 0) + 1;
                if ($pred === $true) {
                    $tp++;
                    $byClass[$true]['tp'] = ($byClass[$true]['tp'] ?? 0) + 1;
                } else {
                    $fp++;
                    $fn++;
                    $byClass[$true]['fn'] = ($byClass[$true]['fn'] ?? 0) + 1;
                    $byClass[$pred]['fp'] = ($byClass[$pred]['fp'] ?? 0) + 1;
                }
            }
            $total = max(1, count($labeled));
            $accuracy = $tp / $total;
            $item = [
                'field' => $field,
                'accuracy' => round($accuracy * 100, 1),
                'support' => $support,
                'mapping' => $mapping,
                'false_positives' => $fp,
                'false_negatives' => $fn,
                'by_class' => $byClass,
            ];
            // F1 macro rough
            $f1s = [];
            foreach ($byClass as $cls => $st) {
                $ctp = $st['tp'] ?? 0;
                $cfp = $st['fp'] ?? 0;
                $cfn = $st['fn'] ?? 0;
                $prec = ($ctp + $cfp) > 0 ? $ctp / ($ctp + $cfp) : 0;
                $rec = ($ctp + $cfn) > 0 ? $ctp / ($ctp + $cfn) : 0;
                $f1s[] = ($prec + $rec) > 0 ? 2 * $prec * $rec / ($prec + $rec) : 0;
                $item['by_class'][$cls]['precision'] = round($prec * 100, 1);
                $item['by_class'][$cls]['recall'] = round($rec * 100, 1);
                $item['by_class'][$cls]['f1'] = round(end($f1s) * 100, 1);
            }
            $item['f1_macro'] = $f1s ? round(array_sum($f1s) / count($f1s) * 100, 1) : 0;
            $metrics[] = $item;
            if ($best === null || $item['accuracy'] > $best['accuracy']) {
                $best = $item;
            }
        }

        usort($metrics, fn ($a, $b) => $b['accuracy'] <=> $a['accuracy']);

        if ($best && $support >= 20 && ($best['accuracy'] ?? 0) >= 99) {
            $strength = 'VERY_STRONG';
        } elseif ($best && $support >= 20 && ($best['accuracy'] ?? 0) >= 95) {
            $strength = 'STRONG';
        }

        $proposed = null;
        if ($best && ($best['accuracy'] ?? 0) >= 90 && $support >= 10) {
            $proposed = $this->proposeClassifier($best);
        }

        return [
            'enabled' => true,
            'labeled_count' => $support,
            'strength' => $strength,
            'metrics' => array_slice($metrics, 0, 15),
            'best' => $best,
            'proposed_classifier' => $proposed,
        ];
    }

    private function getFieldValue(array $msg, string $field): ?string
    {
        $f = $msg['features'] ?? [];
        $fp = $msg['fingerprints'] ?? [];
        return match (true) {
            isset($fp[$field]) => (string) $fp[$field],
            isset($f[$field]) => is_scalar($f[$field]) ? (string) $f[$field] : null,
            str_starts_with($field, 'header.') => (string) ($f['special_headers'][substr($field, 7)] ?? ''),
            str_starts_with($field, 'x.') => (string) ($f['x_categorical'][substr($field, 2) . '::__raw'] ?? $f['x_categorical'][substr($field, 2)] ?? ''),
            str_starts_with($field, 'url.param.') => (string) ($f['url_param_categorical'][substr($field, 10)] ?? ''),
            default => null,
        };
    }

    private function proposeClassifier(array $best): string
    {
        $field = $best['field'];
        $lines = [
            '<?php',
            'declare(strict_types=1);',
            '',
            '/**',
            ' * PROPUESTA — NO integrar a producción automáticamente.',
            ' * Generado por Disney Mail Analyzer a partir de labels.json',
            ' * Field: ' . $field . ' accuracy=' . $best['accuracy'],
            ' */',
            'function classifyDisneyOtp(array $message): string',
            '{',
        ];

        if (str_starts_with($field, 'header.')) {
            $h = substr($field, 7);
            foreach ($best['mapping'] as $val => $label) {
                $lines[] = '    if (($message[\'headers\'][\'' . addslashes($h) . '\'] ?? \'\') === \'' . addslashes((string) $val) . '\') {';
                $lines[] = '        return \'' . addslashes((string) $label) . '\';';
                $lines[] = '    }';
                $lines[] = '';
            }
        } elseif ($field === 'src_value') {
            foreach ($best['mapping'] as $val => $label) {
                $lines[] = '    if (($message[\'src_value\'] ?? \'\') === \'' . addslashes((string) $val) . '\') {';
                $lines[] = '        return \'' . addslashes((string) $label) . '\';';
                $lines[] = '    }';
                $lines[] = '';
            }
        } else {
            $lines[] = '    // Feature: ' . $field;
            foreach ($best['mapping'] as $val => $label) {
                $lines[] = '    // ' . $val . ' => ' . $label;
            }
            $lines[] = '    $value = $message[\'features\'][\'' . addslashes($field) . '\'] ?? null;';
            $lines[] = '    $map = ' . var_export($best['mapping'], true) . ';';
            $lines[] = '    return $map[$value] ?? \'unknown\';';
            $lines[] = '}';
            return implode("\n", $lines) . "\n";
        }

        $lines[] = '    return \'unknown\';';
        $lines[] = '}';
        return implode("\n", $lines) . "\n";
    }
}
