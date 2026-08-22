<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class ConfounderAnalyzer
{
    /**
     * @param list<array<string,mixed>> $messages
     * @param array<string,mixed> $clusterResult
     * @param array<string,mixed> $disc
     * @return array{warnings:list<string>,confounders:list<array<string,mixed>>}
     */
    public function analyze(array $messages, array $clusterResult, array $disc): array
    {
        $warnings = [];
        $confounders = [];
        $clusters = $clusterResult['clusters'] ?? [];
        if (count($clusters) < 2) {
            return compact('warnings', 'confounders');
        }

        $metaFields = [
            'account_id' => [],
            'month' => [],
            'locale_region' => [],
            'from_domain' => [],
            'language' => [],
        ];

        foreach ($messages as $i => $msg) {
            $metaFields['account_id'][$i] = (string) ($msg['account_id'] ?? '');
            $ts = strtotime((string) ($msg['date'] ?? $msg['internal_date'] ?? '')) ?: null;
            $metaFields['month'][$i] = $ts ? date('Y-m', $ts) : '';
            $metaFields['locale_region'][$i] = (string) ($msg['features']['locale']['region'] ?? '');
            $metaFields['from_domain'][$i] = (string) ($msg['features']['from_domain'] ?? '');
            $metaFields['language'][$i] = (string) ($msg['features']['language'] ?? '');
        }

        foreach (($disc['candidates'] ?? []) as $cand) {
            $field = $cand['field'];
            foreach ($metaFields as $metaName => $metaMap) {
                $corr = $this->correlationWithClusterSeparation($field, $cand, $metaMap, $clusters, $messages);
                if ($corr >= 0.9) {
                    $msg = "WARNING: {$field} separa clusters, pero también está ~" . round($corr * 100) . "% correlacionado con {$metaName}. Puede ser confounder (p.ej. cambio de plantilla / cuenta / locale), no tipo de flujo.";
                    $warnings[] = $msg;
                    $confounders[] = [
                        'feature' => $field,
                        'confounder' => $metaName,
                        'correlation' => round($corr, 3),
                        'feature_score' => $cand['discriminative_score'],
                    ];
                }
            }
        }

        // Account-perfect separation penalty notice
        if ($this->accountPerfectSplit($clusters, $messages)) {
            $warnings[] = 'WARNING: Los clusters principales se alinean casi perfectamente con account_id. No asumir flujos distintos.';
        }

        return compact('warnings', 'confounders');
    }

    private function correlationWithClusterSeparation(string $field, array $cand, array $metaMap, array $clusters, array $messages): float
    {
        // Compare whether meta modes differ across clusters similarly to feature
        $featureModes = $cand['modes_by_cluster'] ?? [];
        $samePattern = 0;
        $pairs = 0;
        for ($i = 0; $i < count($clusters); $i++) {
            for ($j = $i + 1; $j < count($clusters); $j++) {
                $a = $clusters[$i]['id'];
                $b = $clusters[$j]['id'];
                $fa = $featureModes[$a]['value'] ?? null;
                $fb = $featureModes[$b]['value'] ?? null;
                if ($fa === null || $fb === null) {
                    continue;
                }
                $pairs++;
                $ma = $this->mode($metaMap, $clusters[$i]['indices']);
                $mb = $this->mode($metaMap, $clusters[$j]['indices']);
                $featureDiffers = $fa !== $fb;
                $metaDiffers = $ma !== null && $mb !== null && $ma !== $mb && $ma !== '' && $mb !== '';
                if ($featureDiffers && $metaDiffers) {
                    $samePattern++;
                } elseif (!$featureDiffers && !$metaDiffers) {
                    $samePattern++;
                }
            }
        }
        return $pairs > 0 ? $samePattern / $pairs : 0.0;
    }

    /** @param list<int> $indices */
    private function mode(array $map, array $indices): ?string
    {
        $vals = [];
        foreach ($indices as $i) {
            if (($map[$i] ?? '') !== '') {
                $vals[] = (string) $map[$i];
            }
        }
        if ($vals === []) {
            return null;
        }
        $c = array_count_values($vals);
        arsort($c);
        return (string) key($c);
    }

    private function accountPerfectSplit(array $clusters, array $messages): bool
    {
        if (count($clusters) < 2) {
            return false;
        }
        $top = array_slice($clusters, 0, 2);
        $accounts = [];
        foreach ($top as $c) {
            $vals = [];
            foreach ($c['indices'] as $i) {
                $vals[] = (string) ($messages[$i]['account_id'] ?? '');
            }
            $counts = array_count_values($vals);
            arsort($counts);
            $accounts[] = (string) key($counts);
        }
        return $accounts[0] !== $accounts[1]
            && $this->purity($top[0], $messages) >= 0.95
            && $this->purity($top[1], $messages) >= 0.95;
    }

    private function purity(array $cluster, array $messages): float
    {
        $vals = [];
        foreach ($cluster['indices'] as $i) {
            $vals[] = (string) ($messages[$i]['account_id'] ?? '');
        }
        if ($vals === []) {
            return 0;
        }
        $c = array_count_values($vals);
        return max($c) / count($vals);
    }
}
