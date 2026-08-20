<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

/**
 * Cliente IMAP con escritura (borrar / mover a papelera).
 * Separado de ImapReader a propósito: el analizador sigue siendo solo lectura.
 */
final class ImapWriter
{
    public const MODE_TRASH = 'trash';
    public const MODE_EXPUNGE = 'expunge';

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
        $mailbox = $this->mailboxSpec($account, $account['folder']);

        $this->logger->info(
            "Conectando (WRITE) {$account['id']} a {$account['host']}:{$account['port']} "
            . "folder={$account['folder']} user=" . PrivacyMasker::maskEmail($account['user'])
        );

        // Sin OP_READONLY: permite store/move/delete/expunge
        $inbox = @imap_open($mailbox, $account['user'], $account['pass']);
        if ($inbox === false) {
            $err = imap_last_error() ?: 'unknown';
            $this->logger->error("Fallo IMAP WRITE {$account['id']}: " . PrivacyMasker::maskSecretsInText($err));
            return false;
        }

        $this->logger->info("IMAP WRITE {$account['id']}: OK");
        return $inbox;
    }

    /**
     * @param array{id:string,host:string,port:int,user:string,pass:string,folder:string,flags:string} $account
     */
    public function mailboxSpec(array $account, string $folder): string
    {
        return sprintf(
            '{%s:%d%s}%s',
            $account['host'],
            $account['port'],
            $account['flags'],
            $folder
        );
    }

    /**
     * Detecta carpeta de papelera típica (Gmail / genérica).
     *
     * @param resource $inbox
     */
    public function resolveTrashFolder($inbox, array $account): string
    {
        $candidates = [
            '[Gmail]/Trash',
            '[Gmail]/Bin',
            'Trash',
            'INBOX.Trash',
            'Deleted',
            'Deleted Items',
        ];

        $boxes = @imap_list($inbox, $this->mailboxSpec($account, ''), '*');
        if (!is_array($boxes)) {
            return '[Gmail]/Trash';
        }

        $normalized = [];
        foreach ($boxes as $box) {
            $name = preg_replace('/^\{[^}]+\}/', '', $box) ?: $box;
            $normalized[strtolower($name)] = $name;
        }

        foreach ($candidates as $cand) {
            $key = strtolower($cand);
            if (isset($normalized[$key])) {
                return $normalized[$key];
            }
        }

        // Heurística: carpeta cuyo nombre contiene trash/bin/papelera
        foreach ($normalized as $lower => $name) {
            if (preg_match('/(trash|bin|papelera|deleted)/', $lower)) {
                return $name;
            }
        }

        return '[Gmail]/Trash';
    }

    /**
     * @param resource $inbox
     * @return array<string,mixed>|null
     */
    public function fetchMetaByUid($inbox, int $uid, string $accountId, string $folder): ?array
    {
        $overview = @imap_fetch_overview($inbox, (string) $uid, FT_UID);
        if ($overview === false || !isset($overview[0])) {
            return null;
        }
        $ov = $overview[0];
        $msgNo = isset($ov->msgno) ? (int) $ov->msgno : (int) @imap_msgno($inbox, $uid);

        return [
            'account_id' => $accountId,
            'uid' => $uid,
            'msg_number' => $msgNo,
            'folder' => $folder,
            'subject' => isset($ov->subject) ? $this->decodeMimeHeader((string) $ov->subject) : '',
            'from' => isset($ov->from) ? $this->decodeMimeHeader((string) $ov->from) : '',
            'to' => isset($ov->to) ? $this->decodeMimeHeader((string) $ov->to) : '',
            'date' => isset($ov->date) ? (string) $ov->date : '',
            'message_id' => isset($ov->message_id) ? (string) $ov->message_id : '',
            'size' => isset($ov->size) ? (int) $ov->size : 0,
            'seen' => !empty($ov->seen),
            'deleted' => !empty($ov->deleted),
        ];
    }

    /**
     * @param resource $inbox
     * @param list<int> $uids
     * @return array{ok:list<int>,failed:list<array{uid:int,error:string}>}
     */
    public function deleteUids($inbox, array $account, array $uids, string $mode, bool $dryRun): array
    {
        $ok = [];
        $failed = [];
        $uids = array_values(array_unique(array_map('intval', $uids)));

        if ($uids === []) {
            return ['ok' => [], 'failed' => []];
        }

        if ($dryRun) {
            $this->logger->info('DRY-RUN: no se modifica el buzón. UIDs=' . implode(',', $uids));
            return ['ok' => $uids, 'failed' => []];
        }

        if ($mode === self::MODE_TRASH) {
            $trash = $this->resolveTrashFolder($inbox, $account);
            $this->logger->info("Moviendo a papelera: {$trash}");
            $sequence = implode(',', $uids);
            $moved = @imap_mail_move($inbox, $sequence, $trash, CP_UID);
            if ($moved === false) {
                $err = imap_last_error() ?: 'imap_mail_move failed';
                foreach ($uids as $uid) {
                    // Fallback por UID individual
                    $one = @imap_mail_move($inbox, (string) $uid, $trash, CP_UID);
                    if ($one === false) {
                        $e = imap_last_error() ?: $err;
                        $failed[] = ['uid' => $uid, 'error' => $e];
                        $this->logger->error("No se pudo mover UID {$uid}: " . PrivacyMasker::maskSecretsInText($e));
                    } else {
                        $ok[] = $uid;
                    }
                }
            } else {
                $ok = $uids;
            }
            @imap_expunge($inbox);
            return ['ok' => $ok, 'failed' => $failed];
        }

        // MODE_EXPUNGE: \Deleted + expunge en la carpeta actual
        foreach ($uids as $uid) {
            $flagged = @imap_setflag_full($inbox, (string) $uid, '\\Deleted', ST_UID);
            if ($flagged === false) {
                $e = imap_last_error() ?: 'imap_setflag_full failed';
                $failed[] = ['uid' => $uid, 'error' => $e];
                $this->logger->error("No se pudo marcar \\Deleted UID {$uid}: " . PrivacyMasker::maskSecretsInText($e));
                continue;
            }
            $ok[] = $uid;
        }
        @imap_expunge($inbox);
        return ['ok' => $ok, 'failed' => $failed];
    }

    /**
     * @param resource $inbox
     */
    public function close($inbox): void
    {
        @imap_close($inbox);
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
