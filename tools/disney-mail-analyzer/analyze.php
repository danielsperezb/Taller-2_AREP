<?php

declare(strict_types=1);

/**
 * Disney Mail Analyzer — herramienta de diagnóstico SOLO LECTURA.
 *
 * Uso:
 *   php analyze.php
 *   php analyze.php --full
 *   php analyze.php --labels
 *   php analyze.php --save-raw
 *   php analyze.php --days=365
 *   php analyze.php --max=5000
 */

require_once __DIR__ . '/bootstrap.php';

use DisneyMailAnalyzer\AnalysisPipeline;
use DisneyMailAnalyzer\Config;
use DisneyMailAnalyzer\Logger;
use DisneyMailAnalyzer\ReportGenerator;

function disney_parse_cli(array $argv): array
{
    $out = [];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--full') {
            $out['full'] = true;
        } elseif ($arg === '--from-cache') {
            $out['from-cache'] = true;
        } elseif ($arg === '--labels') {
            $out['labels'] = true;
        } elseif ($arg === '--save-raw') {
            $out['save-raw'] = true;
        } elseif (str_starts_with($arg, '--days=')) {
            $out['days'] = substr($arg, 7);
        } elseif (str_starts_with($arg, '--max=')) {
            $out['max'] = substr($arg, 6);
        } elseif ($arg === '--help' || $arg === '-h') {
            $out['help'] = true;
        }
    }
    return $out;
}

$cli = disney_parse_cli($argv);
if (!empty($cli['help'])) {
    echo "Disney Mail Analyzer (read-only)\n\n";
    echo "  php analyze.php\n";
    echo "  php analyze.php --full\n";
    echo "  php analyze.php --labels\n";
    echo "  php analyze.php --save-raw\n";
    echo "  php analyze.php --days=365\n";
    echo "  php analyze.php --max=5000\n";
    exit(0);
}

$config = Config::fromEnvironment(__DIR__, $cli);
$config->ensureDirectories();
$logger = new Logger($config->logFile, false);

try {
    $pipeline = new AnalysisPipeline($config, $logger);
    $analysis = $pipeline->run();
    (new ReportGenerator($config))->generate($analysis);

    $status = $analysis['account_status'] ?? [];
    echo "====================================\n";
    echo "DISNEY MAIL ANALYZER\n\n";
    echo 'IMAP 1: ' . (!empty($status['imap1']['ok']) ? 'OK' : 'FAIL') . "\n";
    echo 'IMAP 2: ' . (!empty($status['imap2']['ok']) ? 'OK' : 'FAIL') . "\n\n";
    echo 'Disney emails found: ' . ($analysis['totals']['disney'] ?? 0) . "\n\n";
    echo "Main clusters:\n";
    foreach ($analysis['cluster']['clusters'] ?? [] as $c) {
        echo "{$c['id']}: {$c['count']}\n";
    }
    echo "\nOutliers: " . count($analysis['cluster']['outliers'] ?? []) . "\n\n";
    $cands = $analysis['discriminative']['candidates'] ?? [];
    echo 'Strong classifier candidates: ' . count($cands) . "\n";
    foreach (array_slice($cands, 0, 5) as $i => $cand) {
        echo ($i + 1) . '. ' . $cand['field'] . ' — Score ' . $cand['discriminative_score'] . "\n";
    }
    echo "\nReport:\noutput/disney-analysis.html\n";
    echo "====================================\n";
    exit(0);
} catch (Throwable $e) {
    $logger->error('FATAL: ' . $e->getMessage());
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
