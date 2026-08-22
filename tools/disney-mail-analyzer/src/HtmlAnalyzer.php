<?php

declare(strict_types=1);

namespace DisneyMailAnalyzer;

final class HtmlAnalyzer
{
    /**
     * @return array<string,mixed>
     */
    public function analyze(string $html): array
    {
        $result = [
            'html' => $html,
            'text_derived' => $this->htmlToText($html),
            'tag_names' => [],
            'tag_frequency' => [],
            'ids' => [],
            'classes' => [],
            'data_attrs' => [],
            'comments' => [],
            'inline_styles' => [],
            'style_blocks' => [],
            'font_names' => [],
            'assets' => [],
            'meta' => [],
            'hidden_inputs' => [],
            'dom_fingerprint_source' => '',
            'hierarchy_fingerprint_source' => '',
            'approx_length_bucket' => $this->lengthBucket(strlen($html)),
        ];

        if ($html === '') {
            return $result;
        }

        if (preg_match_all('/<!--(.*?)-->/s', $html, $cm)) {
            $result['comments'] = array_map('trim', $cm[1]);
        }

        if (preg_match_all('/<style\b[^>]*>(.*?)<\/style>/is', $html, $sm)) {
            $result['style_blocks'] = $sm[1];
            foreach ($sm[1] as $css) {
                $result['font_names'] = array_merge($result['font_names'], $this->extractFonts($css));
            }
        }

        if (preg_match_all('/style\s*=\s*("|\')(.*?)\1/is', $html, $im)) {
            $result['inline_styles'] = $im[2];
            foreach ($im[2] as $css) {
                $result['font_names'] = array_merge($result['font_names'], $this->extractFonts($css));
            }
        }

        if (preg_match_all('/<([a-zA-Z0-9]+)(\s[^>]*)?>/s', $html, $tm)) {
            foreach ($tm[1] as $i => $tag) {
                $tag = strtolower($tag);
                $result['tag_names'][] = $tag;
                $result['tag_frequency'][$tag] = ($result['tag_frequency'][$tag] ?? 0) + 1;
                $attrs = $tm[2][$i] ?? '';
                if (preg_match('/\bid\s*=\s*("|\')(.*?)\1/i', $attrs, $m)) {
                    $result['ids'][] = $m[2];
                }
                if (preg_match('/\bclass\s*=\s*("|\')(.*?)\1/i', $attrs, $m)) {
                    foreach (preg_split('/\s+/', trim($m[2])) ?: [] as $cls) {
                        if ($cls !== '') {
                            $result['classes'][] = $cls;
                        }
                    }
                }
                if (preg_match_all('/\b(data-[a-z0-9_-]+)\s*=\s*("|\')(.*?)\2/i', $attrs, $dm, PREG_SET_ORDER)) {
                    foreach ($dm as $d) {
                        $result['data_attrs'][] = $d[1];
                    }
                }
                foreach (['src', 'href', 'action'] as $attr) {
                    if (preg_match('/\b' . $attr . '\s*=\s*("|\')(.*?)\1/i', $attrs, $m)) {
                        $result['assets'][] = ['attr' => $attr, 'value' => $m[2]];
                    }
                }
                if ($tag === 'meta') {
                    $name = null;
                    $content = null;
                    if (preg_match('/\b(?:name|property)\s*=\s*("|\')(.*?)\1/i', $attrs, $m)) {
                        $name = $m[2];
                    }
                    if (preg_match('/\bcontent\s*=\s*("|\')(.*?)\1/i', $attrs, $m)) {
                        $content = $m[2];
                    }
                    $result['meta'][] = ['name' => $name, 'content' => $content];
                }
                if ($tag === 'input' && preg_match('/\btype\s*=\s*("|\')hidden\1/i', $attrs)) {
                    $name = null;
                    $value = null;
                    if (preg_match('/\bname\s*=\s*("|\')(.*?)\1/i', $attrs, $m)) {
                        $name = $m[2];
                    }
                    if (preg_match('/\bvalue\s*=\s*("|\')(.*?)\1/i', $attrs, $m)) {
                        $value = $m[2];
                    }
                    $result['hidden_inputs'][] = ['name' => $name, 'value' => $value];
                }
            }
        }

        $result['tag_names'] = array_values(array_unique($result['tag_names']));
        $result['ids'] = array_values(array_unique($result['ids']));
        $result['classes'] = array_values(array_unique($result['classes']));
        $result['data_attrs'] = array_values(array_unique($result['data_attrs']));
        $result['font_names'] = array_values(array_unique($result['font_names']));

        // Structural fingerprint source: tag sequence + classes/ids names (not values of dynamic content)
        $result['dom_fingerprint_source'] = implode('>', $result['tag_names']) . '|' . implode(',', $result['classes']) . '|' . implode(',', $result['ids']);
        $result['hierarchy_fingerprint_source'] = $this->hierarchySketch($html);

        return $result;
    }

    public function htmlToText(string $html): string
    {
        $text = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', $html) ?? $html;
        $text = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', $text) ?? $text;
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text;
        $text = preg_replace('/<\/p>/i', "\n", $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        return trim($text);
    }

    /** @return list<string> */
    private function extractFonts(string $css): array
    {
        $fonts = [];
        if (preg_match_all('/font-family\s*:\s*([^;}{]+)/i', $css, $m)) {
            foreach ($m[1] as $family) {
                foreach (explode(',', $family) as $f) {
                    $f = trim($f, " \t\"'");
                    if ($f !== '') {
                        $fonts[] = $f;
                    }
                }
            }
        }
        return $fonts;
    }

    private function lengthBucket(int $len): string
    {
        if ($len < 1000) {
            return 'lt_1k';
        }
        if ($len < 5000) {
            return '1k_5k';
        }
        if ($len < 20000) {
            return '5k_20k';
        }
        if ($len < 50000) {
            return '20k_50k';
        }
        return 'gte_50k';
    }

    private function hierarchySketch(string $html): string
    {
        $sketch = [];
        if (preg_match_all('/<\/?(table|tr|td|div|span|p|a|img|center)\b/i', $html, $m)) {
            foreach ($m[0] as $t) {
                $sketch[] = strtolower($t);
            }
        }
        // Cap length for fingerprint stability
        if (count($sketch) > 200) {
            $sketch = array_slice($sketch, 0, 200);
        }
        return implode(',', $sketch);
    }
}
