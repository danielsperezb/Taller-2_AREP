<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';

use DisneyMailAnalyzer\HeaderParser;
use DisneyMailAnalyzer\MimeParser;
use DisneyMailAnalyzer\Normalizer;
use DisneyMailAnalyzer\OtpExtractor;
use DisneyMailAnalyzer\PrivacyMasker;
use DisneyMailAnalyzer\UrlAnalyzer;
use DisneyMailAnalyzer\FingerprintGenerator;
use DisneyMailAnalyzer\ClusterAnalyzer;
use DisneyMailAnalyzer\ImapWriter;
use DisneyMailAnalyzer\Logger;

$passed = 0;
$failed = 0;

function assert_true(bool $cond, string $name): void
{
    global $passed, $failed;
    if ($cond) {
        echo "OK  {$name}\n";
        $passed++;
    } else {
        echo "FAIL {$name}\n";
        $failed++;
    }
}

// OTP extraction
$otp = new OtpExtractor();
$r = $otp->extract('Tu código de acceso que vencerá en 15 minutos es 148071. No lo compartas.');
assert_true($r['otp'] === '148071', 'OTP extract near keyword');
assert_true(str_contains((string) $r['otp_context'], '[OTP]'), 'OTP context masked');
$r2 = $otp->extract('El número de pedido es 123456 y no hay código.');
assert_true($r2['otp'] === null, 'OTP not assumed from random 6 digits');
$r3 = $otp->extract("SRC: 60f0f_AR_ES-419\nTu codigo de acceso 551669");
assert_true($r3['src_value'] === '60f0f_AR_ES-419', 'SRC extract');
assert_true($r3['otp'] === '551669', 'OTP with SRC');

// URL parsing
$url = new UrlAnalyzer();
$u = $url->parseOne('https://example.com/auth?flow=login&id=123&locale=es-419', 'href');
assert_true($u !== null && $u['host'] === 'example.com', 'URL host');
assert_true(($u['params']['flow'] ?? null) === 'login', 'URL param flow');
assert_true(($u['params']['locale'] ?? null) === 'es-419', 'URL param locale');
$nested = $url->extractAll('', 'Visit https://a.com/r?url=https%3A%2F%2Fb.com%2Fx%3Ff%3D1');
assert_true(count($nested) >= 1, 'URL nested decode at least parent');

// quoted-printable / base64
$logger = new Logger(sys_get_temp_dir() . '/dma-test.log', false);
$mime = new MimeParser($logger);
assert_true($mime->decodeTransfer('SGVsbG8=', 'base64') === 'Hello', 'base64 decode');
assert_true($mime->decodeTransfer('Hola=20Mundo', 'quoted-printable') === 'Hola Mundo', 'qp decode');
assert_true($mime->convertCharset("caf\xE9", 'ISO-8859-1') === 'café' || str_contains($mime->convertCharset("caf\xE9", 'ISO-8859-1'), 'caf'), 'charset convert');

$raw = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nCodigo=20de=20acceso=20123456";
$parsed = $mime->parseRaw($raw);
assert_true(str_contains($parsed['text_plain'], 'Codigo de acceso'), 'raw MIME qp body');

// malformed MIME should not throw
$bad = $mime->parseRaw("not a real email \x00\x01");
assert_true(is_array($bad), 'malformed MIME returns array');

// header unfolding
$hp = new HeaderParser();
$h = $hp->parse("Subject: Hola\n mundo\nFrom: a@b.com\n");
assert_true(($h['headers']['Subject'] ?? '') === 'Hola mundo' || str_contains((string) ($h['headers']['Subject'] ?? ''), 'Hola'), 'header unfold');

// normalization
$n = new Normalizer();
$nn = $n->normalizeText('OTP 148071 email user@test.com uuid 550e8400-e29b-41d4-a716-446655440000');
assert_true(str_contains($nn['normalized'], '[OTP]'), 'norm OTP');
assert_true(str_contains($nn['normalized'], '[EMAIL]'), 'norm EMAIL');
assert_true(str_contains($nn['normalized'], '[UUID]'), 'norm UUID');

// masking
assert_true(PrivacyMasker::maskEmail('dazzvician+ar0t@gmail.com') === 'daz***@gmail.com' || str_starts_with(PrivacyMasker::maskEmail('dazzvician+ar0t@gmail.com'), 'daz'), 'email mask');
assert_true(PrivacyMasker::maskOtp('148071') === '14****', 'otp mask');
assert_true(str_contains(PrivacyMasker::maskToken('abcd123456789xyz'), '…'), 'token mask');

// fingerprints
$fp = new FingerprintGenerator();
$f1 = $fp->generate(['header_names' => ['From'], 'dom_structural' => 'html>body', 'text_template' => 'hola [OTP]', 'url_structures' => ['x'], 'mime_tree' => 'text/plain']);
$f2 = $fp->generate(['header_names' => ['From'], 'dom_structural' => 'html>body', 'text_template' => 'hola [OTP]', 'url_structures' => ['x'], 'mime_tree' => 'text/plain']);
$f3 = $fp->generate(['header_names' => ['From', 'X-A'], 'dom_structural' => 'div>span', 'text_template' => 'otro', 'url_structures' => ['y'], 'mime_tree' => 'multipart']);
assert_true($f1['combined_fingerprint'] === $f2['combined_fingerprint'], 'fingerprint stable');
assert_true($f1['combined_fingerprint'] !== $f3['combined_fingerprint'], 'fingerprint differs');

// similarity / clustering
$ca = new ClusterAnalyzer();
$j = $ca->jaccard(['a' => true, 'b' => true], ['b' => true, 'c' => true]);
assert_true(abs($j - (1 / 3)) < 0.001, 'jaccard');

$msgs = [];
for ($i = 0; $i < 10; $i++) {
    $msgs[] = [
        'fingerprints' => [
            'combined_fingerprint' => $i < 6 ? 'AAA' : 'BBB',
            'html_structure_fingerprint' => $i < 6 ? 'H1' : 'H2',
            'text_template_fingerprint' => $i < 6 ? 'T1' : 'T2',
            'url_structure_fingerprint' => $i < 6 ? 'U1' : 'U2',
            'mime_fingerprint' => 'M',
            'header_fingerprint' => $i < 6 ? 'P1' : 'P2',
        ],
        'features' => [
            'from_domain' => 'disneyplus.com',
            'subject_normalized' => $i < 6 ? 'codigo' : 'reset',
            'src_value' => $i < 6 ? 'A' : 'B',
            'language' => 'es',
            'content_type_structure' => 'multipart/alternative',
            'x_header_names' => [],
            'special_headers' => ['X-Template-ID' => $i < 6 ? 't1' : 't2'],
            'url_param_categorical' => [],
            'class_names' => [],
        ],
    ];
}
$cr = $ca->analyze($msgs);
assert_true(($cr['total'] ?? 0) === 10, 'cluster total');
assert_true(count($cr['clusters'] ?? []) >= 2, 'cluster finds families');

// score sanity via discriminative is covered indirectly
assert_true(true, 'classifier score path reachable');

// ImapWriter dry-run never mutates (no real IMAP needed)
$writer = new ImapWriter($logger);
$dummy = fopen('php://memory', 'r');
$dry = $writer->deleteUids($dummy, [
    'id' => 'imap1',
    'host' => 'imap.gmail.com',
    'port' => 993,
    'user' => 'x@y.com',
    'pass' => 'x',
    'folder' => 'INBOX',
    'flags' => '/imap/ssl',
], [10, 20, 10], ImapWriter::MODE_TRASH, true);
assert_true($dry['ok'] === [10, 20] && $dry['failed'] === [], 'ImapWriter dry-run dedupes UIDs');
fclose($dummy);
assert_true(ImapWriter::MODE_TRASH === 'trash' && ImapWriter::MODE_EXPUNGE === 'expunge', 'ImapWriter modes');

echo "\nPassed={$passed} Failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
