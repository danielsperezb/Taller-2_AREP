<?php

declare(strict_types=1);

/**
 * Borrado IMAP controlado (NO es el analizador).
 *
 * Por defecto es DRY-RUN: solo muestra qué borraría.
 * Para ejecutar de verdad hace falta --confirm=DELETE
 *
 * Uso:
 *   php delete.php --account=imap1 --uids=17534,17538
 *   php delete.php --account=imap1 --uids=17534 --confirm=DELETE
 *   php delete.php --account=imap1 --uids=17534 --mode=expunge --confirm=DELETE
 */

require_once __DIR__ . '/bootstrap.php';

use DisneyMailAnalyzer\Config;
use DisneyMailAnalyzer\ImapWriter;
use DisneyMailAnalyzer\Logger;
use DisneyMailAnalyzer\PrivacyMasker;

function disney_delete_parse_cli(array $argv): array
{
    $out = [
        'account' => null,
        'uids' => [],
        'mode' => ImapWriter::MODE_TRASH,
        'confirm' => null,
        'help' => false,
    ];

    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            $out['help'] = true;
        } elseif (str_starts_with($arg, '--account=')) {
            $out['account'] = substr($arg, 10);
        } elseif (str_starts_with($arg, '--uids=')) {
            $raw = substr($arg, 7);
            foreach (preg_split('/[,\s]+/', $raw) ?: [] as $piece) {
                $piece = trim($piece);
                if ($piece === '' || !ctype_digit($piece)) {
                    continue;
                }
                $out['uids'][] = (int) $piece;
            }
        } elseif (str_starts_with($arg, '--uid=')) {
            $piece = substr($arg, 6);
            if (ctype_digit($piece)) {
                $out['uids'][] = (int) $piece;
            }
        } elseif (str_starts_with($arg, '--mode=')) {
            $out['mode'] = strtolower(substr($arg, 7));
        } elseif (str_starts_with($arg, '--confirm=')) {
            $out['confirm'] = substr($arg, 10);
        }
    }

    $out['uids'] = array_values(array_unique(array_map('intval', $out['uids'])));
    return $out;
}

$cli = disney_delete_parse_cli($argv);

if (!empty($cli['help'])) {
    echo "Disney Mail Deleter (IMAP write)\n\n";
    echo "  php delete.php --account=imap1 --uids=123,456\n";
    echo "  php delete.php --account=imap1 --uids=123 --confirm=DELETE\n";
    echo "  php delete.php --account=imap2 --uid=999 --mode=trash --confirm=DELETE\n";
    echo "  php delete.php --account=imap1 --uids=123 --mode=expunge --confirm=DELETE\n\n";
    echo "Sin --confirm=DELETE solo hace dry-run (no borra nada).\n";
    echo "mode=trash (default): mueve a papelera Gmail/Trash.\n";
    echo "mode=expunge: marca \\Deleted y expunge en la carpeta actual.\n";
    exit(0);
}

if ($cli['account'] === null || $cli['account'] === '') {
    fwrite(STDERR, "Error: falta --account=imap1|imap2\n");
    exit(2);
}
if ($cli['uids'] === []) {
    fwrite(STDERR, "Error: falta --uids=... o --uid=...\n");
    exit(2);
}
if (!in_array($cli['mode'], [ImapWriter::MODE_TRASH, ImapWriter::MODE_EXPUNGE], true)) {
    fwrite(STDERR, "Error: --mode debe ser trash o expunge\n");
    exit(2);
}
if (count($cli['uids']) > 100) {
    fwrite(STDERR, "Error: máximo 100 UIDs por ejecución\n");
    exit(2);
}

$dryRun = ($cli['confirm'] !== 'DELETE');
$config = Config::fromEnvironment(__DIR__);
$config->ensureDirectories();
$logger = new Logger($config->logFile, false);

$account = null;
foreach ($config->accounts as $acc) {
    if ($acc['id'] === $cli['account']) {
        $account = $acc;
        break;
    }
}
if ($account === null) {
    fwrite(STDERR, "Error: cuenta '{$cli['account']}' no configurada en .env\n");
    exit(2);
}

$writer = new ImapWriter($logger);
$inbox = $writer->connect($account);
if ($inbox === false) {
    fwrite(STDERR, "Error: no se pudo conectar IMAP WRITE\n");
    exit(1);
}

echo "====================================\n";
echo "DISNEY MAIL DELETER\n";
echo 'Cuenta: ' . $account['id'] . ' (' . PrivacyMasker::maskEmail($account['user']) . ")\n";
echo 'Carpeta: ' . $account['folder'] . "\n";
echo 'Modo: ' . $cli['mode'] . "\n";
echo 'Dry-run: ' . ($dryRun ? 'SÍ (no borra)' : 'NO — BORRADO REAL') . "\n";
echo "====================================\n\n";

$found = [];
$missing = [];
foreach ($cli['uids'] as $uid) {
    $meta = $writer->fetchMetaByUid($inbox, $uid, $account['id'], $account['folder']);
    if ($meta === null) {
        $missing[] = $uid;
        echo "UID {$uid}: NO ENCONTRADO\n\n";
        continue;
    }
    $found[] = $meta;
    echo "UID {$uid}\n";
    echo '  From:    ' . PrivacyMasker::maskSecretsInText($meta['from']) . "\n";
    echo '  To:      ' . PrivacyMasker::maskEmail((string) $meta['to']) . "\n";
    echo '  Subject: ' . PrivacyMasker::maskSecretsInText($meta['subject']) . "\n";
    echo '  Date:    ' . $meta['date'] . "\n";
    echo '  Size:    ' . $meta['size'] . "\n\n";
}

if ($found === []) {
    $writer->close($inbox);
    fwrite(STDERR, "Ningún UID válido para borrar.\n");
    exit(1);
}

$uidsToDelete = array_map(static fn(array $m): int => (int) $m['uid'], $found);
$result = $writer->deleteUids($inbox, $account, $uidsToDelete, $cli['mode'], $dryRun);
$writer->close($inbox);

echo "------------------------------------\n";
if ($dryRun) {
    echo 'DRY-RUN OK: se habrían afectado ' . count($result['ok']) . " correo(s).\n";
    echo "Para borrar de verdad, repetí con --confirm=DELETE\n";
} else {
    echo 'Borrados/movidos OK: ' . count($result['ok']) . ' → ' . implode(',', $result['ok']) . "\n";
    if ($result['failed'] !== []) {
        echo "Fallidos:\n";
        foreach ($result['failed'] as $f) {
            echo "  UID {$f['uid']}: {$f['error']}\n";
        }
    }
}
if ($missing !== []) {
    echo 'UIDs no encontrados: ' . implode(',', $missing) . "\n";
}
echo "====================================\n";

exit($result['failed'] === [] ? 0 : 1);
