<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class DiscriminativeAnalyzer
{
    /**
     * @param list<array<string,mixed>> $messages
     * @param array<string,mixed> $clusterResult
     * @return array<string,mixed>
     */
    public function analyze(array $messages, array $clusterResult): array
    {
        $clusters = $clusterResult['clusters'] ?? [];
        if (count($clusters) < 1) {
            return [
                'features' => [],
                'pairwise' => [],
                'candidates' => [],
                'dynamic_fields' => [],
            ];
        }

        // Collect candidate feature values per message
        $fieldValues = [];
        foreach ($messages as $i => $msg) {
            foreach ($this->extractFields($msg) as $field => $value) {
                $fieldValues[$field][$i] = $value;
            }
        }

        // Dynamic detection by uniqueness ratio
        $dynamicFields = [];
        $n = count($messages);
        foreach ($fieldValues as $field => $map) {
            $coverage = count($map);
            $unique = count(array_unique(array_map('strval', $map)));
            $uniqueness = $coverage > 0 ? $unique / $coverage : 0;
            $likelyDynamic = $coverage >= 5 && $uniqueness >= 0.9;
            $dynamicFields[$field] = [
                'coverage' => $coverage,
                'unique' => $unique,
                'uniqueness_ratio' => round($uniqueness, 3),
                'likely_dynamic' => $likelyDynamic,
            ];
        }

        $featureStats = [];
        foreach ($fieldValues as $field => $map) {
            $coverage = count($map);
            $unique = count(array_unique(array_map('strval', $map)));
            $uniqueness = $coverage > 0 ? $unique / $coverage : 0;
            $entropy = $this->entropy(array_count_values(array_map('strval', $map)));

            // Cluster purity / stability
            $puritySum = 0.0;
            $stabilitySum = 0.0;
            $clusterCount = 0;
            $valueToCluster = [];
            foreach ($clusters as $cluster) {
                $vals = [];
                foreach ($cluster['indices'] as $idx) {
                    if (isset($map[$idx])) {
                        $vals[] = (string) $map[$idx];
                    }
                }
                if ($vals === []) {
                    continue;
                }
                $clusterCount++;
                $counts = array_count_values($vals);
                arsort($counts);
                $topCount = (int) reset($counts);
                $topVal = (string) key($counts);
                $purity = $topCount / count($vals);
                $puritySum += $purity;
                $stabilitySum += $purity;
                $valueToCluster[$topVal][] = $cluster['id'];
            }
            $clusterPurity = $clusterCount > 0 ? $puritySum / $clusterCount : 0;
            $stability = $clusterCount > 0 ? $stabilitySum / $clusterCount : 0;

            // Discriminative: values map cleanly to clusters and differ across clusters
            $separates = 0;
            $pairTotal = 0;
            for ($a = 0; $a < count($clusters); $a++) {
                for ($b = $a + 1; $b < count($clusters); $b++) {
                    $pairTotal++;
                    $modeA = $this->modeForCluster($map, $clusters[$a]['indices']);
                    $modeB = $this->modeForCluster($map, $clusters[$b]['indices']);
                    if ($modeA !== null && $modeB !== null && $modeA !== $modeB) {
                        $separates++;
                    }
                }
            }
            $sepRatio = $pairTotal > 0 ? $separates / $pairTotal : 0;

            $score = 0.0;
            $covRatio = $n > 0 ? $coverage / $n : 0;
            if (($dynamicFields[$field]['likely_dynamic'] ?? false) === true) {
                $score = max(0, 15 * $covRatio);
            } elseif ($unique <= 1) {
                $score = 5 * $covRatio; // static same everywhere
            } else {
                $score = 100 * (
                    0.35 * $sepRatio +
                    0.25 * $clusterPurity +
                    0.20 * $stability +
                    0.15 * $covRatio +
                    0.05 * max(0, 1 - $uniqueness)
                );
                // Bonus for few categorical values
                if ($unique <= count($clusters) + 1 && $unique >= 2) {
                    $score = min(100, $score + 10);
                }
            }

            $classification = $this->classifyFeature(
                (bool) ($dynamicFields[$field]['likely_dynamic'] ?? false),
                $unique,
                $score,
                $covRatio,
                $sepRatio
            );

            $featureStats[$field] = [
                'field' => $field,
                'coverage' => $coverage,
                'coverage_ratio' => round($covRatio, 3),
                'uniqueness_ratio' => round($uniqueness, 3),
                'unique_values' => $unique,
                'cluster_purity' => round($clusterPurity * 100, 1),
                'stability' => round($stability * 100, 1),
                'entropy' => round($entropy, 3),
                'discriminative_score' => (int) round($score),
                'classification' => $classification,
                'modes_by_cluster' => $this->modesByCluster($map, $clusters),
            ];
        }

        uasort($featureStats, fn ($a, $b) => $b['discriminative_score'] <=> $a['discriminative_score']);

        $candidates = array_values(array_filter($featureStats, static function ($f) {
            return in_array($f['classification'], ['POTENTIAL_CLASSIFIER', 'STRONG_CLASSIFIER'], true)
                && $f['discriminative_score'] >= 70;
        }));

        // Pairwise for top clusters
        $pairwise = [];
        $top = array_slice($clusters, 0, 3);
        for ($i = 0; $i < count($top); $i++) {
            for ($j = $i + 1; $j < count($top); $j++) {
                $a = $top[$i];
                $b = $top[$j];
                $rows = [];
                foreach ($featureStats as $stat) {
                    $modeA = $stat['modes_by_cluster'][$a['id']]['value'] ?? null;
                    $modeB = $stat['modes_by_cluster'][$b['id']]['value'] ?? null;
                    if ($modeA === null && $modeB === null) {
                        continue;
                    }
                    $power = ($modeA !== null && $modeB !== null && $modeA !== $modeB)
                        ? $stat['discriminative_score']
                        : 0;
                    $rows[] = [
                        'feature' => $stat['field'],
                        'cluster_a' => $modeA,
                        'cluster_b' => $modeB,
                        'coverage' => $stat['coverage'],
                        'stability' => $stat['stability'],
                        'score' => $stat['discriminative_score'],
                        'discriminative_power' => $power,
                    ];
                }
                usort($rows, fn ($x, $y) => $y['discriminative_power'] <=> $x['discriminative_power']);
                $pairwise[] = [
                    'a' => $a['id'],
                    'b' => $b['id'],
                    'rows' => array_slice($rows, 0, 40),
                ];
            }
        }

        return [
            'features' => array_values($featureStats),
            'pairwise' => $pairwise,
            'candidates' => array_slice($candidates, 0, 20),
            'dynamic_fields' => $dynamicFields,
        ];
    }

    /**
     * @param array<string,mixed> $msg
     * @return array<string,string>
     */
    private function extractFields(array $msg): array
    {
        $f = $msg['features'] ?? [];
        $out = [];
        $out['from_domain'] = (string) ($f['from_domain'] ?? '');
        $out['return_path_domain'] = (string) ($f['return_path_domain'] ?? '');
        $out['message_id_domain'] = (string) ($f['message_id_domain'] ?? '');
        $out['subject_normalized'] = (string) ($f['subject_normalized'] ?? '');
        $out['src_value'] = (string) ($f['src_value'] ?? '');
        $out['src_template'] = (string) ($f['src_template'] ?? '');
        $out['src_locale'] = (string) ($f['src_locale'] ?? '');
        $out['language'] = (string) ($f['language'] ?? '');
        $out['html_structure_fingerprint'] = (string) ($msg['fingerprints']['html_structure_fingerprint'] ?? '');
        $out['text_template_fingerprint'] = (string) ($msg['fingerprints']['text_template_fingerprint'] ?? '');
        $out['url_structure_fingerprint'] = (string) ($msg['fingerprints']['url_structure_fingerprint'] ?? '');
        $out['mime_fingerprint'] = (string) ($msg['fingerprints']['mime_fingerprint'] ?? '');
        $out['header_fingerprint'] = (string) ($msg['fingerprints']['header_fingerprint'] ?? '');
        $out['combined_fingerprint'] = (string) ($msg['fingerprints']['combined_fingerprint'] ?? '');
        $out['content_type_structure'] = (string) ($f['content_type_structure'] ?? '');
        $out['html_length_bucket'] = (string) ($f['html_length_bucket'] ?? '');
        $out['account_id'] = (string) ($f['account_id'] ?? $msg['account_id'] ?? '');

        if (!empty($f['locale']['region'])) {
            $out['locale_region'] = (string) $f['locale']['region'];
            $out['locale_lang'] = (string) ($f['locale']['lang'] ?? '');
        }

        foreach (($f['special_headers'] ?? []) as $k => $v) {
            $out['header.' . $k] = $this->short((string) $v);
        }
        foreach (($f['x_categorical'] ?? []) as $k => $v) {
            if (str_ends_with($k, '::__raw')) {
                $out['x.' . substr($k, 0, -7)] = $this->short((string) $v);
            }
        }
        foreach (($f['url_param_categorical'] ?? []) as $k => $v) {
            $out['url.param.' . $k] = $this->short((string) $v);
        }
        // top url hosts as presence flags are less useful; keep primary host set hash
        $hosts = $f['url_hosts'] ?? [];
        sort($hosts);
        $out['url_hosts_set'] = implode(',', $hosts);

        // Remove empties
        return array_filter($out, static fn ($v) => $v !== '' && $v !== null);
    }

    private function short(string $v): string
    {
        return strlen($v) > 120 ? substr($v, 0, 117) . '…' : $v;
    }

    /** @param array<string,int> $counts */
    private function entropy(array $counts): float
    {
        $total = array_sum($counts);
        if ($total <= 0) {
            return 0.0;
        }
        $h = 0.0;
        foreach ($counts as $c) {
            $p = $c / $total;
            if ($p > 0) {
                $h -= $p * log($p, 2);
            }
        }
        return $h;
    }

    /** @param list<int> $indices */
    private function modeForCluster(array $map, array $indices): ?string
    {
        $vals = [];
        foreach ($indices as $i) {
            if (isset($map[$i])) {
                $vals[] = (string) $map[$i];
            }
        }
        if ($vals === []) {
            return null;
        }
        $counts = array_count_values($vals);
        arsort($counts);
        return (string) key($counts);
    }

    private function modesByCluster(array $map, array $clusters): array
    {
        $out = [];
        foreach ($clusters as $cluster) {
            $vals = [];
            foreach ($cluster['indices'] as $i) {
                if (isset($map[$i])) {
                    $vals[] = (string) $map[$i];
                }
            }
            if ($vals === []) {
                $out[$cluster['id']] = ['value' => null, 'ratio' => 0, 'count' => 0];
                continue;
            }
            $counts = array_count_values($vals);
            arsort($counts);
            $top = (string) key($counts);
            $c = (int) reset($counts);
            $out[$cluster['id']] = [
                'value' => $top,
                'ratio' => round($c / count($vals), 3),
                'count' => $c,
                'support' => count($vals),
            ];
        }
        return $out;
    }

    private function classifyFeature(bool $dynamic, int $unique, float $score, float $cov, float $sep): string
    {
        if ($cov < 0.2) {
            return 'UNKNOWN';
        }
        if ($dynamic) {
            return 'DYNAMIC';
        }
        if ($unique <= 1) {
            return 'STATIC';
        }
        if ($score >= 85 && $sep >= 0.8) {
            return 'STRONG_CLASSIFIER';
        }
        if ($score >= 70) {
            return 'POTENTIAL_CLASSIFIER';
        }
        if ($score < 25 && $unique > 10) {
            return 'NOISE';
        }
        return 'UNKNOWN';
    }
}
