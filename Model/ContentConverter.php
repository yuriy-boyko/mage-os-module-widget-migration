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
 * A text element holds HTML that is rendered as it is stored. A widget element holds the directive as the text of its
 * div: Page Builder writes it HTML-encoded once more, and mage-os/module-page-builder-widget decodes that layer before
 * the directive is rendered. So the directive is encoded here, or its values would lose their own escaping
 * (`5&quot; pipe` would become `5" pipe` and end the value).
 */
class ContentConverter
{
    private const DIRECTIVE = '\{\{widget\s(?:(?!\}\}).)*\}\}';

    private const WIDGET_ELEMENT = '<div data-content-type="widget" data-appearance="default" data-element="main">%s</div>';

    public function convert(string $content): ConversionResult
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

        $inWidgetElements = (int) preg_match_all(
            '~<div data-content-type="widget"[^>]*>\s*\{\{widget\s~s',
            $result
        );
        $skipped = max(0, substr_count($result, '{{widget') - $inWidgetElements);

        return new ConversionResult($result, $converted, $skipped);
    }

    /**
     * Encodes the directive as the browser serializes a text node, which is how Page Builder stores it
     */
    private function encode(string $directive): string
    {
        return str_replace(['&', '<', '>', "\u{a0}"], ['&amp;', '&lt;', '&gt;', '&nbsp;'], $directive);
    }
}
