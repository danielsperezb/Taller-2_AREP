<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

/**
 * Clustering determinista: fingerprints exactos + Jaccard sobre feature-sets + merge jerárquico simple.
 */
final class ClusterAnalyzer
{
    private float $mergeThreshold;
    private float $outlierThreshold;

    public function __construct(float $mergeThreshold = 0.82, float $outlierThreshold = 0.55)
    {
        $this->mergeThreshold = $mergeThreshold;
        $this->outlierThreshold = $outlierThreshold;
    }

    /**
     * @param list<array<string,mixed>> $messages
     * @return array<string,mixed>
     */
    public function analyze(array $messages): array
    {
        $n = count($messages);
        if ($n === 0) {
            return [
                'total' => 0,
                'exact_groups' => [],
                'clusters' => [],
                'outliers' => [],
                'summary' => 'Sin mensajes.',
            ];
        }

        // 1) Exact fingerprint buckets
        $exact = [];
        foreach ($messages as $idx => $msg) {
            $fp = $msg['fingerprints']['combined_fingerprint'] ?? ('idx_' . $idx);
            $exact[$fp][] = $idx;
        }
        uasort($exact, fn ($a, $b) => count($b) <=> count($a));

        $exactGroups = [];
        $letter = 'A';
        foreach ($exact as $fp => $indices) {
            $exactGroups[] = [
                'id' => $letter,
                'fingerprint' => $fp,
                'count' => count($indices),
                'indices' => $indices,
            ];
            $letter++;
            if ($letter === 'AA') {
                break; // safety
            }
        }

        // 2) Build feature sets for similarity
        $featureSets = [];
        foreach ($messages as $i => $msg) {
            $featureSets[$i] = $this->featureSet($msg);
        }

        // 3) Hierarchical-like greedy clustering starting from exact groups
        $clusters = [];
        $assigned = [];
        foreach ($exact as $fp => $indices) {
            // Find if can merge with existing cluster
            $bestCluster = null;
            $bestSim = 0.0;
            $centroidSet = $this->unionSet(array_map(fn ($i) => $featureSets[$i], $indices));
            foreach ($clusters as $cid => $cluster) {
                $sim = $this->jaccard($centroidSet, $cluster['feature_set']);
                if ($sim > $bestSim) {
                    $bestSim = $sim;
                    $bestCluster = $cid;
                }
            }
            if ($bestCluster !== null && $bestSim >= $this->mergeThreshold) {
                foreach ($indices as $i) {
                    $clusters[$bestCluster]['indices'][] = $i;
                    $assigned[$i] = $bestCluster;
                }
                $clusters[$bestCluster]['feature_set'] = $this->unionSet([
                    $clusters[$bestCluster]['feature_set'],
                    $centroidSet,
                ]);
                $clusters[$bestCluster]['fps'][] = $fp;
            } else {
                $cid = count($clusters);
                $clusters[$cid] = [
                    'indices' => $indices,
                    'feature_set' => $centroidSet,
                    'fps' => [$fp],
                ];
                foreach ($indices as $i) {
                    $assigned[$i] = $cid;
                }
            }
        }

        // 4) Outliers: singletons with low similarity to nearest large cluster
        $outliers = [];
        $finalClusters = [];
        foreach ($clusters as $cid => $cluster) {
            $count = count($cluster['indices']);
            if ($count === 1) {
                $i = $cluster['indices'][0];
                $nearest = $this->nearestClusterSimilarity($i, $clusters, $featureSets, $cid);
                if ($nearest['sim'] < $this->outlierThreshold) {
                    $outliers[] = [
                        'index' => $i,
                        'reason' => 'Baja similitud con clusters (' . round($nearest['sim'] * 100, 1) . '%)',
                        'nearest_cluster' => $nearest['id'],
                        'similarity' => $nearest['sim'],
                    ];
                    continue;
                }
            }
            $finalClusters[] = $cluster;
        }

        // Sort by size
        usort($finalClusters, fn ($a, $b) => count($b['indices']) <=> count($a['indices']));

        $labeled = [];
        $label = 'A';
        foreach ($finalClusters as $cluster) {
            $indices = $cluster['indices'];
            $internal = $this->internalSimilarity($indices, $featureSets);
            $nearest = $this->nearestOtherCluster($cluster, $finalClusters, $featureSets);
            $medoid = $this->medoid($indices, $featureSets);
            $labeled[] = [
                'id' => $label,
                'count' => count($indices),
                'percentage' => $n > 0 ? round(count($indices) * 100 / $n, 1) : 0,
                'internal_similarity' => round($internal * 100, 1),
                'nearest_cluster' => $nearest['id'],
                'separation' => round((1 - $nearest['sim']) * 100, 1),
                'indices' => $indices,
                'medoid_index' => $medoid,
                'fingerprints' => $cluster['fps'],
                'feature_set' => array_values($cluster['feature_set']),
            ];
            $label++;
        }

        $mainCount = 0;
        foreach ($labeled as $c) {
            if ($c['percentage'] >= 10) {
                $mainCount += $c['count'];
            }
        }
        $mainPct = $n > 0 ? round($mainCount * 100 / $n, 1) : 0;
        $summary = sprintf(
            'Total: %d. Clusters: %d. Outliers: %d. Familias principales (>=10%%) cubren %s%%.',
            $n,
            count($labeled),
            count($outliers),
            (string) $mainPct
        );

        return [
            'total' => $n,
            'exact_groups' => array_map(static function ($g) {
                return [
                    'id' => $g['id'],
                    'fingerprint' => $g['fingerprint'],
                    'count' => $g['count'],
                ];
            }, $exactGroups),
            'clusters' => $labeled,
            'outliers' => $outliers,
            'summary' => $summary,
            'main_family_coverage_pct' => $mainPct,
        ];
    }

    /**
     * @param array<string,mixed> $msg
     * @return array<string,true>
     */
    public function featureSet(array $msg): array
    {
        $f = $msg['features'] ?? [];
        $fp = $msg['fingerprints'] ?? [];
        $items = [];
        $items[] = 'html:' . ($fp['html_structure_fingerprint'] ?? '');
        $items[] = 'text:' . ($fp['text_template_fingerprint'] ?? '');
        $items[] = 'url:' . ($fp['url_structure_fingerprint'] ?? '');
        $items[] = 'mime:' . ($fp['mime_fingerprint'] ?? '');
        $items[] = 'hdr:' . ($fp['header_fingerprint'] ?? '');
        $items[] = 'from:' . ($f['from_domain'] ?? '');
        $items[] = 'subj:' . ($f['subject_normalized'] ?? '');
        $items[] = 'src_template:' . ($f['src_template'] ?? '');
        $items[] = 'src_locale:' . ($f['src_locale'] ?? '');
        $items[] = 'lang:' . ($f['language'] ?? '');
        $items[] = 'ct:' . ($f['content_type_structure'] ?? '');
        foreach (($f['x_header_names'] ?? []) as $xn) {
            $items[] = 'xname:' . $xn;
        }
        foreach (($f['special_headers'] ?? []) as $k => $v) {
            $items[] = 'special:' . $k . '=' . $this->shortVal((string) $v);
        }
        foreach (($f['url_param_categorical'] ?? []) as $k => $v) {
            $items[] = 'up:' . $k . '=' . $this->shortVal((string) $v);
        }
        foreach (($f['class_names'] ?? []) as $c) {
            $items[] = 'class:' . $c;
        }
        $set = [];
        foreach ($items as $it) {
            if ($it !== '' && !str_ends_with($it, ':')) {
                $set[$it] = true;
            }
        }
        return $set;
    }

    public function jaccard(array $a, array $b): float
    {
        if ($a === [] && $b === []) {
            return 1.0;
        }
        $inter = 0;
        foreach ($a as $k => $_) {
            if (isset($b[$k])) {
                $inter++;
            }
        }
        $union = count($a) + count($b) - $inter;
        return $union > 0 ? $inter / $union : 0.0;
    }

    /** @param list<array<string,true>> $sets */
    private function unionSet(array $sets): array
    {
        $out = [];
        foreach ($sets as $s) {
            foreach ($s as $k => $_) {
                $out[$k] = true;
            }
        }
        return $out;
    }

    private function shortVal(string $v): string
    {
        $v = trim($v);
        if (strlen($v) > 60) {
            return substr($v, 0, 30) . '…';
        }
        return $v;
    }

    /** @param list<int> $indices */
    private function internalSimilarity(array $indices, array $featureSets): float
    {
        $c = count($indices);
        if ($c <= 1) {
            return 1.0;
        }
        // Sample pairs for performance
        $sum = 0.0;
        $n = 0;
        $limit = min($c, 40);
        for ($i = 0; $i < $limit; $i++) {
            for ($j = $i + 1; $j < $limit; $j++) {
                $sum += $this->jaccard($featureSets[$indices[$i]], $featureSets[$indices[$j]]);
                $n++;
            }
        }
        return $n > 0 ? $sum / $n : 1.0;
    }

    private function nearestClusterSimilarity(int $idx, array $clusters, array $featureSets, int $excludeCid): array
    {
        $best = ['id' => null, 'sim' => 0.0];
        $label = 'A';
        foreach ($clusters as $cid => $cluster) {
            $id = $label;
            $label++;
            if ($cid === $excludeCid) {
                continue;
            }
            if (count($cluster['indices']) < 2) {
                continue;
            }
            $sim = $this->jaccard($featureSets[$idx], $cluster['feature_set']);
            if ($sim > $best['sim']) {
                $best = ['id' => $id, 'sim' => $sim];
            }
        }
        return $best;
    }

    private function nearestOtherCluster(array $cluster, array $all, array $featureSets): array
    {
        $best = ['id' => null, 'sim' => 0.0];
        foreach ($all as $other) {
            if ($other === $cluster) {
                continue;
            }
            // compare feature sets
            // We don't have id yet — compute by medoid similarity later; use feature_set
        }
        // Recompute with temporary ids
        $label = 'A';
        foreach ($all as $other) {
            $id = $label;
            $label++;
            if ($other['indices'] === $cluster['indices']) {
                continue;
            }
            $sim = $this->jaccard($cluster['feature_set'], $other['feature_set']);
            if ($sim > $best['sim']) {
                $best = ['id' => $id, 'sim' => $sim];
            }
        }
        return $best;
    }

    /** @param list<int> $indices */
    private function medoid(array $indices, array $featureSets): int
    {
        if (count($indices) === 1) {
            return $indices[0];
        }
        $bestIdx = $indices[0];
        $bestScore = -1.0;
        $sample = array_slice($indices, 0, min(60, count($indices)));
        foreach ($sample as $i) {
            $sum = 0.0;
            foreach ($sample as $j) {
                if ($i === $j) {
                    continue;
                }
                $sum += $this->jaccard($featureSets[$i], $featureSets[$j]);
            }
            if ($sum > $bestScore) {
                $bestScore = $sum;
                $bestIdx = $i;
            }
        }
        return $bestIdx;
    }
}
