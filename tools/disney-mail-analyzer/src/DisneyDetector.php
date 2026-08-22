<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class DisneyDetector
{
    private const KNOWN_SENDERS = [
        'member.services@disneyaccount.com',
        'disneyplus@mail.disneyplus.com',
        'disneyplus@trx.mail2.disneyplus.com',
        'disneyplus@mail2.disneyplus.com',
    ];

    private const KEYWORDS = [
        'disney',
        'mydisney',
        'disney+',
        'disneyplus',
        'bamgrid',
        'thewaltdisneycompany',
        'walt disney',
        'disneyaccount',
    ];

    private const DOMAINS = [
        'disney.com',
        'disneyplus.com',
        'disneyaccount.com',
        'bamgrid.com',
        'thewaltdisneycompany.com',
        'mail.disneyplus.com',
        'mail2.disneyplus.com',
        'trx.mail2.disneyplus.com',
    ];

    /**
     * @param array<string,mixed> $message
     * @return array{is_disney:bool,detected_by:list<string>,score:int,reasons:list<string>}
     */
    public function detect(array $message): array
    {
        $detectedBy = [];
        $reasons = [];
        $score = 0;

        $headers = $message['headers'] ?? [];
        $headerStr = static function ($value): string {
            if (is_array($value)) {
                return strtolower(implode(' ', array_map('strval', $value)));
            }
            return strtolower((string) $value);
        };
        $from = $headerStr($headers['From'] ?? $message['from'] ?? '');
        $returnPath = $headerStr($headers['Return-Path'] ?? '');
        $replyTo = $headerStr($headers['Reply-To'] ?? '');
        $subject = $headerStr($message['subject'] ?? $headers['Subject'] ?? '');
        $body = strtolower((string) (($message['text_plain'] ?? '') . ' ' . ($message['html'] ?? '')));
        $headerBlob = strtolower((string) ($message['header_raw'] ?? ''));

        foreach (self::KNOWN_SENDERS as $sender) {
            if (str_contains($from, $sender)) {
                $detectedBy[] = 'from';
                $reasons[] = "known_sender:{$sender}";
                $score += 50;
                break;
            }
        }

        if ($this->containsKeyword($from)) {
            if (!in_array('from', $detectedBy, true)) {
                $detectedBy[] = 'from';
            }
            $reasons[] = 'from_keyword';
            $score += 20;
        }

        if ($this->containsKeyword($returnPath) || $this->containsDomain($returnPath)) {
            $detectedBy[] = 'return_path';
            $reasons[] = 'return_path_match';
            $score += 15;
        }

        if ($this->containsKeyword($replyTo) || $this->containsDomain($replyTo)) {
            $detectedBy[] = 'header';
            $reasons[] = 'reply_to_match';
            $score += 10;
        }

        if ($this->containsKeyword($subject)) {
            $detectedBy[] = 'subject';
            $reasons[] = 'subject_keyword';
            $score += 15;
        }

        if ($this->containsKeyword($body) || $this->containsDomain($body)) {
            $detectedBy[] = 'body';
            $reasons[] = 'body_keyword';
            $score += 10;
        }

        foreach (($message['urls'] ?? []) as $url) {
            $host = strtolower((string) ($url['host'] ?? ''));
            $full = strtolower((string) ($url['full_url'] ?? ''));
            if ($this->containsDomain($host) || $this->containsKeyword($full)) {
                $detectedBy[] = 'url';
                $detectedBy[] = 'domain';
                $reasons[] = 'url_domain:' . $host;
                $score += 20;
                break;
            }
        }

        if ($this->containsKeyword($headerBlob) || $this->containsDomain($headerBlob)) {
            if (!in_array('header', $detectedBy, true)) {
                $detectedBy[] = 'header';
            }
            $reasons[] = 'header_keyword';
            $score += 5;
        }

        $detectedBy = array_values(array_unique($detectedBy));
        $isDisney = $score >= 20 || in_array('from', $detectedBy, true);

        return [
            'is_disney' => $isDisney,
            'detected_by' => $detectedBy,
            'score' => $score,
            'reasons' => array_values(array_unique($reasons)),
        ];
    }

    private function containsKeyword(string $text): bool
    {
        foreach (self::KEYWORDS as $kw) {
            if ($kw !== '' && str_contains($text, $kw)) {
                return true;
            }
        }
        return false;
    }

    private function containsDomain(string $text): bool
    {
        foreach (self::DOMAINS as $d) {
            if (str_contains($text, $d)) {
                return true;
            }
        }
        return false;
    }
}
