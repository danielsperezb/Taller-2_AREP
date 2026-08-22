<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class Config
{
    public string $baseDir;
    public string $outputDir;
    public string $cacheDir;
    public string $logFile;
    public string $sqlitePath;
    public string $labelsPath;

    /** @var list<array{id:string,host:string,port:int,user:string,pass:string,folder:string,flags:string}> */
    public array $accounts = [];

    public int $daysBack = 180;
    public int $maxMessagesPerAccount = 5000;
    public int $batchSize = 50;
    public bool $saveRaw = false;
    public bool $debugFullValues = false;
    public bool $cacheEnabled = true;
    public bool $forceFull = false;
    public bool $withLabels = false;
    public bool $fromCache = false;

    public static function fromEnvironment(string $baseDir, array $cli = []): self
    {
        $cfg = new self();
        $cfg->baseDir = $baseDir;
        $cfg->outputDir = $baseDir . '/output';
        $cfg->cacheDir = $baseDir . '/cache';
        $cfg->logFile = $cfg->outputDir . '/logs/analyzer.log';
        $cfg->sqlitePath = $cfg->outputDir . '/analysis.sqlite';
        $cfg->labelsPath = $baseDir . '/labels.json';

        $cfg->daysBack = self::intEnv('DAYS_BACK', 180);
        $cfg->maxMessagesPerAccount = self::intEnv('MAX_MESSAGES_PER_ACCOUNT', 5000);
        $cfg->batchSize = self::intEnv('BATCH_SIZE', 50);
        $cfg->saveRaw = self::boolEnv('SAVE_RAW', false);
        $cfg->debugFullValues = self::boolEnv('DEBUG_FULL_VALUES', false);
        $cfg->cacheEnabled = self::boolEnv('CACHE_ENABLED', true);

        if (!empty($cli['full'])) {
            $cfg->forceFull = true;
        }
        if (!empty($cli['from-cache'])) {
            $cfg->fromCache = true;
        }
        if (!empty($cli['labels'])) {
            $cfg->withLabels = true;
        }
        if (!empty($cli['save-raw'])) {
            $cfg->saveRaw = true;
        }
        if (isset($cli['days'])) {
            $cfg->daysBack = max(1, (int) $cli['days']);
        }
        if (isset($cli['max'])) {
            $cfg->maxMessagesPerAccount = max(1, (int) $cli['max']);
        }

        foreach ([1, 2, 3] as $n) {
            $user = getenv("IMAP{$n}_USER") ?: '';
            $pass = getenv("IMAP{$n}_PASS") ?: '';
            if ($user === '' || $pass === '') {
                continue;
            }
            $cfg->accounts[] = [
                'id' => "imap{$n}",
                'host' => getenv("IMAP{$n}_HOST") ?: 'imap.gmail.com',
                'port' => (int) (getenv("IMAP{$n}_PORT") ?: 993),
                'user' => $user,
                'pass' => $pass,
                'folder' => getenv("IMAP{$n}_FOLDER") ?: 'INBOX',
                'flags' => getenv("IMAP{$n}_FLAGS") ?: '/imap/ssl/novalidate-cert',
            ];
        }

        return $cfg;
    }

    public function ensureDirectories(): void
    {
        foreach ([
            $this->outputDir,
            $this->outputDir . '/logs',
            $this->outputDir . '/raw',
            $this->cacheDir,
        ] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new \RuntimeException("No se pudo crear directorio: {$dir}");
            }
        }
    }

    private static function intEnv(string $key, int $default): int
    {
        $v = getenv($key);
        if ($v === false || $v === '') {
            return $default;
        }
        return (int) $v;
    }

    private static function boolEnv(string $key, bool $default): bool
    {
        $v = getenv($key);
        if ($v === false || $v === '') {
            return $default;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }
}
