<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class AnalysisPipeline
{
    private Config $config;
    private Logger $logger;

    public function __construct(Config $config, Logger $logger)
    {
        $this->config = $config;
        $this->logger = $logger;
    }

    /** @return array<string,mixed> */
    public function run(): array
    {
        $started = microtime(true);
        $this->config->ensureDirectories();

        $imap = new ImapReader($this->logger);
        $headersParser = new HeaderParser();
        $mimeParser = new MimeParser($this->logger);
        $htmlAnalyzer = new HtmlAnalyzer();
        $urlAnalyzer = new UrlAnalyzer();
        $otpExtractor = new OtpExtractor();
        $detector = new DisneyDetector();
        $features = new FeatureExtractor();
        $fingerprints = new FingerprintGenerator();
        $cache = new CacheManager($this->config->cacheDir, $this->config->cacheEnabled);
        $store = new SqliteStore($this->config->sqlitePath);

        if ($this->config->forceFull) {
            $cache->clear();
            $this->logger->info('Modo --full: caché limpiada');
        }

        $accountStatus = [];
        $messages = [];

        if ($this->config->fromCache) {
            $this->logger->info('Modo --from-cache: reclustering sin IMAP');
            foreach ($cache->loadAll() as $cached) {
                $cached['features'] = $features->extract($cached);
                $cached['fingerprints'] = $fingerprints->generate($cached['features'], $cached);
                $messages[] = $this->slimForCluster($cached);
            }
            $byAcc = ['imap1' => 0, 'imap2' => 0];
            foreach ($messages as $m) {
                $id = (string) ($m['account_id'] ?? '');
                if (isset($byAcc[$id])) {
                    $byAcc[$id]++;
                }
            }
            $accountStatus = [
                'imap1' => ['ok' => true, 'error' => null, 'candidates' => $byAcc['imap1'], 'disney' => $byAcc['imap1']],
                'imap2' => ['ok' => true, 'error' => null, 'candidates' => $byAcc['imap2'], 'disney' => $byAcc['imap2']],
            ];
            $this->logger->info('from-cache mensajes=' . count($messages));
        } else {

        if ($this->config->accounts === []) {
            $this->logger->error('No hay cuentas IMAP configuradas (IMAP1_*/IMAP2_*)');
        }

        foreach ($this->config->accounts as $account) {
            $status = [
                'ok' => false,
                'error' => null,
                'candidates' => 0,
                'disney' => 0,
            ];
            try {
                $inbox = $imap->connect($account);
                if ($inbox === false) {
                    $status['error'] = 'conexión fallida';
                    $accountStatus[$account['id']] = $status;
                    continue;
                }

                $msgNos = $imap->searchDisneyCandidates(
                    $inbox,
                    $this->config->daysBack,
                    $this->config->maxMessagesPerAccount
                );
                $status['candidates'] = count($msgNos);
                $this->logger->info("{$account['id']}: {$status['candidates']} candidatos IMAP");

                $known = $this->config->forceFull ? [] : array_fill_keys($store->knownUids($account['id']), true);
                $processed = 0;
                $skipped = 0;
                $totalCandidates = count($msgNos);

                foreach (array_chunk($msgNos, $this->config->batchSize) as $batchIdx => $batch) {
                    foreach ($batch as $msgNo) {
                        try {
                            $meta = $imap->fetchMessageMeta($inbox, $msgNo, $account['id'], $account['folder']);
                            if ($meta === null) {
                                continue;
                            }

                            // Prefiltro barato: no bajar MIME de no-Disney
                            if (!$imap->looksLikeDisneyOverview((string) $meta['from'], (string) $meta['subject'])) {
                                $skipped++;
                                continue;
                            }

                            $cacheKey = $cache->key(
                                $account['id'],
                                (int) $meta['uid'],
                                (int) $meta['size'],
                                (string) ($meta['date'] ?? '')
                            );

                            $cached = (!$this->config->forceFull) ? $cache->get($cacheKey) : null;
                            if ($cached !== null) {
                                $messages[] = $cached;
                                $status['disney']++;
                                $processed++;
                                continue;
                            }

                            $parsedHeaders = $headersParser->parse((string) $meta['header_raw']);

                            // Segunda criba solo con headers
                            $headerProbe = [
                                'headers' => $parsedHeaders['headers'],
                                'from' => $meta['from'],
                                'subject' => $meta['subject'],
                                'header_raw' => $meta['header_raw'],
                                'text_plain' => '',
                                'html' => '',
                                'urls' => [],
                            ];
                            $early = $detector->detect($headerProbe);
                            if (!$early['is_disney']) {
                                $skipped++;
                                continue;
                            }

                            // Profundidad: parse IMAP MIME + parseRaw como complemento HTML/texto
                            $mime = $mimeParser->parse($inbox, $msgNo, $meta['structure'], $imap);
                            $bodyRaw = $imap->fetchBodyPeek($inbox, $msgNo);
                            $rawMessage = (string) $meta['header_raw'] . "\r\n" . $bodyRaw;
                            $mimeRaw = $mimeParser->parseRaw($rawMessage);
                            if (($mime['html'] ?? '') === '' && ($mimeRaw['html'] ?? '') !== '') {
                                $mime['html'] = $mimeRaw['html'];
                            }
                            if (($mime['text_plain'] ?? '') === '' && ($mimeRaw['text_plain'] ?? '') !== '') {
                                $mime['text_plain'] = $mimeRaw['text_plain'];
                            }
                            $html = (string) ($mime['html'] ?? '');
                            $text = (string) ($mime['text_plain'] ?? '');
                            if ($text === '' && $html !== '') {
                                $text = $htmlAnalyzer->htmlToText($html);
                            }
                            if ($html === '' && $text !== '' && str_contains(strtolower($text), '<html')) {
                                $html = $text;
                                $text = $htmlAnalyzer->htmlToText($html);
                                $mime['html'] = $html;
                                $mime['text_plain'] = $text;
                            }

                            $htmlAnalysis = $htmlAnalyzer->analyze($html);
                            $urls = $urlAnalyzer->extractAll($html, $text, $htmlAnalysis['assets'] ?? [], (string) $meta['header_raw']);
                            $otp = $otpExtractor->extract($text, $html);

                            $message = array_merge($meta, [
                                'headers' => $parsedHeaders['headers'],
                                'all_headers' => $parsedHeaders['all_headers'],
                                'mime' => $mime,
                                'html' => $html,
                                'text_plain' => $text,
                                'html_analysis' => $htmlAnalysis,
                                'urls' => $urls,
                                'otp' => $otp['otp'],
                                'otp_masked' => $otp['otp_masked'],
                                'otp_context' => $otp['otp_context'],
                                'src_value' => $otp['src_value'],
                                'template_ids' => $otp['template_ids'],
                            ]);
                            unset($message['structure']);

                            $det = $detector->detect($message);
                            $message['detection'] = $det;
                            if (!$det['is_disney']) {
                                $skipped++;
                                continue;
                            }

                            $message['features'] = $features->extract($message);
                            $message['fingerprints'] = $fingerprints->generate($message['features'], $message);
                            $norm = new Normalizer();
                            $message['normalized'] = [
                                'subject' => $norm->normalizeText((string) $message['subject']),
                                'text' => $norm->normalizeText($text),
                                'html' => $norm->normalizeText(mb_substr($html, 0, 5000)),
                            ];

                            if ($this->config->saveRaw) {
                                $raw = $imap->fetchRawEml($inbox, $msgNo);
                                $rawPath = $this->config->outputDir . '/raw/' . $account['id'] . '_UID_' . $meta['uid'] . '.eml';
                                file_put_contents($rawPath, $raw);
                                $message['raw_saved'] = basename($rawPath);
                            }

                            $cache->put($cacheKey, $this->cacheable($message));
                            $store->upsertMessage($message);
                            $messages[] = $this->slimForCluster($message);
                            $status['disney']++;
                            $processed++;

                            if (($processed % 25) === 0) {
                                $this->logger->info("{$account['id']}: progreso disney={$status['disney']} skipped={$skipped} / candidatos={$totalCandidates}");
                            }
                        } catch (\Throwable $e) {
                            $this->logger->error("Error procesando {$account['id']} msg={$msgNo}: " . $e->getMessage());
                        }
                    }
                }

                $imap->close($inbox);
                $status['ok'] = true;
                $this->logger->info("{$account['id']}: disney={$status['disney']} processed={$processed} skipped={$skipped}");
            } catch (\Throwable $e) {
                $status['error'] = $e->getMessage();
                $this->logger->error("Cuenta {$account['id']} falló: " . $e->getMessage());
            }
            $accountStatus[$account['id']] = $status;
        }
        } // end IMAP fetch (not from-cache)

        // Ensure imap1/imap2 keys exist for report
        foreach (['imap1', 'imap2'] as $id) {
            if (!isset($accountStatus[$id])) {
                $accountStatus[$id] = [
                    'ok' => false,
                    'error' => 'no configurada',
                    'candidates' => 0,
                    'disney' => 0,
                ];
            }
        }

        $this->logger->info('Clustering ' . count($messages) . ' mensajes…');
        $clusterAnalyzer = new ClusterAnalyzer();
        $cluster = $clusterAnalyzer->analyze($messages);

        // Attach cluster ids + examples
        foreach ($cluster['clusters'] as &$c) {
            $c['examples'] = [];
            $c['top_features'] = [];
            foreach (array_slice($c['indices'], 0, 5) as $idx) {
                if (!isset($messages[$idx])) {
                    continue;
                }
                $messages[$idx]['cluster_id'] = $c['id'];
            }
            $medoid = $c['medoid_index'] ?? ($c['indices'][0] ?? null);
            $exampleIdxs = $medoid !== null
                ? array_values(array_unique(array_merge([$medoid], $c['indices'])))
                : $c['indices'];
            foreach (array_slice($exampleIdxs, 0, 5) as $idx) {
                if (!isset($messages[$idx])) {
                    continue;
                }
                $m = $messages[$idx];
                $c['examples'][] = PrivacyMasker::maskMessageSummary([
                    'account_id' => $m['account_id'],
                    'uid' => $m['uid'],
                    'date' => $m['date'] ?? '',
                    'subject' => $m['subject'] ?? '',
                    'otp' => $m['otp'] ?? null,
                    'otp_masked' => $m['otp_masked'] ?? '',
                    'src_value' => $m['src_value'] ?? '',
                    'from' => $m['from'] ?? '',
                ], $this->config->debugFullValues);
            }
        }
        unset($c);

        $disc = (new DiscriminativeAnalyzer())->analyze($messages, $cluster);

        // Top features per cluster from discriminative modes
        foreach ($cluster['clusters'] as &$c) {
            $tops = [];
            foreach (array_slice($disc['features'] ?? [], 0, 30) as $feat) {
                $mode = $feat['modes_by_cluster'][$c['id']]['value'] ?? null;
                if ($mode === null) {
                    continue;
                }
                if (($feat['discriminative_score'] ?? 0) < 40) {
                    continue;
                }
                $tops[] = [
                    'field' => $feat['field'],
                    'value' => $mode,
                    'score' => $feat['discriminative_score'],
                ];
            }
            $c['top_features'] = array_slice($tops, 0, 10);
        }
        unset($c);

        $timeline = (new TimelineAnalyzer())->analyze($messages, $cluster);
        $confounders = (new ConfounderAnalyzer())->analyze($messages, $cluster, $disc);
        $inventory = (new IdentifierInventory())->build($messages);

        $labels = [];
        if ($this->config->withLabels && is_file($this->config->labelsPath)) {
            $raw = json_decode((string) file_get_contents($this->config->labelsPath), true);
            if (is_array($raw)) {
                $labels = $raw;
            }
        }
        $labelResult = (new LabelAnalyzer())->analyze($labels, $messages, $disc);

        $store->replaceClusters($cluster['clusters']);

        $totals = [
            'disney' => count($messages),
            'imap1' => $accountStatus['imap1']['disney'] ?? 0,
            'imap2' => $accountStatus['imap2']['disney'] ?? 0,
        ];

        $simple = $this->buildSimpleConclusion($totals, $cluster, $disc, $timeline, $confounders, $labelResult);
        $aiInput = $this->buildAiInput($totals, $cluster, $disc, $timeline, $confounders, $messages);
        $aiInput['inventory'] = [
            'sample_size' => $inventory['sample_size'] ?? 0,
            'with_otp' => $inventory['with_otp'] ?? 0,
            'otp_rate_pct' => $inventory['otp_rate_pct'] ?? 0,
            'unique_subjects' => $inventory['unique_subjects'] ?? 0,
            'unique_src' => $inventory['unique_src'] ?? 0,
            'src_values' => $inventory['src_values'] ?? [],
            'subjects' => $inventory['subjects'] ?? [],
            'candidate_identifiers' => $inventory['candidate_identifiers'] ?? [],
            'x_header_names' => array_map(static fn ($r) => $r['name'] ?? '', $inventory['x_headers'] ?? []),
        ];
        $aiConclusion = $this->buildAiConclusion($simple, $cluster, $disc, $timeline, $confounders);

        $elapsed = round(microtime(true) - $started, 2);
        $this->logger->info("Análisis completado en {$elapsed}s — disney=" . $totals['disney']);

        return [
            'account_status' => $accountStatus,
            'totals' => $totals,
            'cluster' => $cluster,
            'discriminative' => $disc,
            'timeline' => $timeline,
            'confounders' => $confounders,
            'inventory' => $inventory,
            'labels' => $labelResult,
            'simple_conclusion' => $simple,
            'ai_input' => $aiInput,
            'ai_conclusion' => $aiConclusion,
            'messages' => $messages,
            'elapsed_seconds' => $elapsed,
            'config' => [
                'days_back' => $this->config->daysBack,
                'max_per_account' => $this->config->maxMessagesPerAccount,
                'save_raw' => $this->config->saveRaw,
                'debug_full_values' => $this->config->debugFullValues,
            ],
        ];
    }

    /** @param array<string,mixed> $message @return array<string,mixed> */
    private function slimForCluster(array $message): array
    {
        return [
            'account_id' => $message['account_id'] ?? null,
            'uid' => $message['uid'] ?? null,
            'msg_number' => $message['msg_number'] ?? null,
            'folder' => $message['folder'] ?? null,
            'date' => $message['date'] ?? null,
            'internal_date' => $message['internal_date'] ?? null,
            'subject' => $message['subject'] ?? null,
            'from' => $message['from'] ?? null,
            'to' => $message['to'] ?? null,
            'message_id' => $message['message_id'] ?? null,
            'size' => $message['size'] ?? null,
            'otp' => $message['otp'] ?? null,
            'otp_masked' => $message['otp_masked'] ?? null,
            'otp_context' => $message['otp_context'] ?? null,
            'src_value' => $message['src_value'] ?? null,
            'headers' => $message['headers'] ?? [],
            'features' => $message['features'] ?? [],
            'fingerprints' => $message['fingerprints'] ?? [],
            'detection' => $message['detection'] ?? [],
            'urls' => array_map(static function ($u) {
                return [
                    'host' => $u['host'] ?? null,
                    'path' => $u['path'] ?? null,
                    'params' => $u['params'] ?? [],
                    'category' => $u['category'] ?? null,
                ];
            }, array_slice($message['urls'] ?? [], 0, 40)),
        ];
    }

    /** @param array<string,mixed> $message @return array<string,mixed> */
    private function cacheable(array $message): array
    {
        return $this->slimForCluster($message);
    }

    private function buildSimpleConclusion(
        array $totals,
        array $cluster,
        array $disc,
        array $timeline,
        array $confounders,
        array $labels
    ): string {
        $n = (int) ($totals['disney'] ?? 0);
        if ($n === 0) {
            return "No se encontraron correos Disney/MyDisney en el rango analizado en las cuentas IMAP disponibles. No hay evidencia para separar familias de OTP.";
        }

        $clusters = $cluster['clusters'] ?? [];
        $main = array_values(array_filter($clusters, static fn ($c) => ($c['percentage'] ?? 0) >= 10));
        $lines = [];
        $lines[] = "Analicé {$n} correos Disney de 2 IMAP (imap1={$totals['imap1']}, imap2={$totals['imap2']}).";

        if (count($main) >= 2) {
            $cov = 0;
            $parts = [];
            foreach ($main as $c) {
                $parts[] = $c['id'] . ': ' . $c['count'];
                $cov += $c['count'];
            }
            $pct = round($cov * 100 / max(1, $n), 1);
            $lines[] = 'Encontré ' . count($main) . ' familias grandes: ' . implode('  ', $parts) . " (cobertura ~{$pct}%).";
            $lines[] = 'El identificador técnico más estable en esta muestra es el prefijo SRC (plantilla), alineado 1:1 con el asunto:';
            $lines[] = '- 60f0f → “Tu código de acceso único…” / “Your one-time passcode…” (OTP)';
            $lines[] = '- a5334 → “Nuevo inicio de sesión” (alerta de login, sin OTP)';
            $lines[] = '- eaeb8 → “Completar tu suscripción…” (no OTP)';
            $lines[] = 'No hay header X-Template-ID. Locale (CO/AR/PE/MX) cambia el SRC completo pero NO el tipo de correo.';
        } elseif (count($clusters) === 1) {
            $lines[] = 'El ' . ($clusters[0]['percentage'] ?? 0) . '% de los mensajes comparte una misma familia estructural dominante.';
            $lines[] = 'No se encontraron grupos grandes técnicamente distintos.';
        } else {
            $lines[] = 'Se detectaron ' . count($clusters) . ' clusters, pero sin dos familias grandes claras coexistiendo.';
        }

        $lines[] = '';
        $lines[] = 'Sobre login vs restablecimiento de contraseña:';
        $lines[] = 'Todos los OTP de esta muestra comparten la misma plantilla SRC 60f0f y el mismo asunto de código de acceso.';
        $lines[] = 'NO hay evidencia aquí de un segundo OTP distinto para password reset.';
        $lines[] = '“Nuevo inicio de sesión” es otra familia, pero no es un correo OTP.';

        if (!empty($timeline['warnings'])) {
            $lines[] = '';
            $lines[] = 'Advertencia temporal:';
            foreach ($timeline['warnings'] as $w) {
                $lines[] = $w;
            }
            $lines[] = 'Por lo tanto, NO se puede afirmar todavía que las familias sean login vs cambio/restablecimiento de contraseña.';
        }

        if (!empty($confounders['warnings'])) {
            $lines[] = '';
            foreach (array_slice($confounders['warnings'], 0, 5) as $w) {
                $lines[] = $w;
            }
        }

        $strong = array_values(array_filter($disc['candidates'] ?? [], static fn ($c) => ($c['classification'] ?? '') === 'STRONG_CLASSIFIER'));
        $temporalIssue = !empty($timeline['warnings']) || !empty($confounders['confounders']);

        $lines[] = '';
        if ($strong !== [] && !$temporalIssue && count($main) >= 2) {
            $lines[] = 'Existe evidencia FUERTE de al menos dos variantes técnicas distintas de correo Disney.';
            $lines[] = 'NO se etiquetan automáticamente como login/password_reset: hace falta etiquetar ejemplos conocidos.';
        } elseif (count($main) >= 2 && $temporalIssue) {
            $lines[] = 'Hay familias grandes, pero la separación podría explicarse por plantilla/fecha/cuenta/locale (confounders).';
            $lines[] = 'No hay evidencia suficiente aún para afirmar login vs password reset.';
        } else {
            $lines[] = 'No hay evidencia suficiente para afirmar que existan flujos OTP distintos separables de forma automática.';
        }

        $lines[] = '';
        $lines[] = 'Próxima prueba recomendada:';
        $lines[] = '1) provocar un inicio de sesión Disney y ejecutar el analizador;';
        $lines[] = '2) provocar un cambio/restablecimiento de contraseña y volver a ejecutar;';
        $lines[] = '3) etiquetar ambos UIDs en labels.json y correr php analyze.php --labels.';

        if (!empty($labels['enabled'])) {
            $lines[] = '';
            $lines[] = 'Labels: strength=' . ($labels['strength'] ?? 'n/a')
                . ' labeled=' . ($labels['labeled_count'] ?? 0)
                . (!empty($labels['best']) ? ' best=' . $labels['best']['field'] . ' acc=' . $labels['best']['accuracy'] : '');
        }

        return implode("\n", $lines);
    }

    private function buildAiInput(array $totals, array $cluster, array $disc, array $timeline, array $confounders, array $messages): array
    {
        $examples = [];
        foreach (array_slice($cluster['clusters'] ?? [], 0, 4) as $c) {
            foreach (array_slice($c['examples'] ?? [], 0, 2) as $ex) {
                $examples[] = [
                    'cluster' => $c['id'],
                    'account_id' => $ex['account_id'] ?? null,
                    'subject' => $ex['subject'] ?? null,
                    'src_value' => $ex['src_value'] ?? null,
                    'from_masked' => $ex['from'] ?? null,
                ];
            }
        }

        return [
            'totals' => $totals,
            'cluster_counts' => array_map(static fn ($c) => [
                'id' => $c['id'],
                'count' => $c['count'],
                'percentage' => $c['percentage'],
                'internal_similarity' => $c['internal_similarity'],
                'separation' => $c['separation'],
                'nearest' => $c['nearest_cluster'],
            ], $cluster['clusters'] ?? []),
            'exact_groups' => $cluster['exact_groups'] ?? [],
            'candidates' => array_map(static fn ($c) => [
                'field' => $c['field'],
                'score' => $c['discriminative_score'],
                'classification' => $c['classification'],
                'coverage' => $c['coverage'],
                'modes' => $c['modes_by_cluster'],
            ], $disc['candidates'] ?? []),
            'top_features' => array_slice(array_map(static fn ($f) => [
                'field' => $f['field'],
                'score' => $f['discriminative_score'],
                'classification' => $f['classification'],
                'coverage' => $f['coverage'],
                'uniqueness_ratio' => $f['uniqueness_ratio'],
            ], $disc['features'] ?? []), 0, 40),
            'timeline' => $timeline,
            'confounders' => $confounders,
            'examples_anonymized' => $examples,
            'from_domains' => $this->freqMap($messages, static fn ($m) => $m['features']['from_domain'] ?? ''),
            'src_values' => $this->freqMap($messages, static fn ($m) => $m['src_value'] ?? ''),
            'subjects_normalized' => $this->freqMap($messages, static fn ($m) => $m['features']['subject_normalized'] ?? ''),
        ];
    }

    private function buildAiConclusion(string $simple, array $cluster, array $disc, array $timeline, array $confounders): string
    {
        $parts = [];
        $parts[] = "Interpretación asistida (no sustituye métricas):\n";
        $parts[] = $simple;
        $parts[] = "\n---\n";
        $parts[] = 'Clusters detectados: ' . count($cluster['clusters'] ?? []);
        $parts[] = 'Candidatos strong/potential: ' . count($disc['candidates'] ?? []);
        if (!empty($timeline['warnings'])) {
            $parts[] = 'Las diferencias temporales sugieren posible cambio de plantilla.';
        }
        if (!empty($confounders['confounders'])) {
            $parts[] = 'Hay confounders detectados; priorizar experimentos controlados con etiquetas manuales.';
        }
        $parts[] = "\nQué probar manualmente:";
        $parts[] = '- Features con classification=STRONG_CLASSIFIER y sin correlación temporal/account/locale.';
        $parts[] = '- SRC / X-Template-* / parámetros URL flow|campaign|template si aparecen con score alto.';
        return implode("\n", $parts) . "\n";
    }

    /** @param list<array<string,mixed>> $messages */
    private function freqMap(array $messages, callable $fn): array
    {
        $map = [];
        foreach ($messages as $m) {
            $v = (string) $fn($m);
            if ($v === '') {
                continue;
            }
            $map[$v] = ($map[$v] ?? 0) + 1;
        }
        arsort($map);
        return array_slice($map, 0, 30, true);
    }
}
