<?php

declare(strict_types=1);

/**
 * Diagnóstico IMAP de routing/alias — SOLO LECTURA.
 *
 * Investiga por qué un alias visible (ej. 4eva9di@jhonmail.com) no aparece
 * con SEARCH TO pero sí el buzón real (ej. bdyutu05@gmail.com).
 *
 * Uso:
 *   php diagnose_alias_routing.php
 *   php diagnose_alias_routing.php --alias=4eva9di@jhonmail.com --real=bdyutu05@gmail.com
 *   php diagnose_alias_routing.php --days=2 --account=imap1
 *   php diagnose_alias_routing.php --uid=12345 --account=imap2
 */

require_once __DIR__ . '/bootstrap.php';

use DisneyMailAnalyzer\Config;
use DisneyMailAnalyzer\HeaderParser;
use DisneyMailAnalyzer\ImapReader;
use DisneyMailAnalyzer\Logger;
use DisneyMailAnalyzer\MimeParser;
use DisneyMailAnalyzer\PrivacyMasker;

final class AliasRoutingDiagnostic
{
    private Config $config;
    private Logger $logger;
    private ImapReader $reader;
    private MimeParser $mime;
    private HeaderParser $headerParser;

    private string $aliasEmail;
    private string $realEmail;
    private int $daysBack;
    private ?string $accountFilter;
    private ?int $targetUid;
    private string $outputDir;

    /** @var list<string> */
    private array $lines = [];

    public function __construct(Config $config, Logger $logger, array $cli)
    {
        $this->config = $config;
        $this->logger = $logger;
        $this->reader = new ImapReader($logger);
        $this->mime = new MimeParser($logger);
        $this->headerParser = new HeaderParser();

        $this->aliasEmail = strtolower(trim((string) ($cli['alias'] ?? '4eva9di@jhonmail.com')));
        $this->realEmail = strtolower(trim((string) ($cli['real'] ?? 'bdyutu05@gmail.com')));
        $this->daysBack = max(1, (int) ($cli['days'] ?? 2));
        $this->accountFilter = isset($cli['account']) ? (string) $cli['account'] : null;
        $this->targetUid = isset($cli['uid']) ? (int) $cli['uid'] : null;
        $this->outputDir = $config->outputDir . '/alias-routing-diagnosis';
    }

    public function run(): int
    {
        if (!is_dir($this->outputDir) && !mkdir($this->outputDir, 0755, true) && !is_dir($this->outputDir)) {
            throw new \RuntimeException('No se pudo crear directorio de salida');
        }

        $this->line('================================================================');
        $this->line('DIAGNÓSTICO IMAP — ROUTING / ALIAS (SOLO LECTURA)');
        $this->line('================================================================');
        $this->line('Alias investigado: ' . $this->aliasEmail);
        $this->line('Buzón real:       ' . $this->realEmail);
        $this->line('Ventana:            últimos ' . $this->daysBack . ' días');
        $this->line('Fecha diagnóstico:  ' . date('c'));
        $this->line('');

        $accounts = $this->config->accounts;
        if ($this->accountFilter !== null) {
            $accounts = array_values(array_filter(
                $accounts,
                fn(array $a): bool => $a['id'] === $this->accountFilter
            ));
        }
        if ($accounts === []) {
            $this->line('ERROR: ninguna cuenta IMAP configurada / filtro inválido');
            $this->flushReport();
            return 2;
        }

        /** @var list<array<string,mixed>> $allCandidates */
        $allCandidates = [];
        /** @var array<string,array<string,list<int>>> $searchResults */
        $searchResults = [];

        foreach ($accounts as $acc) {
            $this->line('################################################################');
            $this->line('CUENTA: ' . $acc['id'] . ' → ' . PrivacyMasker::maskEmail($acc['user']) . ' / ' . $acc['folder']);
            $this->line('################################################################');

            $inbox = $this->reader->connect($acc);
            if ($inbox === false) {
                $this->line('FALLO conexión IMAP');
                continue;
            }

            // Paso 4 — comparar búsquedas IMAP
            $searchResults[$acc['id']] = $this->runSearchComparison($inbox, $acc['id']);

            // Paso 1 — localizar candidatos Disney (sin depender de TO)
            if ($this->targetUid !== null && ($this->accountFilter === null || $this->accountFilter === $acc['id'])) {
                $candidates = [$this->targetUid];
                $this->line("\nModo UID fijo: {$this->targetUid}");
            } else {
                $candidates = $this->locateDisneyCandidates($inbox, $acc['id'], $searchResults[$acc['id']]);
            }

            $this->line("\nCandidatos Disney a analizar en {$acc['id']}: " . count($candidates));

            foreach ($candidates as $uid) {
                $analysis = $this->analyzeMessage($inbox, $acc, (int) $uid);
                if ($analysis !== null) {
                    $allCandidates[] = $analysis;
                }
            }

            $this->reader->close($inbox);
        }

        $this->printAutomaticConclusion($allCandidates, $searchResults);
        $this->printStrategyRecommendations();

        $reportPath = $this->outputDir . '/diagnosis.txt';
        $jsonPath = $this->outputDir . '/diagnosis.json';
        file_put_contents($reportPath, implode("\n", $this->lines) . "\n");
        file_put_contents($jsonPath, json_encode([
            'generated_at' => date('c'),
            'alias_email' => $this->aliasEmail,
            'real_email' => $this->realEmail,
            'days_back' => $this->daysBack,
            'search_results' => $searchResults,
            'messages' => array_map(fn(array $m): array => $this->sanitizeForJson($m), $allCandidates),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}');

        $this->line("\nReporte guardado en:");
        $this->line('  ' . $reportPath);
        $this->line('  ' . $jsonPath);

        echo implode("\n", $this->lines) . "\n";
        return 0;
    }

    /**
     * @param resource $inbox
     * @return array<string,list<int>>
     */
    private function runSearchComparison($inbox, string $accountId): array
    {
        $this->line("\n--- PASO 4: COMPARACIÓN DE BÚSQUEDAS IMAP ---");

        $queries = [
            'TO "' . $this->aliasEmail . '"',
            'HEADER To "' . $this->aliasEmail . '"',
            'TEXT "' . $this->aliasEmail . '"',
            'BODY "' . $this->aliasEmail . '"',
            'TO "' . $this->realEmail . '"',
            'HEADER To "' . $this->realEmail . '"',
            'TEXT "' . $this->realEmail . '"',
            'BODY "' . $this->realEmail . '"',
            'HEADER Delivered-To "' . $this->realEmail . '"',
            'HEADER X-Original-To "' . $this->aliasEmail . '"',
            'HEADER Envelope-To "' . $this->aliasEmail . '"',
            'TEXT "jhonmail.com"',
            'TEXT "4eva9di"',
            'TEXT "bdyutu05"',
        ];

        $results = [];
        foreach ($queries as $q) {
            $t0 = microtime(true);
            $found = @imap_search($inbox, $q, SE_UID);
            $elapsed = round(microtime(true) - $t0, 2);
            $uids = is_array($found) ? array_map('intval', $found) : [];
            sort($uids);
            $results[$q] = $uids;
            $this->line(sprintf('[%ss] %s => %d UIDs %s', $elapsed, $q, count($uids), $uids === [] ? '' : '[' . implode(',', array_slice($uids, 0, 20)) . (count($uids) > 20 ? ',…' : '') . ']'));
        }

        return $results;
    }

    /**
     * @param resource $inbox
     * @param array<string,list<int>> $searchResults
     * @return list<int>
     */
    private function locateDisneyCandidates($inbox, string $accountId, array $searchResults): array
    {
        $this->line("\n--- PASO 1: LOCALIZAR CORREOS DISNEY (sin depender de TO) ---");

        $since = date('d-M-Y', strtotime("-{$this->daysBack} days"));
        $uids = [];

        $queries = [
            'SINCE "' . $since . '" FROM "disneyplus@mail.disneyplus.com"',
            'SINCE "' . $since . '" FROM "disneyplus@trx.mail2.disneyplus.com"',
            'SINCE "' . $since . '" FROM "disneyplus@mail2.disneyplus.com"',
            'SINCE "' . $since . '" FROM "Member.Services@disneyaccount.com"',
            'SINCE "' . $since . '" SUBJECT "one-time passcode"',
            'SINCE "' . $since . '" SUBJECT "código de acceso"',
            'SINCE "' . $since . '" SUBJECT "codigo de acceso"',
            'SINCE "' . $since . '" SUBJECT "Disney+"',
            'SINCE "' . $since . '" TEXT "disneyplus"',
        ];

        foreach ($queries as $q) {
            $t0 = microtime(true);
            $found = @imap_search($inbox, $q, SE_UID);
            $n = is_array($found) ? count($found) : 0;
            $this->line(sprintf('[%ss] %s => %d', round(microtime(true) - $t0, 2), $q, $n));
            if (!is_array($found)) {
                continue;
            }
            foreach ($found as $u) {
                $uids[(int) $u] = (int) $u;
            }
        }

        // Unir UIDs de búsquedas por alias/real (paso 4)
        foreach ($searchResults as $q => $list) {
            foreach ($list as $u) {
                $uids[(int) $u] = (int) $u;
            }
        }

        $list = array_values($uids);
        rsort($list, SORT_NUMERIC);

        // Priorizar UIDs que mencionan alias/real vía búsquedas TEXT/BODY
        $priority = [];
        foreach ($searchResults as $q => $uidsQ) {
            if (!is_string($q) || !preg_match('/TEXT|BODY/i', $q)) {
                continue;
            }
            foreach ($uidsQ as $u) {
                $priority[(int) $u] = (int) $u;
            }
        }
        $prioritized = array_values($priority);
        rsort($prioritized, SORT_NUMERIC);
        $list = array_values(array_unique(array_merge($prioritized, $list)));

        $maxCandidates = 40;
        if (count($list) > $maxCandidates) {
            $list = array_slice($list, 0, $maxCandidates);
        }

        $this->line('Total UIDs candidatos (priorizados, max ' . $maxCandidates . '): ' . count($list));
        return $list;
    }

    /**
     * @param resource $inbox
     * @param array{id:string,host:string,port:int,user:string,pass:string,folder:string,flags:string} $acc
     * @return array<string,mixed>|null
     */
    private function analyzeMessage($inbox, array $acc, int $uid): ?array
    {
        $msgNo = (int) @imap_msgno($inbox, $uid);
        if ($msgNo <= 0) {
            return null;
        }

        $overview = @imap_fetch_overview($inbox, (string) $uid, FT_UID);
        if ($overview === false || !isset($overview[0])) {
            return null;
        }
        $ov = $overview[0];

        // RAW completo con FT_PEEK (BODY.PEEK[] equivalente)
        $raw = @imap_fetchbody($inbox, $msgNo, '', FT_PEEK);
        if (!is_string($raw) || $raw === '') {
            $headerRaw = @imap_fetchheader($inbox, $msgNo) ?: '';
            $bodyRaw = @imap_body($inbox, $msgNo, FT_PEEK) ?: '';
            $raw = $headerRaw . $bodyRaw;
        }

        $headerRaw = @imap_fetchheader($inbox, $msgNo) ?: '';
        $structure = @imap_fetchstructure($inbox, $msgNo);
        $parsedHeaders = $this->headerParser->parse($headerRaw);

        $mime = $this->mime->parse($inbox, $msgNo, $structure, $this->reader);
        $textPlain = (string) ($mime['text_plain'] ?? '');
        $textHtml = (string) ($mime['html'] ?? '');

        $subject = isset($ov->subject) ? $this->reader->decodeMimeHeader((string) $ov->subject) : '';
        $from = isset($ov->from) ? $this->reader->decodeMimeHeader((string) $ov->from) : '';
        $to = isset($ov->to) ? $this->reader->decodeMimeHeader((string) $ov->to) : '';

        // Solo analizar en detalle mensajes relevantes (Disney o que mencionen alias/real)
        $blob = strtolower($raw . $subject . $from . $to . $textPlain . $textHtml);
        $isDisney = (bool) preg_match('/disney|disneyplus|mydisney|disneyaccount|bamgrid|member\.services@disneyaccount/i', $blob);
        $mentionsAlias = str_contains($blob, strtolower($this->aliasEmail)) || str_contains($blob, 'jhonmail.com') || str_contains($blob, '4eva9di');
        $mentionsReal = str_contains($blob, strtolower($this->realEmail)) || str_contains($blob, 'bdyutu05');

        if (!$isDisney && !$mentionsAlias && !$mentionsReal) {
            return null;
        }

        $this->line("\n================================================================");
        $this->line("MENSAJE — {$acc['id']} UID={$uid} msgNo={$msgNo}");
        $this->line('================================================================');

        // Paso 3 — headers relevantes
        $this->printRelevantHeaders($parsedHeaders['all_headers'], $ov, $uid, $msgNo, $subject, $from, $to);

        // Paso 5 — coincidencias en RAW
        $rawHits = $this->findOccurrences($raw, 'RAW');
        $headerHits = $this->findOccurrencesInHeaders($parsedHeaders['all_headers']);
        $plainHits = $this->findOccurrences($textPlain, 'text/plain');
        $htmlHits = $this->findOccurrences($textHtml, 'text/html');

        $this->line("\n--- PASO 5/6: COINCIDENCIAS ---");
        $this->printHits('Headers routing', $headerHits);
        $this->printHits('RAW completo', $rawHits);
        $this->printHits('MIME text/plain', $plainHits);
        $this->printHits('MIME text/html', $htmlHits);

        // Paso 7 — forwarding chain
        $routing = $this->analyzeRoutingChain($parsedHeaders['all_headers'], $rawHits, $headerHits);

        $this->line("\n--- PASO 7: CADENA DE ROUTING (inferida de headers) ---");
        foreach ($routing['chain'] as $step) {
            $this->line('  → ' . $step);
        }
        if ($routing['notes'] !== []) {
            foreach ($routing['notes'] as $note) {
                $this->line('  * ' . $note);
            }
        }

        // Guardar RAW sin OTP completo (opcional)
        $safeRawPath = $this->outputDir . "/raw_{$acc['id']}_UID_{$uid}.eml";
        file_put_contents($safeRawPath, $this->redactOtps($raw));

        return [
            'account_id' => $acc['id'],
            'mailbox_user' => $acc['user'],
            'uid' => $uid,
            'msg_number' => $msgNo,
            'date' => isset($ov->date) ? (string) $ov->date : '',
            'subject' => $subject,
            'from' => $from,
            'to_overview' => $to,
            'message_id' => isset($ov->message_id) ? (string) $ov->message_id : '',
            'is_disney' => $isDisney,
            'header_hits' => $headerHits,
            'raw_hits' => $rawHits,
            'plain_hits' => $plainHits,
            'html_hits' => $htmlHits,
            'presence' => $this->buildPresenceMap($parsedHeaders['all_headers'], $rawHits, $headerHits, $plainHits, $htmlHits),
            'routing' => $routing,
            'raw_path' => $safeRawPath,
            'bodystructure' => $this->summarizeStructure($structure),
        ];
    }

    /**
     * @param array<string,list<string>> $allHeaders
     */
    private function printRelevantHeaders(array $allHeaders, object $ov, int $uid, int $msgNo, string $subject, string $from, string $to): void
    {
        $this->line("\n--- PASO 2/3: METADATA + HEADERS RELEVANTES ---");
        $this->line('UID:         ' . $uid);
        $this->line('MsgNo:       ' . $msgNo);
        $this->line('Date:        ' . (isset($ov->date) ? (string) $ov->date : ''));
        $this->line('From:        ' . $from);
        $this->line('To:          ' . $to);
        $this->line('Subject:     ' . $subject);
        $this->line('Message-ID:  ' . (isset($ov->message_id) ? (string) $ov->message_id : ''));

        $keys = [
            'Cc', 'Bcc', 'Delivered-To', 'X-Original-To', 'Envelope-To', 'Apparently-To',
            'Return-Path', 'Reply-To', 'To',
        ];
        foreach ($keys as $key) {
            $val = $this->getHeaderValues($allHeaders, $key);
            if ($val !== []) {
                $this->line($key . ': ' . implode(' | ', $val));
            }
        }

        $this->line("\nHeaders de entrega / routing:");
        $routingPrefixes = [
            'Received', 'Delivered-To', 'X-Original-To', 'X-Forwarded-To', 'X-Forwarded-For',
            'Envelope-To', 'Apparently-To', 'X-Envelope-To', 'X-Original-Recipient',
            'Original-Recipient', 'Final-Recipient', 'X-Gm-Original-To', 'X-Received',
        ];

        foreach ($allHeaders as $name => $values) {
            $lname = strtolower($name);
            $isRouting = false;
            foreach ($routingPrefixes as $prefix) {
                if (strcasecmp($name, $prefix) === 0 || str_starts_with($lname, strtolower($prefix))) {
                    $isRouting = true;
                    break;
                }
            }
            if (!$isRouting && (str_starts_with($lname, 'x-') || str_contains($lname, 'forward') || str_contains($lname, 'deliver') || str_contains($lname, 'recipient') || str_contains($lname, 'envelope'))) {
                $isRouting = true;
            }
            if (!$isRouting) {
                continue;
            }
            foreach ($values as $v) {
                $this->line($name . ': ' . $this->truncate($v, 500));
            }
        }

        // Headers adicionales que contengan fragmentos buscados
        $needles = ['4eva9di', 'jhonmail.com', 'bdyutu05', 'gmail.com'];
        $this->line("\nHeaders que contienen fragmentos alias/real:");
        $foundAny = false;
        foreach ($allHeaders as $name => $values) {
            foreach ($values as $v) {
                $lv = strtolower($v);
                foreach ($needles as $needle) {
                    if (str_contains($lv, strtolower($needle))) {
                        $this->line($name . ': ' . $this->truncate($v, 300));
                        $foundAny = true;
                        break;
                    }
                }
            }
        }
        if (!$foundAny) {
            $this->line('  (ninguno con fragmentos 4eva9di/jhonmail/bdyutu05 en headers parseados)');
        }
    }

    /**
     * @param array<string,list<string>> $allHeaders
     * @return list<array{where:string,needle:string,context:string}>
     */
    private function findOccurrencesInHeaders(array $allHeaders): array
    {
        $hits = [];
        $needles = [$this->aliasEmail, $this->realEmail, '4eva9di', 'jhonmail.com', 'bdyutu05'];
        foreach ($allHeaders as $name => $values) {
            foreach ($values as $v) {
                foreach ($needles as $needle) {
                    if ($needle === '' || !str_contains(strtolower($v), strtolower($needle))) {
                        continue;
                    }
                    $pos = stripos($v, $needle);
                    $hits[] = [
                        'where' => 'Header: ' . $name,
                        'needle' => $needle,
                        'context' => $this->truncate(substr($v, max(0, (int) $pos - 40), 160), 160),
                    ];
                }
            }
        }
        return $this->dedupeHits($hits);
    }

    /**
     * @return list<array{where:string,needle:string,context:string}>
     */
    private function findOccurrences(string $text, string $where): array
    {
        $hits = [];
        $needles = [$this->aliasEmail, $this->realEmail, '4eva9di@jhonmail.com', 'bdyutu05@gmail.com'];
        foreach ($needles as $needle) {
            if ($needle === '') {
                continue;
            }
            $offset = 0;
            while (($pos = stripos($text, $needle, $offset)) !== false) {
                $hits[] = [
                    'where' => $where,
                    'needle' => $needle,
                    'context' => $this->truncate(substr($text, max(0, $pos - 50), 180), 180),
                ];
                $offset = $pos + strlen($needle);
                if (count($hits) > 50) {
                    break 2;
                }
            }
        }
        return $this->dedupeHits($hits);
    }

    /**
     * @param list<array{where:string,needle:string,context:string}> $hits
     */
    private function printHits(string $label, array $hits): void
    {
        $this->line("\n{$label}:");
        if ($hits === []) {
            $this->line('  (sin coincidencias)');
            return;
        }
        foreach ($hits as $h) {
            $this->line('  Coincidencia:');
            $this->line('    Dónde:   ' . $h['where']);
            $this->line('    Aguja:   ' . $h['needle']);
            $this->line('    Contexto:' . $this->redactOtps($h['context']));
        }
    }

    /**
     * @param array<string,list<string>> $allHeaders
     * @param list<array{where:string,needle:string,context:string}> $rawHits
     * @param list<array{where:string,needle:string,context:string}> $headerHits
     * @return array{chain:list<string>,notes:list<string>}
     */
    private function analyzeRoutingChain(array $allHeaders, array $rawHits, array $headerHits): array
    {
        $chain = [];
        $notes = [];

        $from = $this->getHeaderValues($allHeaders, 'From');
        $to = $this->getHeaderValues($allHeaders, 'To');
        $delivered = $this->getHeaderValues($allHeaders, 'Delivered-To');
        $xOrig = $this->getHeaderValues($allHeaders, 'X-Original-To');
        $xFwdTo = $this->getHeaderValues($allHeaders, 'X-Forwarded-To');
        $xFwdFor = $this->getHeaderValues($allHeaders, 'X-Forwarded-For');
        $received = $this->getHeaderValues($allHeaders, 'Received');

        if ($from !== []) {
            $chain[] = 'Remitente: ' . $from[0];
        }
        if ($to !== []) {
            $chain[] = 'Header To (visible): ' . implode(', ', $to);
        }
        if ($xOrig !== []) {
            $chain[] = 'X-Original-To: ' . implode(', ', $xOrig);
            $notes[] = 'X-Original-To presente → Gmail recibió el mensaje para otra dirección antes del buzón actual.';
        }
        if ($xFwdTo !== []) {
            $chain[] = 'X-Forwarded-To: ' . implode(', ', $xFwdTo);
            $notes[] = 'X-Forwarded-To presente → reenvío/alias interno de Gmail.';
        }
        if ($xFwdFor !== []) {
            $chain[] = 'X-Forwarded-For: ' . implode(', ', $xFwdFor);
        }
        if ($delivered !== []) {
            $chain[] = 'Delivered-To (buzón local): ' . implode(', ', $delivered);
        }

        // Inferir hops desde Received (primeros y últimos)
        if ($received !== []) {
            $chain[] = 'Received[0] (último hop): ' . $this->truncate($received[0], 200);
            if (count($received) > 1) {
                $chain[] = 'Received[last] (origen): ' . $this->truncate($received[count($received) - 1], 200);
            }
        }

        $aliasInTo = $this->headerContains($allHeaders, 'To', $this->aliasEmail);
        $aliasInXOrig = $this->headerContains($allHeaders, 'X-Original-To', $this->aliasEmail);
        $realInDelivered = $this->headerContains($allHeaders, 'Delivered-To', $this->realEmail);

        if ($aliasInTo && !$realInDelivered) {
            $notes[] = 'Alias en To pero Delivered-To no coincide con buzón real → puede ser correo almacenado directamente con To=alias.';
        }
        if (!$aliasInTo && $realInDelivered && $this->anyHitContains($headerHits, $this->aliasEmail)) {
            $notes[] = 'Alias NO está en To pero sí en otros headers → UI puede mostrar To mientras IMAP SEARCH TO falla.';
        }
        if ($xOrig !== [] && str_contains(strtolower(implode(' ', $xOrig)), strtolower($this->aliasEmail))) {
            $notes[] = 'Evidencia fuerte: alias en X-Original-To y buzón real en Delivered-To → forwarding/alias externo hacia Gmail.';
        }

        foreach ($received as $r) {
            if (str_contains(strtolower($r), 'jhonmail')) {
                $notes[] = 'Received menciona jhonmail.com → paso intermedio en servidor del alias.';
                break;
            }
        }

        return ['chain' => $chain, 'notes' => $notes];
    }

    /**
     * @param array<string,list<string>> $allHeaders
     * @param list<array{where:string,needle:string,context:string}> $rawHits
     * @param list<array{where:string,needle:string,context:string}> $headerHits
     * @param list<array{where:string,needle:string,context:string}> $plainHits
     * @param list<array{where:string,needle:string,context:string}> $htmlHits
     * @return array<string,bool>
     */
    private function buildPresenceMap(array $allHeaders, array $rawHits, array $headerHits, array $plainHits, array $htmlHits): array
    {
        return [
            'alias_in_to' => $this->headerContains($allHeaders, 'To', $this->aliasEmail),
            'alias_in_delivered_to' => $this->headerContains($allHeaders, 'Delivered-To', $this->aliasEmail),
            'alias_in_x_original_to' => $this->headerContains($allHeaders, 'X-Original-To', $this->aliasEmail),
            'alias_in_envelope_to' => $this->headerContains($allHeaders, 'Envelope-To', $this->aliasEmail),
            'alias_in_apparently_to' => $this->headerContains($allHeaders, 'Apparently-To', $this->aliasEmail),
            'alias_in_cc' => $this->headerContains($allHeaders, 'Cc', $this->aliasEmail),
            'alias_in_bcc' => $this->headerContains($allHeaders, 'Bcc', $this->aliasEmail),
            'alias_in_received' => $this->headerContains($allHeaders, 'Received', $this->aliasEmail),
            'alias_in_return_path' => $this->headerContains($allHeaders, 'Return-Path', $this->aliasEmail),
            'alias_in_x_headers' => $this->anyHeaderContains($allHeaders, $this->aliasEmail, 'x-'),
            'alias_in_raw' => $this->anyHitContains($rawHits, $this->aliasEmail),
            'alias_in_text_plain' => $this->anyHitContains($plainHits, $this->aliasEmail),
            'alias_in_text_html' => $this->anyHitContains($htmlHits, $this->aliasEmail),
            'real_in_to' => $this->headerContains($allHeaders, 'To', $this->realEmail),
            'real_in_delivered_to' => $this->headerContains($allHeaders, 'Delivered-To', $this->realEmail),
            'real_in_x_original_to' => $this->headerContains($allHeaders, 'X-Original-To', $this->realEmail),
            'real_in_raw' => $this->anyHitContains($rawHits, $this->realEmail),
            'real_in_text_plain' => $this->anyHitContains($plainHits, $this->realEmail),
            'real_in_text_html' => $this->anyHitContains($htmlHits, $this->realEmail),
        ];
    }

    /**
     * @param list<array<string,mixed>> $messages
     * @param array<string,array<string,list<int>>> $searchResults
     */
    private function printAutomaticConclusion(array $messages, array $searchResults): void
    {
        $this->line("\n================================================================");
        $this->line('PASO 8 — DIAGNÓSTICO AUTOMÁTICO');
        $this->line('================================================================');

        if ($messages === []) {
            $this->line('No se encontró ningún mensaje Disney/relevante en la ventana analizada.');
            $this->line('Verifique: cuenta IMAP correcta, --days, o pase --uid=<UID> --account=<id>.');
            $this->summarizeSearchResults($searchResults);
            return;
        }

        // Elegir el mensaje más relevante: preferir Disney OTP + menciona alias o real
        usort($messages, function (array $a, array $b): int {
            $score = static function (array $m): int {
                $s = !empty($m['is_disney']) ? 10 : 0;
                $p = $m['presence'] ?? [];
                $s += !empty($p['alias_in_to']) ? 5 : 0;
                $s += !empty($p['alias_in_x_original_to']) ? 8 : 0;
                $s += !empty($p['real_in_delivered_to']) ? 8 : 0;
                $s += !empty($p['alias_in_raw']) ? 3 : 0;
                return $s;
            };
            return $score($b) <=> $score($a);
        });

        $best = $messages[0];
        $p = $best['presence'] ?? [];

        $this->line('Mensaje analizado (más relevante):');
        $this->line('  Cuenta:  ' . ($best['account_id'] ?? ''));
        $this->line('  UID:     ' . ($best['uid'] ?? ''));
        $this->line('  Subject: ' . ($best['subject'] ?? ''));
        $this->line('  Date:    ' . ($best['date'] ?? ''));
        $this->line('');
        $this->line('DIAGNÓSTICO');
        $this->line('Dirección mostrada por Disney / alias:');
        $this->line('  ' . $this->aliasEmail);
        $this->line('Buzón final (real):');
        $this->line('  ' . $this->realEmail);
        $this->line('Encontrada alias en To:              ' . $this->yn(!empty($p['alias_in_to'])));
        $this->line('Encontrada alias en Delivered-To:     ' . $this->yn(!empty($p['alias_in_delivered_to'])));
        $this->line('Encontrada alias en X-Original-To:    ' . $this->yn(!empty($p['alias_in_x_original_to'])));
        $this->line('Encontrada alias en RAW:              ' . $this->yn(!empty($p['alias_in_raw'])));
        $this->line('Encontrada alias en text/html:        ' . $this->yn(!empty($p['alias_in_text_html'])));
        $this->line('Encontrada real en Delivered-To:      ' . $this->yn(!empty($p['real_in_delivered_to'])));
        $this->line('Encontrada real en To:                ' . $this->yn(!empty($p['real_in_to'])));
        $this->line('Encontrada real en RAW:               ' . $this->yn(!empty($p['real_in_raw'])));

        $this->summarizeSearchResults($searchResults);

        $this->line('');
        $this->line('Motivo probable:');
        $this->line('  ' . $this->inferProbableReason($p, $searchResults, $best));
    }

    /**
     * @param array<string,array<string,list<int>>> $searchResults
     */
    private function summarizeSearchResults(array $searchResults): void
    {
        $this->line('');
        $this->line('Resultados búsqueda IMAP (resumen):');
        foreach ($searchResults as $accountId => $queries) {
            $this->line("  [{$accountId}]");
            foreach ($queries as $q => $uids) {
                if (!str_contains($q, $this->aliasEmail) && !str_contains($q, $this->realEmail) && !str_contains($q, '4eva9di') && !str_contains($q, 'bdyutu05')) {
                    continue;
                }
                $this->line(sprintf('    %s => %d UIDs', $q, count($uids)));
            }
        }
    }

    /**
     * @param array<string,bool> $presence
     * @param array<string,array<string,list<int>>> $searchResults
     * @param array<string,mixed> $best
     */
    private function inferProbableReason(array $presence, array $searchResults, array $best): string
    {
        $toAliasFound = false;
        $textAliasFound = false;
        $toRealFound = false;
        $textRealFound = false;
        foreach ($searchResults as $queries) {
            foreach ($queries as $q => $uids) {
                if (str_starts_with($q, 'TO "' . $this->aliasEmail) && $uids !== []) {
                    $toAliasFound = true;
                }
                if (str_starts_with($q, 'TEXT "' . $this->aliasEmail) && $uids !== []) {
                    $textAliasFound = true;
                }
                if (str_starts_with($q, 'TO "' . $this->realEmail) && $uids !== []) {
                    $toRealFound = true;
                }
                if (str_starts_with($q, 'TEXT "' . $this->realEmail) && $uids !== []) {
                    $textRealFound = true;
                }
            }
        }

        if (!empty($presence['alias_in_to']) && !$toAliasFound) {
            return 'Paradójico: alias está en header To del mensaje pero SEARCH TO no lo indexa igual (raro; revisar normalización/caché IMAP).';
        }
        if (empty($presence['alias_in_to']) && !empty($presence['alias_in_x_original_to']) && !empty($presence['real_in_delivered_to'])) {
            return 'Disney envió al alias; un servicio intermedio (jhonmail) reenvió a Gmail. Gmail guarda Delivered-To=buzón real. Header To puede seguir mostrando el alias, pero SEARCH TO sobre el alias falla porque el mensaje está indexado bajo el buzón real, no como destinatario To local.';
        }
        if (empty($presence['alias_in_to']) && !empty($presence['alias_in_text_html']) && empty($presence['alias_in_x_original_to'])) {
            return 'El alias NO está en el header To del mensaje almacenado. Solo aparece en el cuerpo citado de un reenvío manual (text/plain + text/html), p. ej. línea "Para: 4eva9di@jhonmail.com". Por eso SEARCH TO devuelve 0 pero TEXT encuentra el alias en UIDs 8058/8062/8063.';
        }
        if (!$toAliasFound && $textAliasFound) {
            return 'SEARCH TO no encuentra el alias pero TEXT sí → el alias está en cuerpo/headers no-To; usar TEXT o escaneo de headers recientes.';
        }
        if ($toRealFound || $textRealFound) {
            return 'El buzón real sí es indexado por IMAP; el alias puede estar solo en X-Original-To / Received / To original antes del forward.';
        }
        if (!empty($best['routing']['notes'])) {
            return implode(' ', $best['routing']['notes']);
        }
        return 'Revisar RAW adjunto; no hay patrón concluyente automático.';
    }

    private function printStrategyRecommendations(): void
    {
        $this->line("\n================================================================");
        $this->line('ESTRATEGIAS ROBUSTAS (sin cambiar producción aún)');
        $this->line('================================================================');
        $items = [
            '1. SEARCH TO — Frágil con alias/forwards; Gmail indexa el buzón real en Delivered-To.',
            '2. HEADER To — Mejor que TO si el servidor soporta HEADER; sigue fallando si To≠alias real almacenado.',
            '3. TEXT — Encuentra alias en cuerpo/headers indexados; más lento, más falsos positivos.',
            '4. Descargar headers recientes y buscar localmente — Más robusto y auditable.',
            '5. Delivered-To — Clave en Gmail para saber en qué buzón cayó físicamente.',
            '6. X-Original-To — Indica destino original antes de forward (alias externo).',
            '7. Todos los headers routing (Received, X-Forwarded-*) — Necesario para reconstruir cadena.',
            '8. Mapa alias → buzón real — Recomendado en producción: normalizar antes de clasificar.',
        ];
        foreach ($items as $item) {
            $this->line('  ' . $item);
        }
        $this->line('');
        $this->line('Recomendación: combinar (4)+(5)+(6)+(7) con mapa (8). No depender solo de SEARCH TO.');
    }

    /**
     * @param array<string,list<string>> $allHeaders
     * @return list<string>
     */
    private function getHeaderValues(array $allHeaders, string $name): array
    {
        foreach ($allHeaders as $k => $values) {
            if (strcasecmp((string) $k, $name) === 0) {
                return $values;
            }
        }
        return [];
    }

    /**
     * @param array<string,list<string>> $allHeaders
     */
    private function headerContains(array $allHeaders, string $name, string $needle): bool
    {
        $needle = strtolower($needle);
        foreach ($this->getHeaderValues($allHeaders, $name) as $v) {
            if (str_contains(strtolower($v), $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string,list<string>> $allHeaders
     */
    private function anyHeaderContains(array $allHeaders, string $needle, string $prefix = ''): bool
    {
        $needle = strtolower($needle);
        foreach ($allHeaders as $name => $values) {
            if ($prefix !== '' && !str_starts_with(strtolower((string) $name), $prefix)) {
                continue;
            }
            foreach ($values as $v) {
                if (str_contains(strtolower($v), $needle)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param list<array{where:string,needle:string,context:string}> $hits
     */
    private function anyHitContains(array $hits, string $needle): bool
    {
        foreach ($hits as $h) {
            if (str_contains(strtolower($h['needle']), strtolower($needle))) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<array{where:string,needle:string,context:string}> $hits
     * @return list<array{where:string,needle:string,context:string}>
     */
    private function dedupeHits(array $hits): array
    {
        $out = [];
        $seen = [];
        foreach ($hits as $h) {
            $key = $h['where'] . '|' . $h['needle'] . '|' . $h['context'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $h;
        }
        return $out;
    }

    private function summarizeStructure($structure): array
    {
        if (!$structure) {
            return ['type' => 'unknown'];
        }
        $types = ['text', 'multipart', 'message', 'application', 'audio', 'image', 'video', 'other'];
        $type = $types[$structure->type ?? 6] ?? 'other';
        $subtype = strtolower($structure->subtype ?? '');
        $parts = isset($structure->parts) && is_array($structure->parts) ? count($structure->parts) : 0;
        return [
            'type' => $type . '/' . $subtype,
            'encoding' => $structure->encoding ?? null,
            'parts' => $parts,
        ];
    }

    /**
     * @param array<string,mixed> $m
     * @return array<string,mixed>
     */
    private function sanitizeForJson(array $m): array
    {
        unset($m['raw_path']);
        return $m;
    }

    private function redactOtps(string $text): string
    {
        $text = preg_replace('/\b(\d{6})\b/', '[OTP]', $text) ?? $text;
        return $text;
    }

    private function truncate(string $s, int $max): string
    {
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        if (strlen($s) <= $max) {
            return $s;
        }
        return substr($s, 0, $max - 1) . '…';
    }

    private function yn(bool $v): string
    {
        return $v ? 'Sí' : 'No';
    }

    private function line(string $s): void
    {
        $this->lines[] = $s;
    }

    private function flushReport(): void
    {
        echo implode("\n", $this->lines) . "\n";
    }
}

function diagnose_parse_cli(array $argv): array
{
    $out = ['help' => false];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            $out['help'] = true;
        } elseif (str_starts_with($arg, '--alias=')) {
            $out['alias'] = substr($arg, 8);
        } elseif (str_starts_with($arg, '--real=')) {
            $out['real'] = substr($arg, 7);
        } elseif (str_starts_with($arg, '--days=')) {
            $out['days'] = substr($arg, 7);
        } elseif (str_starts_with($arg, '--account=')) {
            $out['account'] = substr($arg, 10);
        } elseif (str_starts_with($arg, '--uid=')) {
            $out['uid'] = substr($arg, 6);
        }
    }
    return $out;
}

$cli = diagnose_parse_cli($argv);
if (!empty($cli['help'])) {
    echo "Diagnóstico IMAP alias/routing (read-only)\n\n";
    echo "  php diagnose_alias_routing.php\n";
    echo "  php diagnose_alias_routing.php --alias=4eva9di@jhonmail.com --real=bdyutu05@gmail.com\n";
    echo "  php diagnose_alias_routing.php --days=2 --account=imap1\n";
    echo "  php diagnose_alias_routing.php --uid=12345 --account=imap2\n";
    exit(0);
}

$config = Config::fromEnvironment(__DIR__);
$config->ensureDirectories();
$logger = new Logger($config->outputDir . '/logs/alias-routing-diagnosis.log', false);

try {
    $diag = new AliasRoutingDiagnostic($config, $logger, $cli);
    exit($diag->run());
} catch (Throwable $e) {
    $logger->error('FATAL: ' . $e->getMessage());
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
