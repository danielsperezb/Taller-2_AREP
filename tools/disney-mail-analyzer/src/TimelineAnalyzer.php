<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class TimelineAnalyzer
{
    /**
     * @param list<array<string,mixed>> $messages
     * @param array<string,mixed> $clusterResult
     * @return array<string,mixed>
     */
    public function analyze(array $messages, array $clusterResult): array
    {
        $clusters = [];
        foreach ($clusterResult['clusters'] ?? [] as $cluster) {
            $dates = [];
            foreach ($cluster['indices'] as $i) {
                $ts = $this->toTimestamp($messages[$i]['date'] ?? $messages[$i]['internal_date'] ?? null);
                if ($ts !== null) {
                    $dates[] = $ts;
                }
            }
            sort($dates);
            $byMonth = [];
            foreach ($dates as $ts) {
                $m = date('Y-m', $ts);
                $byMonth[$m] = ($byMonth[$m] ?? 0) + 1;
            }
            $clusters[$cluster['id']] = [
                'id' => $cluster['id'],
                'count' => $cluster['count'],
                'first' => $dates ? date('c', $dates[0]) : null,
                'last' => $dates ? date('c', $dates[count($dates) - 1]) : null,
                'by_month' => $byMonth,
                'span_days' => $dates ? (int) round(($dates[count($dates) - 1] - $dates[0]) / 86400) : 0,
            ];
        }

        // Detect possible template replacement (non-overlapping eras)
        $warnings = [];
        $ids = array_keys($clusters);
        for ($i = 0; $i < count($ids); $i++) {
            for ($j = $i + 1; $j < count($ids); $j++) {
                $a = $clusters[$ids[$i]];
                $b = $clusters[$ids[$j]];
                if (!$a['first'] || !$a['last'] || !$b['first'] || !$b['last']) {
                    continue;
                }
                $aFirst = strtotime($a['first']);
                $aLast = strtotime($a['last']);
                $bFirst = strtotime($b['first']);
                $bLast = strtotime($b['last']);
                $overlap = min($aLast, $bLast) - max($aFirst, $bFirst);
                if ($overlap < 0 && $a['count'] >= 10 && $b['count'] >= 10) {
                    $warnings[] = sprintf(
                        'Clusters %s y %s casi no se solapan en el tiempo (%s→%s vs %s→%s). Puede ser cambio de plantilla, no distinto flujo OTP.',
                        $a['id'],
                        $b['id'],
                        date('Y-m-d', $aFirst),
                        date('Y-m-d', $aLast),
                        date('Y-m-d', $bFirst),
                        date('Y-m-d', $bLast)
                    );
                }
            }
        }

        return [
            'clusters' => array_values($clusters),
            'warnings' => $warnings,
        ];
    }

    private function toTimestamp(mixed $date): ?int
    {
        if ($date === null || $date === '') {
            return null;
        }
        $ts = strtotime((string) $date);
        return $ts === false ? null : $ts;
    }
}
