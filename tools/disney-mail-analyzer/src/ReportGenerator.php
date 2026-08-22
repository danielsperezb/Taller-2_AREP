<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class ReportGenerator
{
    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    /** @param array<string,mixed> $analysis */
    public function generate(array $analysis): void
    {
        $out = $this->config->outputDir;
        $this->writeJson($out . '/disney-analysis.json', $this->stripHeavy($analysis));
        $this->writeJson($out . '/cluster_summary.json', [
            'total' => $analysis['cluster']['total'] ?? 0,
            'clusters' => array_map(static function ($c) {
                $copy = $c;
                unset($copy['feature_set'], $copy['indices']);
                return $copy;
            }, $analysis['cluster']['clusters'] ?? []),
            'outliers' => $analysis['cluster']['outliers'] ?? [],
            'exact_groups' => $analysis['cluster']['exact_groups'] ?? [],
            'summary' => $analysis['cluster']['summary'] ?? '',
        ]);
        $this->writeJson($out . '/features.json', $analysis['discriminative'] ?? []);
        $this->writeJson($out . '/outliers.json', $analysis['cluster']['outliers'] ?? []);
        $this->writeJson($out . '/ai_analysis_input.json', $analysis['ai_input'] ?? []);
        $this->writeJson($out . '/identifiers.json', $analysis['inventory'] ?? []);

        file_put_contents($out . '/disney-analysis.txt', $this->buildTxt($analysis));
        file_put_contents($out . '/disney-analysis.html', $this->buildHtml($analysis));
        file_put_contents($out . '/ai_conclusion.txt', (string) ($analysis['ai_conclusion'] ?? ''));

        if (!empty($analysis['labels']['proposed_classifier'])) {
            file_put_contents($out . '/proposed_classifier.php', $analysis['labels']['proposed_classifier']);
        }
    }

    private function writeJson(string $path, mixed $data): void
    {
        file_put_contents(
            $path,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    /** @param array<string,mixed> $analysis @return array<string,mixed> */
    private function stripHeavy(array $analysis): array
    {
        if (isset($analysis['messages']) && is_array($analysis['messages'])) {
            foreach ($analysis['messages'] as &$m) {
                unset($m['html'], $m['header_raw'], $m['raw_eml'], $m['text_plain']);
                if (isset($m['html_analysis']['html'])) {
                    $m['html_analysis']['html'] = '[omitted]';
                }
                if (isset($m['html_analysis']['style_blocks'])) {
                    $m['html_analysis']['style_blocks'] = ['[omitted]'];
                }
            }
            unset($m);
        }
        return $analysis;
    }

    /** @param array<string,mixed> $a */
    private function buildTxt(array $a): string
    {
        $lines = [
            '====================================',
            'DISNEY MAIL ANALYZER',
            '====================================',
            '',
        ];
        foreach ($a['account_status'] ?? [] as $id => $st) {
            $lines[] = strtoupper((string) $id) . ': ' . (!empty($st['ok']) ? 'OK' : 'FAIL')
                . (!empty($st['error']) ? ' — ' . $st['error'] : '');
        }
        $lines[] = '';
        $lines[] = 'Disney emails found: ' . ($a['totals']['disney'] ?? 0);
        $lines[] = 'IMAP1: ' . ($a['totals']['imap1'] ?? 0);
        $lines[] = 'IMAP2: ' . ($a['totals']['imap2'] ?? 0);
        $lines[] = '';
        $lines[] = 'Main clusters:';
        foreach ($a['cluster']['clusters'] ?? [] as $c) {
            $lines[] = sprintf(
                '  %s: %d (%.1f%%) internal=%.1f%% sep=%s',
                $c['id'],
                $c['count'],
                $c['percentage'],
                $c['internal_similarity'],
                $c['separation']
            );
        }
        $lines[] = 'Outliers: ' . count($a['cluster']['outliers'] ?? []);
        $lines[] = '';
        $lines[] = 'Strong classifier candidates: ' . count($a['discriminative']['candidates'] ?? []);
        foreach (array_slice($a['discriminative']['candidates'] ?? [], 0, 5) as $i => $cand) {
            $lines[] = ($i + 1) . '. ' . $cand['field'] . ' — Score ' . $cand['discriminative_score'];
        }
        $lines[] = '';
        $inv = $a['inventory'] ?? [];
        $lines[] = 'Identificadores (muestra profunda):';
        $lines[] = '  Asuntos distintos: ' . ($inv['unique_subjects'] ?? 0);
        $lines[] = '  SRC distintos: ' . ($inv['unique_src'] ?? 0);
        $lines[] = '  Con OTP: ' . ($inv['with_otp'] ?? 0) . ' (' . ($inv['otp_rate_pct'] ?? 0) . '%)';
        foreach ($inv['candidate_identifiers'] ?? [] as $id) {
            $lines[] = '  - ' . ($id['field'] ?? '') . ': ' . ($id['why'] ?? '');
        }
        $lines[] = '';
        foreach (array_merge($a['timeline']['warnings'] ?? [], $a['confounders']['warnings'] ?? []) as $w) {
            $lines[] = ' - ' . $w;
        }
        $lines[] = '';
        $lines[] = 'CONCLUSIÓN SIMPLE';
        $lines[] = (string) ($a['simple_conclusion'] ?? '');
        $lines[] = '';
        $lines[] = 'Report: output/disney-analysis.html';
        return implode("\n", $lines) . "\n";
    }

    /** @param array<string,mixed> $a */
    private function buildHtml(array $a): string
    {
        $debug = $this->config->debugFullValues;
        $e = static fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $metrics = [
            'TOTAL DISNEY' => (string) ($a['totals']['disney'] ?? 0),
            'IMAP 1' => (string) ($a['totals']['imap1'] ?? 0),
            'IMAP 2' => (string) ($a['totals']['imap2'] ?? 0),
            'CLUSTERS' => (string) count($a['cluster']['clusters'] ?? []),
            'OUTLIERS' => (string) count($a['cluster']['outliers'] ?? []),
            'CANDIDATOS' => (string) count($a['discriminative']['candidates'] ?? []),
        ];
        $cards = '';
        foreach ($metrics as $label => $value) {
            $cards .= '<div class="metric"><span class="label">' . $e($label) . '</span><span class="value">' . $e($value) . '</span></div>';
        }

        $imap = '<ul>';
        foreach ($a['account_status'] ?? [] as $id => $st) {
            $imap .= '<li>' . $e($id) . ': <strong>' . (!empty($st['ok']) ? 'OK' : 'FAIL') . '</strong>'
                . (!empty($st['error']) ? ' — ' . $e($st['error']) : '')
                . ' · candidatos=' . $e($st['candidates'] ?? 0)
                . ' · disney=' . $e($st['disney'] ?? 0) . '</li>';
        }
        $imap .= '</ul>';

        $clusters = '';
        foreach ($a['cluster']['clusters'] ?? [] as $c) {
            $examples = '';
            foreach (array_slice($c['examples'] ?? [], 0, 5) as $ex) {
                $examples .= '<tr>'
                    . '<td>' . $e($ex['account_id'] ?? '') . '</td>'
                    . '<td>' . $e($ex['uid'] ?? '') . '</td>'
                    . '<td>' . $e($ex['date'] ?? '') . '</td>'
                    . '<td>' . $e($ex['subject'] ?? '') . '</td>'
                    . '<td>' . $e($ex['otp_masked'] ?? '') . '</td>'
                    . '<td>' . $e($ex['src_value'] ?? '') . '</td>'
                    . '<td>' . $e($ex['from'] ?? '') . '</td>'
                    . '</tr>';
            }
            $top = '';
            foreach (array_slice($c['top_features'] ?? [], 0, 8) as $tf) {
                $top .= '<li><code>' . $e($tf['field'] ?? '') . '</code> = ' . $e($this->mask($tf['value'] ?? '', $debug))
                    . ' (score ' . $e($tf['score'] ?? '') . ')</li>';
            }
            $clusters .= '<section><h2>Cluster ' . $e($c['id']) . '</h2>'
                . '<p>Cantidad: <strong>' . $e($c['count']) . '</strong> (' . $e($c['percentage']) . '%). '
                . 'Similitud interna: ' . $e($c['internal_similarity']) . '%. '
                . 'Más cercano: ' . $e($c['nearest_cluster'] ?? '—')
                . ' (separación ' . $e($c['separation']) . '%).</p>'
                . '<h3>Top features</h3><ul>' . $top . '</ul>'
                . '<h3>Ejemplos</h3><table><thead><tr><th>Cuenta</th><th>UID</th><th>Fecha</th><th>Asunto</th><th>OTP</th><th>SRC</th><th>From</th></tr></thead><tbody>'
                . $examples . '</tbody></table></section>';
        }

        $pairs = '';
        foreach ($a['discriminative']['pairwise'] ?? [] as $pair) {
            $rows = '';
            foreach (array_slice($pair['rows'] ?? [], 0, 25) as $r) {
                $rows .= '<tr><td><code>' . $e($r['feature']) . '</code></td>'
                    . '<td>' . $e($this->mask($r['cluster_a'] ?? '', $debug)) . '</td>'
                    . '<td>' . $e($this->mask($r['cluster_b'] ?? '', $debug)) . '</td>'
                    . '<td>' . $e($r['coverage'] ?? '') . '</td>'
                    . '<td>' . $e($r['stability'] ?? '') . '</td>'
                    . '<td>' . $e($r['score'] ?? '') . '</td></tr>';
            }
            $pairs .= '<section><h2>' . $e($pair['a']) . ' vs ' . $e($pair['b']) . '</h2>'
                . '<table><thead><tr><th>Feature</th><th>A</th><th>B</th><th>Coverage</th><th>Stability</th><th>Score</th></tr></thead><tbody>'
                . $rows . '</tbody></table></section>';
        }

        $cands = '<ul>';
        foreach ($a['discriminative']['candidates'] ?? [] as $cand) {
            $cands .= '<li><code>' . $e($cand['field']) . '</code> — score ' . $e($cand['discriminative_score'])
                . ' — ' . $e($cand['classification']) . ' — coverage ' . $e($cand['coverage']) . '</li>';
        }
        $cands .= '</ul>';

        $warns = '<ul>';
        foreach (array_merge($a['timeline']['warnings'] ?? [], $a['confounders']['warnings'] ?? []) as $w) {
            $warns .= '<li class="warn">' . $e($w) . '</li>';
        }
        $warns .= '</ul>';

        $timeline = '';
        foreach ($a['timeline']['clusters'] ?? [] as $t) {
            $months = '';
            foreach ($t['by_month'] ?? [] as $m => $c) {
                $months .= '<span class="pill">' . $e($m) . ': ' . $e($c) . '</span> ';
            }
            $timeline .= '<div class="tl"><strong>Cluster ' . $e($t['id']) . '</strong>: '
                . $e($t['first'] ?? '?') . ' → ' . $e($t['last'] ?? '?')
                . '<div>' . $months . '</div></div>';
        }

        $inventoryHtml = '<p>Muestra: ' . $e($a['inventory']['sample_size'] ?? 0)
            . ' · OTP detectado en ' . $e($a['inventory']['with_otp'] ?? 0)
            . ' (' . $e($a['inventory']['otp_rate_pct'] ?? 0) . '%)</p>';
        $inventoryHtml .= '<h3>Candidatos a identificador</h3><ul>';
        foreach ($a['inventory']['candidate_identifiers'] ?? [] as $id) {
            $inventoryHtml .= '<li><code>' . $e($id['field'] ?? '') . '</code> — ' . $e($id['why'] ?? '') . '</li>';
        }
        $inventoryHtml .= '</ul><h3>Asuntos</h3><ul>';
        foreach (array_slice($a['inventory']['subjects'] ?? [], 0, 20, true) as $subj => $cnt) {
            $inventoryHtml .= '<li>' . $e($subj) . ' — ' . $e($cnt) . '</li>';
        }
        $inventoryHtml .= '</ul><h3>SRC</h3><ul>';
        foreach ($a['inventory']['src_values'] ?? [] as $sv => $cnt) {
            $inventoryHtml .= '<li><code>' . $e($sv) . '</code> — ' . $e($cnt) . '</li>';
        }
        $inventoryHtml .= '</ul><h3>Headers X-*</h3><ul>';
        foreach (array_slice($a['inventory']['x_headers'] ?? [], 0, 25) as $xh) {
            $vals = implode(', ', array_map(static fn ($k, $v) => $k . '=' . $v, array_keys($xh['values'] ?? []), $xh['values'] ?? []));
            $inventoryHtml .= '<li><code>' . $e($xh['name'] ?? '') . '</code> unique=' . $e($xh['unique_values'] ?? 0)
                . ' coverage=' . $e($xh['coverage'] ?? 0) . ' · ' . $e($vals) . '</li>';
        }
        $inventoryHtml .= '</ul>';

        $conclusion = nl2br($e($a['simple_conclusion'] ?? ''));

        return <<<HTML
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width, initial-scale=1"/>
<title>Disney Mail Analyzer</title>
<style>
:root{--bg:#0f1c24;--panel:#17303b;--ink:#e8f1f4;--muted:#9db3bc;--accent:#3db8a8;--warn:#e0a45c;--line:#2a4a57}
*{box-sizing:border-box}body{margin:0;font-family:"Iowan Old Style","Palatino Linotype",Palatino,serif;background:radial-gradient(1000px 500px at 0% 0%,#1b3844,transparent),linear-gradient(165deg,#0b151b,#12303a 45%,#0f1c24);color:var(--ink);line-height:1.55}
header,main{max-width:1100px;margin:0 auto;padding:1.5rem}h1{margin:0 0 .3rem;font-size:clamp(1.7rem,3vw,2.5rem)}
.lead{color:var(--muted)}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:.8rem;margin:1rem 0 1.5rem}
.metric{background:var(--panel);border:1px solid var(--line);border-radius:14px;padding:1rem}.metric .label{display:block;color:var(--muted);font-size:.72rem;letter-spacing:.06em;text-transform:uppercase}
.metric .value{font-size:1.55rem;font-weight:700;color:var(--accent);font-family:ui-sans-serif,system-ui,sans-serif}
section{background:rgba(23,48,59,.88);border:1px solid var(--line);border-radius:16px;padding:1.15rem 1.25rem;margin:1rem 0}
table{width:100%;border-collapse:collapse;font-size:.9rem;font-family:ui-sans-serif,system-ui,sans-serif}th,td{border-bottom:1px solid var(--line);padding:.45rem .35rem;text-align:left;vertical-align:top}
code{background:#0c1820;padding:.1rem .35rem;border-radius:6px}.warn{color:var(--warn)}
.pill{display:inline-block;background:#0c1820;border:1px solid var(--line);border-radius:999px;padding:.12rem .55rem;margin:.12rem;font-size:.8rem;font-family:ui-sans-serif,system-ui,sans-serif}
.conclusion{border-color:var(--accent)}
</style>
</head>
<body>
<header>
  <h1>Disney Mail Analyzer</h1>
  <p class="lead">Diagnóstico solo lectura · clustering determinista · sin asumir flujos login/password</p>
  <div class="grid">{$cards}</div>
</header>
<main>
  <section><h2>Estado IMAP</h2>{$imap}</section>
  <section><h2>Inventario de identificadores</h2>{$inventoryHtml}</section>
  <section><h2>Candidatos a clasificación</h2>{$cands}</section>
  <section><h2>Advertencias (timeline / confounders)</h2>{$warns}</section>
  <section><h2>Timeline por cluster</h2>{$timeline}</section>
  {$clusters}
  {$pairs}
  <section class="conclusion"><h2>CONCLUSIÓN SIMPLE</h2><p>{$conclusion}</p></section>
</main>
</body>
</html>
HTML;
    }

    private function mask(?string $v, bool $debug): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        if ($debug) {
            return $v;
        }
        if (str_contains($v, '@')) {
            return PrivacyMasker::maskEmail($v);
        }
        if (preg_match('/^\d{6}$/', $v)) {
            return PrivacyMasker::maskOtp($v);
        }
        if (strlen($v) > 24) {
            return PrivacyMasker::maskToken($v);
        }
        return $v;
    }
}
