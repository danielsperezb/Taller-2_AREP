<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class FingerprintGenerator
{
    /**
     * @param array<string,mixed> $features
     * @param array<string,mixed> $message
     * @return array<string,string>
     */
    public function generate(array $features, array $message = []): array
    {
        $headerFp = $this->hash(implode('|', $features['header_names'] ?? []) . '#' . json_encode($features['x_categorical'] ?? []) . '#' . ($features['content_type_structure'] ?? ''));
        $htmlFp = $this->hash(($features['dom_structural'] ?? '') . '#' . ($features['hierarchy'] ?? '') . '#' . ($features['html_length_bucket'] ?? '') . '#' . implode(',', $features['class_names'] ?? []));
        $textFp = $this->hash(($features['text_template'] ?? '') . '#' . ($features['subject_normalized'] ?? '') . '#' . ($features['otp_context_normalized'] ?? ''));
        $urlFp = $this->hash(implode('|', $features['url_structures'] ?? []) . '#' . implode('|', $features['url_param_names'] ?? []) . '#' . json_encode($features['url_param_categorical'] ?? []));
        $mimeFp = $this->hash(($features['mime_tree'] ?? '') . '#' . ($features['part_count'] ?? 0) . '#' . implode(',', $features['encodings'] ?? []) . '#' . implode(',', $features['boundaries_norm'] ?? []));

        $combined = $this->hash(
            ($features['subject_normalized'] ?? '') . '#'
            . ($features['src_template'] ?? '') . '#'
            . $htmlFp . '#'
            . $textFp . '#'
            . $mimeFp
        );

        return [
            'header_fingerprint' => $headerFp,
            'html_structure_fingerprint' => $htmlFp,
            'text_template_fingerprint' => $textFp,
            'url_structure_fingerprint' => $urlFp,
            'mime_fingerprint' => $mimeFp,
            'combined_fingerprint' => $combined,
        ];
    }

    public function hash(string $content): string
    {
        return hash('sha256', $content);
    }
}
