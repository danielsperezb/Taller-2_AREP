<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

/**
 * Enmascarado de datos sensibles para reportes/logs.
 * Nunca loguea contraseñas IMAP.
 */
final class PrivacyMasker
{
    public static function maskEmail(string $email): string
    {
        $email = trim($email);
        if ($email === '' || !str_contains($email, '@')) {
            return self::maskToken($email);
        }
        [$local, $domain] = explode('@', $email, 2);
        $prefix = substr($local, 0, min(3, max(1, strlen($local))));
        return $prefix . '***@' . $domain;
    }

    public static function maskOtp(?string $otp): string
    {
        if ($otp === null || $otp === '') {
            return '';
        }
        if (strlen($otp) <= 2) {
            return str_repeat('*', strlen($otp));
        }
        return substr($otp, 0, 2) . str_repeat('*', max(0, strlen($otp) - 2));
    }

    public static function maskToken(string $token): string
    {
        $token = trim($token);
        $len = strlen($token);
        if ($len <= 8) {
            return substr($token, 0, 2) . '…' . substr($token, -2);
        }
        return substr($token, 0, 4) . '…' . substr($token, -4);
    }

    public static function maskFromHeader(string $from): string
    {
        if (preg_match('/<([^>]+)>/', $from, $m)) {
            $masked = self::maskEmail($m[1]);
            return preg_replace('/<[^>]+>/', '<' . $masked . '>', $from) ?? $masked;
        }
        if (str_contains($from, '@')) {
            return self::maskEmail($from);
        }
        return $from;
    }

    public static function maskSecretsInText(string $text): string
    {
        // Redactar posibles app passwords / pass= en logs
        $text = preg_replace('/\b(IMAP\d*_?PASS|password|passwd|pass)\s*[:=]\s*\S+/i', '$1=***REDACTED***', $text) ?? $text;
        $text = preg_replace('/\b[A-Za-z0-9]{4}\s+[A-Za-z0-9]{4}\s+[A-Za-z0-9]{4}\s+[A-Za-z0-9]{4}\b/', '**** **** **** ****', $text) ?? $text;
        $text = preg_replace('/\b[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}\b/', '[EMAIL]', $text) ?? $text;
        return $text;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function maskMessageSummary(array $data, bool $debugFull = false): array
    {
        if ($debugFull) {
            return $data;
        }

        if (isset($data['otp'])) {
            $data['otp_masked'] = self::maskOtp((string) $data['otp']);
            unset($data['otp']);
        }
        if (isset($data['from'])) {
            $data['from'] = self::maskFromHeader((string) $data['from']);
        }
        if (isset($data['to'])) {
            $data['to'] = self::maskFromHeader((string) $data['to']);
        }
        if (isset($data['otp_context'])) {
            $data['otp_context'] = preg_replace('/\b\d{6}\b/', '[OTP]', (string) $data['otp_context']);
        }
        return $data;
    }
}
