<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

/**
 * Cliente IMAP SOLO LECTURA (analyze.php).
 * Usa FT_PEEK; nunca marca leído, mueve, elimina ni modifica flags.
 * Para borrar correos usar ImapWriter + delete.php.
 */
final class ImapReader
{
    private Logger $logger;

    public function __construct(Logger $logger)
    {
        $this->logger = $logger;
        if (!function_exists('imap_open')) {
            throw new \RuntimeException('Extensión PHP IMAP no disponible');
        }
    }

    /**
     * @param array{id:string,host:string,port:int,user:string,pass:string,folder:string,flags:string} $account
     * @return resource|false
     */
    public function connect(array $account)
    {
        $mailbox = sprintf(
            '{%s:%d%s}%s',
            $account['host'],
            $account['port'],
            $account['flags'],
            $account['folder']
        );

        $this->logger->info("Conectando cuenta {$account['id']} a {$account['host']}:{$account['port']} folder={$account['folder']} user=" . PrivacyMasker::maskEmail($account['user']));

        // OP_READONLY: no permite modificar el buzón
        $inbox = @imap_open($mailbox, $account['user'], $account['pass'], OP_READONLY);
        if ($inbox === false) {
            $err = imap_last_error() ?: 'unknown';
            $this->logger->error("Fallo IMAP {$account['id']}: " . PrivacyMasker::maskSecretsInText($err));
            return false;
        }

        $this->logger->info("IMAP {$account['id']}: OK (readonly)");
        return $inbox;
    }

    /**
     * @param resource $inbox
     * @return list<int> message numbers
     */
    public function searchDisneyCandidates($inbox, int $daysBack, int $max): array
    {
        $since = date('d-M-Y', strtotime("-{$daysBack} days"));

        $knownSenders = [
            'Member.Services@disneyaccount.com',
            'disneyplus@mail.disneyplus.com',
            'disneyplus@trx.mail2.disneyplus.com',
            'disneyplus@mail2.disneyplus.com',
        ];

        // Una sola búsqueda OR encadenada (mucho más rápida en Gmail)
        $fromClause = 'FROM "' . $knownSenders[0] . '"';
        for ($i = 1; $i < count($knownSenders); $i++) {
            $fromClause = 'OR ' . $fromClause . ' FROM "' . $knownSenders[$i] . '"';
        }
        $criteria = 'SINCE "' . $since . '" ' . $fromClause;

        $msgNos = [];
        $foundNums = @imap_search($inbox, $criteria);
        if (is_array($foundNums)) {
            foreach ($foundNums as $n) {
                $msgNos[(int) $n] = (int) $n;
            }
        }

        // Fallback individual si el OR falla en el servidor
        if ($msgNos === []) {
            foreach ($knownSenders as $sender) {
                $found = @imap_search($inbox, 'SINCE "' . $since . '" FROM "' . $sender . '"');
                if (!is_array($found)) {
                    continue;
                }
                foreach ($found as $n) {
                    $msgNos[(int) $n] = (int) $n;
                }
            }
        }

        $list = array_values($msgNos);
        rsort($list, SORT_NUMERIC);
        if (count($list) > $max) {
            $list = array_slice($list, 0, $max);
        }

        $this->logger->info('Candidatos IMAP Disney (remitentes conocidos): ' . count($list));
        return $list;
    }

    /**
     * Prefiltro rápido solo con overview (sin body).
     */
    public function looksLikeDisneyOverview(string $from, string $subject): bool
    {
        $blob = strtolower($from . ' ' . $subject);
        foreach ([
            'disney', 'mydisney', 'disneyplus', 'disneyaccount', 'bamgrid',
            'member.services@disneyaccount.com',
            'disneyplus@mail.disneyplus.com',
            'disneyplus@trx.mail2.disneyplus.com',
            'disneyplus@mail2.disneyplus.com',
        ] as $needle) {
            if (str_contains($blob, $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param resource $inbox
     * @return array<string,mixed>|null
     */
    public function fetchMessageMeta($inbox, int $msgNo, string $accountId, string $folder): ?array
    {
        $overview = @imap_fetch_overview($inbox, (string) $msgNo, 0);
        if ($overview === false || !isset($overview[0])) {
            return null;
        }
        $ov = $overview[0];
        $uid = isset($ov->uid) ? (int) $ov->uid : (int) @imap_uid($inbox, $msgNo);
        $headerRaw = @imap_fetchheader($inbox, $msgNo) ?: '';

        $structure = @imap_fetchstructure($inbox, $msgNo);
        $size = isset($ov->size) ? (int) $ov->size : 0;

        return [
            'account_id' => $accountId,
            'msg_number' => $msgNo,
            'uid' => $uid,
            'folder' => $folder,
            'internal_date' => isset($ov->date) ? (string) $ov->date : null,
            'flags' => $this->extractFlags($ov),
            'subject' => isset($ov->subject) ? $this->decodeMimeHeader((string) $ov->subject) : '',
            'from' => isset($ov->from) ? $this->decodeMimeHeader((string) $ov->from) : '',
            'to' => isset($ov->to) ? $this->decodeMimeHeader((string) $ov->to) : '',
            'date' => isset($ov->date) ? (string) $ov->date : '',
            'message_id' => isset($ov->message_id) ? (string) $ov->message_id : '',
            'size' => $size,
            'header_raw' => $headerRaw,
            'structure' => $structure,
        ];
    }

    /**
     * Fetch body with FT_PEEK — never marks as read.
     *
     * @param resource $inbox
     */
    public function fetchBodyPeek($inbox, int $msgNo, string $section = ''): string
    {
        if ($section === '') {
            $body = @imap_body($inbox, $msgNo, FT_PEEK);
            return is_string($body) ? $body : '';
        }
        $body = @imap_fetchbody($inbox, $msgNo, $section, FT_PEEK);
        return is_string($body) ? $body : '';
    }

    /**
     * Full RFC822 with FT_PEEK.
     *
     * @param resource $inbox
     */
    public function fetchRawEml($inbox, int $msgNo): string
    {
        $raw = @imap_fetchbody($inbox, $msgNo, '', FT_PEEK);
        if (!is_string($raw) || $raw === '') {
            // Fallback: header + body peek
            $h = @imap_fetchheader($inbox, $msgNo) ?: '';
            $b = @imap_body($inbox, $msgNo, FT_PEEK) ?: '';
            return $h . $b;
        }
        return $raw;
    }

    /**
     * @param resource $inbox
     */
    public function close($inbox): void
    {
        // No expunge, no store
        @imap_close($inbox);
    }

    private function extractFlags(object $ov): array
    {
        $flags = [];
        foreach (['seen', 'flagged', 'answered', 'deleted', 'draft', 'recent'] as $f) {
            if (!empty($ov->$f)) {
                $flags[] = $f;
            }
        }
        return $flags;
    }

    public function decodeMimeHeader(string $value): string
    {
        $decoded = @imap_mime_header_decode($value);
        if (!is_array($decoded)) {
            return $value;
        }
        $out = '';
        foreach ($decoded as $part) {
            $charset = ($part->charset === 'default') ? 'UTF-8' : $part->charset;
            $text = $part->text;
            if (strtoupper($charset) !== 'UTF-8') {
                $converted = @mb_convert_encoding($text, 'UTF-8', $charset);
                $text = $converted !== false ? $converted : $text;
            }
            $out .= $text;
        }
        return $out;
    }
}
