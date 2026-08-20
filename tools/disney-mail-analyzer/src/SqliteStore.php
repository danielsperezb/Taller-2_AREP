<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class SqliteStore
{
    private \PDO $pdo;

    public function __construct(string $path)
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $this->pdo = new \PDO('sqlite:' . $path);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id TEXT NOT NULL,
                uid INTEGER NOT NULL,
                msg_number INTEGER,
                folder TEXT,
                date TEXT,
                subject TEXT,
                from_addr TEXT,
                message_id TEXT,
                size INTEGER,
                otp_masked TEXT,
                src_value TEXT,
                combined_fingerprint TEXT,
                cluster_id TEXT,
                payload_json TEXT,
                UNIQUE(account_id, uid)
            );
            CREATE TABLE IF NOT EXISTS headers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id TEXT,
                uid INTEGER,
                name TEXT,
                value TEXT
            );
            CREATE TABLE IF NOT EXISTS urls (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id TEXT,
                uid INTEGER,
                full_url TEXT,
                host TEXT,
                path TEXT,
                category TEXT
            );
            CREATE TABLE IF NOT EXISTS url_params (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id TEXT,
                uid INTEGER,
                name TEXT,
                value TEXT
            );
            CREATE TABLE IF NOT EXISTS features (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                account_id TEXT,
                uid INTEGER,
                name TEXT,
                value TEXT
            );
            CREATE TABLE IF NOT EXISTS clusters (
                id TEXT PRIMARY KEY,
                count INTEGER,
                percentage REAL,
                payload_json TEXT
            );
            CREATE TABLE IF NOT EXISTS labels (
                key TEXT PRIMARY KEY,
                label TEXT
            );
        ');
    }

    public function upsertMessage(array $msg): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO messages (account_id, uid, msg_number, folder, date, subject, from_addr, message_id, size, otp_masked, src_value, combined_fingerprint, cluster_id, payload_json)
            VALUES (:account_id, :uid, :msg_number, :folder, :date, :subject, :from_addr, :message_id, :size, :otp_masked, :src_value, :combined_fingerprint, :cluster_id, :payload_json)
            ON CONFLICT(account_id, uid) DO UPDATE SET
                subject=excluded.subject,
                combined_fingerprint=excluded.combined_fingerprint,
                cluster_id=excluded.cluster_id,
                payload_json=excluded.payload_json,
                otp_masked=excluded.otp_masked,
                src_value=excluded.src_value
        ');
        $light = $msg;
        unset($light['html'], $light['header_raw'], $light['raw_eml'], $light['text_plain']);
        if (isset($light['mime']) && is_array($light['mime'])) {
            unset($light['mime']['html'], $light['mime']['text_plain']);
        }
        if (isset($light['html_analysis']['html'])) {
            $light['html_analysis']['html'] = '[omitted]';
        }
        $stmt->execute([
            ':account_id' => $msg['account_id'],
            ':uid' => $msg['uid'],
            ':msg_number' => $msg['msg_number'] ?? null,
            ':folder' => $msg['folder'] ?? null,
            ':date' => $msg['date'] ?? null,
            ':subject' => $msg['subject'] ?? null,
            ':from_addr' => PrivacyMasker::maskFromHeader((string) ($msg['from'] ?? '')),
            ':message_id' => $msg['message_id'] ?? null,
            ':size' => $msg['size'] ?? null,
            ':otp_masked' => $msg['otp_masked'] ?? PrivacyMasker::maskOtp($msg['otp'] ?? null),
            ':src_value' => $msg['src_value'] ?? null,
            ':combined_fingerprint' => $msg['fingerprints']['combined_fingerprint'] ?? null,
            ':cluster_id' => $msg['cluster_id'] ?? null,
            ':payload_json' => json_encode($light, JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function replaceClusters(array $clusters): void
    {
        $this->pdo->exec('DELETE FROM clusters');
        $stmt = $this->pdo->prepare('INSERT INTO clusters (id, count, percentage, payload_json) VALUES (?, ?, ?, ?)');
        foreach ($clusters as $c) {
            $stmt->execute([$c['id'], $c['count'], $c['percentage'], json_encode($c)]);
        }
    }

    public function knownUids(string $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT uid FROM messages WHERE account_id = ?');
        $stmt->execute([$accountId]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }
}
