<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Model;

/**
 * Turns {{widget}} directives that sit in Page Builder "text" elements into one "CMS Widget" element each.
 *
 * Only text elements that hold nothing but widget directives (optionally wrapped in a div or p) are converted.
 * Text elements that mix directives with other content, and directives outside of any Page Builder element, are
 * left untouched and counted as skipped.
 *
 * With $splitText, a text element that mixes them is split: a paragraph (or div) that holds nothing but directives
 * becomes widget elements, blank paragraphs between them are dropped, and other content stays in text elements of its
 * own, in the same order.
 *
 * A text element holds HTML that is rendered as it is stored. A widget element holds the directive as the text of its
 * div: Page Builder writes it HTML-encoded once more, and mage-os/module-page-builder-widget decodes that layer before
 * the directive is rendered. So the directive is encoded here, or its values would lose their own escaping
 * (`5&quot; pipe` would become `5" pipe` and end the value).
 */
class ContentConverter
{
    private const DIRECTIVE = '\{\{widget\s(?:(?!\}\}).)*\}\}';

    private const WIDGET_ELEMENT = '<div data-content-type="widget" data-appearance="default" data-element="main">%s</div>';

    private const TEXT_ELEMENT_START = '<div data-content-type="text" data-appearance="default" data-element="main">';

    private const VOID_TAGS = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'
    ];

    private const BLANK = '(?:\s|&nbsp;|\x{a0}|<br\s*/?>)*';

    /**
     * @param string $content
     * @param bool $splitText Also split text elements that hold more than directives
     */
    public function convert(string $content, bool $splitText = false): ConversionResult
    {
        if (!str_contains($content, '{{widget')) {
            return new ConversionResult($content, 0, 0);
        }

        $directives = '((?:' . self::DIRECTIVE . '\s*)+)';
        $pattern = '~<div data-content-type="text" data-appearance="default" data-element="main">\s*'
            . '(?|<div>\s*' . $directives . '</div>|<p>\s*' . $directives . '</p>|' . $directives . ')'
            . '\s*</div>~s';

        $converted = 0;
        $result = preg_replace_callback(
            $pattern,
            function (array $match) use (&$converted): string {
                preg_match_all('~' . self::DIRECTIVE . '~s', $match[1], $found);
                $elements = array_map(
                    fn (string $directive): string => sprintf(self::WIDGET_ELEMENT, $this->encode($directive)),
                    $found[0]
                );
                $converted += count($elements);

                return implode("\n", $elements);
            },
            $content
        );

        if ($result === null) {
            // PCRE failure (e.g. backtrack limit on huge content): change nothing
            return new ConversionResult($content, 0, substr_count($content, '{{widget'));
        }

        if ($splitText) {
            $result = $this->splitTextElements($result, $converted);
        }

        $inWidgetElements = (int) preg_match_all(
            '~<div data-content-type="widget"[^>]*>\s*\{\{widget\s~s',
            $result
        );
        $skipped = max(0, substr_count($result, '{{widget') - $inWidgetElements);

        return new ConversionResult($result, $converted, $skipped);
    }

    /**
     * Splits the text elements that hold directives next to other content
     */
    private function splitTextElements(string $content, int &$converted): string
    {
        // directives may contain markup in their values: keep them out of the tag parsing
        $directives = [];
        $html = preg_replace_callback(
            '~' . self::DIRECTIVE . '~s',
            static function (array $match) use (&$directives): string {
                $directives[] = $match[0];

                return "\0" . (count($directives) - 1) . "\0";
            },
            $content
        );
        if ($html === null || str_contains($content, "\0")) {
            return $content;
        }

        $offset = 0;
        while (($start = strpos($html, self::TEXT_ELEMENT_START, $offset)) !== false) {
            $bodyStart = $start + strlen(self::TEXT_ELEMENT_START);
            $offset = $bodyStart;
            $nodes = $this->parseNodes($html, $bodyStart);
            if ($nodes === null) {
                continue; // tags that don't match: leave the element alone
            }
            $elements = $this->splitNodes($nodes, $directives, $html, $converted);
            if ($elements === null) {
                continue;
            }
            $length = $bodyStart + strlen(implode('', $nodes)) + strlen('</div>') - $start;
            $html = substr_replace($html, $elements, $start, $length);
            $offset = $start + strlen($elements);
        }

        return (string) preg_replace_callback(
            '~\x00(\d+)\x00~',
            static fn (array $match): string => $directives[(int) $match[1]],
            $html
        );
    }

    /**
     * The top-level nodes (elements with all they contain, and the text between them) up to the closing tag of the
     * div whose content starts at the offset; null when the tags don't match
     *
     * @return string[]|null
     */
    private function parseNodes(string $html, int $offset): ?array
    {
        $nodes = [];
        $open = [];
        $nodeStart = $offset;
        $token = '~<!--.*?-->|<(script|style)\b.*?</\1\s*>|<(/?)([a-z][a-z0-9:-]*)(?:"[^"]*"|\'[^\']*\'|[^"\'>])*>~is';
        while (preg_match($token, $html, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset) === 1) {
            [$tag, $position] = $match[0];
            $offset = $position + strlen($tag);
            $name = strtolower((string) $match[3][0]);
            $closing = $match[2][0] === '/';
            if ($closing && !$open) {
                if ($name !== 'div') {
                    return null;
                }
                $nodes[] = substr($html, $nodeStart, $position - $nodeStart);

                return array_values(array_filter($nodes, static fn (string $node): bool => $node !== ''));
            }
            if (!$open) {
                $nodes[] = substr($html, $nodeStart, $position - $nodeStart);
                $nodeStart = $position;
            }
            if ($closing) {
                if (array_pop($open) !== $name) {
                    return null;
                }
            } elseif ($name !== '' && !in_array($name, self::VOID_TAGS, true) && !str_ends_with($tag, '/>')) {
                $open[] = $name;
            }
            if (!$open) {
                $nodes[] = substr($html, $nodeStart, $offset - $nodeStart);
                $nodeStart = $offset;
            }
        }

        return null;
    }

    /**
     * The elements that replace a text element with these nodes; null when no node holds only directives
     *
     * @param string[] $nodes
     * @param string[] $directives
     * @param string $html the whole content, to look for styles and links that use an ID
     * @param int $converted
     */
    private function splitNodes(array $nodes, array $directives, string $html, int &$converted): ?string
    {
        // only plain wrappers: other attributes may style the widget. An ID that Page Builder generated (for a style
        // that is gone) is fine when nothing in the content uses it.
        $widgets = '~^<(p|div)(?: id="(?<id>[A-Z0-9]{7})")?>' . self::BLANK . '(?:\x00\d+\x00' . self::BLANK . ')+</\1>$~u';
        $elements = [];
        $text = '';
        $found = 0;
        foreach ($nodes as $node) {
            if (preg_match($widgets, $node, $match) !== 1
                || (($match['id'] ?? '') !== '' && str_contains($html, '#' . $match['id']))
            ) {
                $text .= $node;
                continue;
            }
            $elements[] = $this->textElement($text);
            $text = '';
            preg_match_all('~\x00(\d+)\x00~', $node, $matches);
            foreach ($matches[1] as $index) {
                $elements[] = sprintf(self::WIDGET_ELEMENT, $this->encode($directives[(int) $index]));
                $found++;
            }
        }
        if ($found === 0) {
            return null;
        }
        $elements[] = $this->textElement($text);
        $converted += $found;

        return implode("\n", array_filter($elements, static fn (string $element): bool => $element !== ''));
    }

    /**
     * A text element with the content, or nothing when it is only blank paragraphs
     */
    private function textElement(string $html): string
    {
        $blank = '~^(?:' . self::BLANK . '|<(p|div)>' . self::BLANK . '</\1>)*$~u';

        return preg_match($blank, $html) === 1 ? '' : self::TEXT_ELEMENT_START . trim($html) . '</div>';
    }

    /**
     * Encodes the directive as the browser serializes a text node, which is how Page Builder stores it
     */
    private function encode(string $directive): string
    {
        return str_replace(['&', '<', '>', "\u{a0}"], ['&amp;', '&lt;', '&gt;', '&nbsp;'], $directive);
    }
}
