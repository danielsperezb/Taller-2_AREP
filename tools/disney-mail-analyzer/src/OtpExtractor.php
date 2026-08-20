<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class OtpExtractor
{
    private const CONTEXT_PATTERNS = [
        'código de acceso',
        'codigo de acceso',
        'one-time passcode',
        'one time passcode',
        'verification code',
        'verify code',
        'código de verificación',
        'codigo de verificacion',
        'security code',
        'passcode',
        'otp',
        'código de seguridad',
        'codigo de seguridad',
        'tu código',
        'tu codigo',
        'your code',
    ];

    /**
     * @return array{otp:?string,otp_masked:string,otp_context:?string,src_value:?string,template_ids:list<string>}
     */
    public function extract(string $text, string $html = ''): array
    {
        $plain = $text;
        if ($html !== '') {
            $plain .= "\n" . (new HtmlAnalyzer())->htmlToText($html);
        }
        $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = preg_replace('/\s+/', ' ', $plain) ?? $plain;

        $otp = null;
        $context = null;

        // Prefer OTP near keyword context
        foreach (self::CONTEXT_PATTERNS as $phrase) {
            $pattern = '/' . preg_quote($phrase, '/') . '.{0,80}?(\d{6})/iu';
            if (preg_match($pattern, $plain, $m, PREG_OFFSET_CAPTURE)) {
                $otp = $m[1][0];
                $start = max(0, $m[0][1] - 40);
                $snippet = substr($plain, $start, 160);
                $context = trim(preg_replace('/\b' . preg_quote($otp, '/') . '\b/', '[OTP]', $snippet) ?? $snippet);
                break;
            }
            $pattern2 = '/(\d{6}).{0,40}?' . preg_quote($phrase, '/') . '/iu';
            if ($otp === null && preg_match($pattern2, $plain, $m, PREG_OFFSET_CAPTURE)) {
                $otp = $m[1][0];
                $start = max(0, $m[0][1] - 40);
                $snippet = substr($plain, $start, 160);
                $context = trim(preg_replace('/\b' . preg_quote($otp, '/') . '\b/', '[OTP]', $snippet) ?? $snippet);
                break;
            }
        }

        // Solo aceptar 6 dígitos “sueltos” si hay keyword OTP real cerca (±60 chars),
        // no por la mera presencia de la palabra en otra parte del mensaje.
        if ($otp === null && preg_match_all('/(?:^|[^0-9])(\d{6})(?:[^0-9]|$)/', $plain, $mm, PREG_OFFSET_CAPTURE)) {
            foreach ($mm[1] as $match) {
                $candidate = $match[0];
                $pos = (int) $match[1];
                $window = mb_substr($plain, max(0, $pos - 60), 120);
                $hasHint = false;
                foreach (self::CONTEXT_PATTERNS as $phrase) {
                    // Evitar match demasiado genérico de "código"/"codigo" sin "acceso/verif/OTP"
                    if (in_array($phrase, ['código', 'codigo'], true)) {
                        continue;
                    }
                    if (mb_stripos($window, $phrase) !== false) {
                        $hasHint = true;
                        break;
                    }
                }
                if ($hasHint) {
                    $otp = $candidate;
                    $start = max(0, $pos - 40);
                    $snippet = substr($plain, $start, 120);
                    $context = trim(preg_replace('/\b' . preg_quote($otp, '/') . '\b/', '[OTP]', $snippet) ?? $snippet);
                    break;
                }
            }
        }

        $src = null;
        $templateIds = [];
        $search = $text . "\n" . $html;
        if (preg_match('/\bSRC:\s*([A-Za-z0-9_\-]+)/i', $search, $m)) {
            $src = $m[1];
            $templateIds[] = $m[1];
        }
        if (preg_match_all('/\b([A-Fa-f0-9]{4,8}_[A-Z]{2}_[A-Z]{2}(?:-\d+)?)\b/', $search, $mm)) {
            foreach ($mm[1] as $tid) {
                $templateIds[] = $tid;
                if ($src === null) {
                    $src = $tid;
                }
            }
        }

        return [
            'otp' => $otp,
            'otp_masked' => PrivacyMasker::maskOtp($otp),
            'otp_context' => $context,
            'src_value' => $src,
            'template_ids' => array_values(array_unique($templateIds)),
        ];
    }
}
