<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Model\PreviewConfig;

use DOMDocument;

/**
 * Moves the preview options of a widget.xml from the elements of mage-os/module-page-builder-widget 1.x
 * (previewTemplates, previewBlock, previewBlockArguments, previewCss, previewJs) to the hidden "pagebuilder_preview"
 * parameter of 2.0.
 *
 * The file is edited as text, not re-serialized with DOM: only the converted parts change, so a diff shows nothing
 * else. Takes and returns strings, no Magento dependencies.
 */
class XmlConverter
{
    private const LEGACY = ['previewTemplates', 'previewBlock', 'previewBlockArguments', 'previewCss', 'previewJs'];
    private const PARAMETER = 'pagebuilder_preview';
    private const BLOCK = 'MageOS\PageBuilderWidget\Block\Adminhtml\Widget\PreviewOptions';
    private const NEW_SCHEMA = 'urn:magento:module:Magento_Widget:etc/widget.xsd';
    private const OLD_SCHEMA = '~urn:magento:module:MageOS_PageBuilderWidget:etc/widget(?:_file)?\.xsd~';

    /** Files and classes of 1.x that 2.0 no longer has: those widgets are previewed with their real templates */
    private const REMOVED = '~^(?:MageOS_PageBuilderWidget::(?:widget-preview/|css/widget/preview/)'
        . '|\\\\?MageOS\\\\PageBuilderWidget\\\\(?:Block\\\\Adminhtml\\\\Widget\\\\Preview'
        . '|ViewModel\\\\Adminhtml\\\\Widget\\\\Preview)\\\\)~';

    private const TOKEN = '~<!--.*?-->|<!\[CDATA\[.*?\]\]>|<\?.*?\?>|<!DOCTYPE[^>]*>'
        . '|<(?<close>/)?(?<name>[\w:.-]+)(?<attributes>(?:\s+[\w:.-]+\s*=\s*(?:"[^"]*"|\'[^\']*\'))*)\s*(?<empty>/)?>~s';

    /**
     * @return Result|null Null when the file has nothing to convert
     * @throws ConversionException
     */
    public function convert(string $xml): ?Result
    {
        if (!preg_match('~<preview(?:Templates|Block|BlockArguments|Css|Js)\b~', $xml)
            && !preg_match(self::OLD_SCHEMA, $xml)
        ) {
            return null;
        }
        $this->assertWellFormed($xml, 'The file is not valid XML');

        $eol = str_contains($xml, "\r\n") ? "\r\n" : "\n";
        $edits = [];
        $written = [];
        $dropped = [];
        foreach ($this->parse($xml) as $root) {
            if (preg_match(self::OLD_SCHEMA, $root['attributes'])) {
                $length = $root['innerStart'] - $root['start'];
                $tag = substr($xml, $root['start'], $length);
                $edits[] = [$root['start'], $length, preg_replace(self::OLD_SCHEMA, self::NEW_SCHEMA, $tag)];
            }
            foreach ($root['children'] as $widget) {
                if ($root['name'] === 'widgets' && $widget['name'] === 'widget') {
                    $this->convertWidget($xml, $widget, $eol, $edits, $written, $dropped);
                }
            }
        }
        if (!$edits) {
            return null;
        }

        // from the end of the file to its start, so the offsets stay right
        usort($edits, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($edits as [$start, $length, $replacement]) {
            $xml = substr_replace($xml, $replacement, $start, $length);
        }
        $this->assertWellFormed($xml, 'The converted file would not be valid XML');

        return new Result($xml, $written, $dropped);
    }

    /**
     * @param array<string, mixed> $widget
     * @param array<int, array{int, int, string}> $edits
     * @param array<string, array<string, string|array<string, string>>> $written
     * @param string[] $dropped
     */
    private function convertWidget(
        string $xml,
        array $widget,
        string $eol,
        array &$edits,
        array &$written,
        array &$dropped
    ): void {
        $legacy = [];
        $parameters = null;
        foreach ($widget['children'] as $child) {
            if (in_array($child['name'], self::LEGACY, true)) {
                $legacy[] = $child;
            } elseif ($child['name'] === 'parameters') {
                $parameters = $child;
            }
        }
        if (!$legacy) {
            return;
        }
        $id = $this->attribute($widget, 'id');
        foreach ($parameters['children'] ?? [] as $parameter) {
            if ($this->attribute($parameter, 'name') === self::PARAMETER) {
                throw new ConversionException(sprintf(
                    'Widget "%s" has both the old elements and a "%s" parameter: merge them by hand',
                    $id,
                    self::PARAMETER
                ));
            }
        }

        [$options, $comments] = $this->readOptions($xml, $legacy, $id, $dropped);

        $childIndent = $this->indentBefore($xml, $legacy[0]['start']);
        $widgetIndent = $this->indentBefore($xml, $widget['start']);
        $step = str_starts_with($childIndent, $widgetIndent) && $childIndent !== $widgetIndent
            ? substr($childIndent, strlen($widgetIndent))
            : '    ';
        $hasParameters = $parameters !== null && !$parameters['selfClosing'];
        $base = $hasParameters ? $this->indentBefore($xml, $parameters['start']) : $childIndent;

        $block = '';
        foreach ($comments as $comment) {
            $block .= $base . $step . $comment . $eol;
        }
        if ($options) {
            $block .= $this->render($options, $base . $step, $step, $eol);
            $written[$id] = $options;
        }

        foreach ($legacy as $index => $node) {
            [$start, $end] = $this->wholeLines($xml, $node['start'], $node['end']);
            // a widget without parameters gets them where its first old element was
            $replacement = '';
            if ($index === 0 && $parameters === null && $options) {
                $replacement = $base . '<parameters>' . $eol . $block . $base . '</parameters>'
                    . ($end > $node['end'] ? $eol : '');
            }
            $edits[] = [$start, $end - $start, $replacement];
        }
        if ($parameters === null || !$options) {
            return;
        }
        if ($parameters['selfClosing']) {
            $edits[] = [
                $parameters['start'],
                $parameters['end'] - $parameters['start'],
                '<parameters>' . $eol . $block . $base . '</parameters>',
            ];
            return;
        }
        // before </parameters>, at the start of its line when it has a line of its own
        $lineStart = $parameters['innerEnd'] - strlen($this->indentBefore($xml, $parameters['innerEnd']));
        $ownLine = $lineStart > 0 && $xml[$lineStart - 1] === "\n";
        $edits[] = $ownLine
            ? [$lineStart, 0, $block]
            : [$parameters['innerEnd'], 0, $eol . $block . $base];
    }

    /**
     * @param array<int, array<string, mixed>> $legacy
     * @param string[] $dropped
     * @return array{array<string, string|array<string, string>>, string[]} Options and the comments found among them
     */
    private function readOptions(string $xml, array $legacy, string $id, array &$dropped): array
    {
        $options = [];
        $comments = [];
        foreach ($legacy as $node) {
            $inner = substr($xml, $node['innerStart'], $node['innerEnd'] - $node['innerStart']);
            preg_match_all('~<!--.*?-->~s', $inner, $found);
            array_push($comments, ...$found[0]);

            $entries = match ($node['name']) {
                'previewTemplates' => $this->entries($xml, $node, 'previewTemplate', $id),
                'previewBlockArguments' => $this->entries($xml, $node, 'argument', $id),
                default => [[
                    lcfirst(substr($node['name'], strlen('preview'))), null, $this->value($xml, $node, $id),
                ]],
            };
            foreach ($entries as [$option, $name, $value]) {
                if ($value === '' && $option !== 'arguments') {
                    continue;
                }
                if (preg_match(self::REMOVED, $value)) {
                    $dropped[] = sprintf('%s: %s "%s"', $id, $option, $value);
                } elseif ($name === null) {
                    $options[$option] = $value;
                } else {
                    $options[$option][$name] = $value;
                }
            }
        }

        $sorted = [];
        foreach (['templates', 'block', 'arguments', 'objects', 'css', 'js'] as $option) {
            if (isset($options[$option])) {
                $sorted[$option] = $options[$option];
            }
        }

        return [$sorted, $comments];
    }

    /**
     * @param array<string, mixed> $node
     * @return array<int, array{string, string, string}> Option, item name, value
     */
    private function entries(string $xml, array $node, string $childName, string $id): array
    {
        $entries = [];
        foreach ($node['children'] as $child) {
            $name = $this->attribute($child, 'name');
            if ($child['name'] !== $childName || $name === '') {
                throw new ConversionException(
                    sprintf('Widget "%s": unexpected content in <%s>', $id, $node['name'])
                );
            }
            $option = 'templates';
            if ($childName === 'argument') {
                $type = $this->attribute($child, 'xsi:type');
                $option = match ($type) {
                    'string' => 'arguments',
                    'object' => 'objects',
                    default => throw new ConversionException(
                        sprintf('Widget "%s": argument "%s" has the unsupported type "%s"', $id, $name, $type)
                    ),
                };
            }
            $entries[] = [$option, $name, $this->value($xml, $child, $id)];
        }

        return $entries;
    }

    /**
     * The value as it is written in the file: entities and CDATA sections are kept
     *
     * @param array<string, mixed> $node
     */
    private function value(string $xml, array $node, string $id): string
    {
        if ($node['children']) {
            throw new ConversionException(sprintf('Widget "%s": <%s> must hold a text', $id, $node['name']));
        }
        $value = substr($xml, $node['innerStart'], $node['innerEnd'] - $node['innerStart']);

        return trim((string) preg_replace('~<!--.*?-->~s', '', $value));
    }

    /**
     * @param array<string, string|array<string, string>> $options
     */
    private function render(array $options, string $indent, string $step, string $eol): string
    {
        $lines = [
            '<parameter name="' . self::PARAMETER . '" xsi:type="block" visible="false">',
            $step . '<block class="' . self::BLOCK . '">',
            $step . $step . '<data>',
        ];
        $itemIndent = str_repeat($step, 3);
        foreach ($options as $option => $value) {
            if (is_string($value)) {
                $lines[] = $itemIndent . $this->item($option, $value);
                continue;
            }
            $lines[] = $itemIndent . '<item name="' . $option . '" xsi:type="array">';
            foreach ($value as $name => $item) {
                $lines[] = $itemIndent . $step . $this->item((string) $name, $item);
            }
            $lines[] = $itemIndent . '</item>';
        }
        array_push($lines, $step . $step . '</data>', $step . '</block>', '</parameter>');

        return $indent . implode($eol . $indent, $lines) . $eol;
    }

    private function item(string $name, string $value): string
    {
        return sprintf('<item name="%s" xsi:type="string">%s</item>', $name, $value);
    }

    /**
     * An attribute as it is written in the file, safe between double quotes
     *
     * @param array<string, mixed> $node
     */
    private function attribute(array $node, string $name): string
    {
        $pattern = '~\s' . preg_quote($name, '~') . '\s*=\s*(?|"([^"]*)"|\'([^\']*)\')~';

        return preg_match($pattern, $node['attributes'], $match) ? str_replace('"', '&quot;', $match[1]) : '';
    }

    /**
     * The element tree with the byte offsets of every element. Expects well-formed XML.
     *
     * @return array<int, array<string, mixed>>
     */
    private function parse(string $xml): array
    {
        $found = preg_match_all(self::TOKEN, $xml, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        if ($found === false) {
            throw new ConversionException('The file is too large to convert');
        }
        $stack = [['children' => []]];
        foreach ($tokens as $token) {
            if ($token['name'][0] === null) {
                continue; // comment, CDATA, declaration
            }
            [$text, $start] = $token[0];
            $end = $start + strlen($text);
            if ($token['close'][0] === null) {
                $stack[] = [
                    'name' => $token['name'][0],
                    'attributes' => (string) $token['attributes'][0],
                    'start' => $start,
                    'innerStart' => $end,
                    'innerEnd' => $end,
                    'end' => $end,
                    'selfClosing' => $token['empty'][0] !== null,
                    'children' => [],
                ];
                if ($token['empty'][0] === null) {
                    continue;
                }
            } else {
                $open = count($stack) - 1;
                if ($open < 1 || $stack[$open]['name'] !== $token['name'][0]) {
                    throw new ConversionException('The structure of the file could not be read');
                }
                $stack[$open]['innerEnd'] = $start;
                $stack[$open]['end'] = $end;
            }
            $node = array_pop($stack);
            $stack[count($stack) - 1]['children'][] = $node;
        }
        if (count($stack) !== 1) {
            throw new ConversionException('The structure of the file could not be read');
        }

        return $stack[0]['children'];
    }

    /**
     * Whitespace between the start of the line and the offset ('' when something else is there)
     */
    private function indentBefore(string $xml, int $offset): string
    {
        $lineStart = strrpos(substr($xml, 0, $offset), "\n");
        $before = substr($xml, $lineStart === false ? 0 : $lineStart + 1, $offset - ($lineStart === false ? 0 : $lineStart + 1));

        return trim($before, " \t") === '' ? $before : '';
    }

    /**
     * Widens a range to whole lines when nothing else is on them
     *
     * @return array{int, int}
     */
    private function wholeLines(string $xml, int $start, int $end): array
    {
        $lineStart = $start - strlen($this->indentBefore($xml, $start));
        if (($lineStart === 0 || $xml[$lineStart - 1] === "\n") && preg_match('~\G[ \t]*\r?\n~', $xml, $match, 0, $end)) {
            return [$lineStart, $end + strlen($match[0])];
        }

        return [$start, $end];
    }

    private function assertWellFormed(string $xml, string $message): void
    {
        $previous = libxml_use_internal_errors(true);
        try {
            if ($xml === '' || !(new DOMDocument())->loadXML($xml, LIBXML_NONET)) {
                $error = libxml_get_last_error();
                throw new ConversionException($message . ($error ? ': ' . trim($error->message) : ''));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
