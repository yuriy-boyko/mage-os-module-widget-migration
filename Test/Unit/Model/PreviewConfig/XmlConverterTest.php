<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Test\Unit\Model\PreviewConfig;

use MageOS\WidgetMigration\Model\PreviewConfig\ConversionException;
use MageOS\WidgetMigration\Model\PreviewConfig\XmlConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class XmlConverterTest extends TestCase
{
    private const HEAD = '<widgets xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"' . "\n"
        . '         xsi:noNamespaceSchemaLocation="urn:magento:module:%s:etc/widget.xsd">' . "\n";

    private XmlConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new XmlConverter();
    }

    private function file(string $body, string $schema = 'MageOS_PageBuilderWidget'): string
    {
        return "<?xml version=\"1.0\"?>\n" . sprintf(self::HEAD, $schema) . $body . "</widgets>\n";
    }

    public function testAllOptionsMoveIntoTheParameterAndNothingElseChanges(): void
    {
        $before = $this->file(<<<'XML'
    <!-- <previewCss>in a comment</previewCss> -->
    <widget id="slider"
            class="V\M\Block\Slider">
        <label translate="true">Slider</label>
        <parameters>
            <parameter name="title"   xsi:type="text" visible="true">
                <label>Title</label>
            </parameter>
        </parameters>
        <previewTemplates>
            <!-- first slide only -->
            <previewTemplate name="V_M::slider.phtml" xsi:type="string">V_M::preview/slider.phtml</previewTemplate>
            <previewTemplate name="V_M::grid.phtml" xsi:type="string">
                V_M::preview/grid.phtml
            </previewTemplate>
        </previewTemplates>
        <previewCss>V_M::css/a.css</previewCss>
        <previewJs>V_M/js/a</previewJs>
        <previewBlock>V\M\Block\Preview</previewBlock>
        <previewBlockArguments>
            <argument name="count" xsi:type="string">a &amp; b</argument>
            <argument name="viewModel" xsi:type="object">V\M\ViewModel\Preview</argument>
        </previewBlockArguments>
        <containers>
            <container name="content"><template name="default" value="default"/></container>
        </containers>
    </widget>

XML);
        $after = $this->file(<<<'XML'
    <!-- <previewCss>in a comment</previewCss> -->
    <widget id="slider"
            class="V\M\Block\Slider">
        <label translate="true">Slider</label>
        <parameters>
            <parameter name="title"   xsi:type="text" visible="true">
                <label>Title</label>
            </parameter>
            <!-- first slide only -->
            <parameter name="pagebuilder_preview" xsi:type="block" visible="false">
                <block class="MageOS\PageBuilderWidget\Block\Adminhtml\Widget\PreviewOptions">
                    <data>
                        <item name="templates" xsi:type="array">
                            <item name="V_M::slider.phtml" xsi:type="string">V_M::preview/slider.phtml</item>
                            <item name="V_M::grid.phtml" xsi:type="string">V_M::preview/grid.phtml</item>
                        </item>
                        <item name="block" xsi:type="string">V\M\Block\Preview</item>
                        <item name="arguments" xsi:type="array">
                            <item name="count" xsi:type="string">a &amp; b</item>
                        </item>
                        <item name="objects" xsi:type="array">
                            <item name="viewModel" xsi:type="string">V\M\ViewModel\Preview</item>
                        </item>
                        <item name="css" xsi:type="string">V_M::css/a.css</item>
                        <item name="js" xsi:type="string">V_M/js/a</item>
                    </data>
                </block>
            </parameter>
        </parameters>
        <containers>
            <container name="content"><template name="default" value="default"/></container>
        </containers>
    </widget>

XML, 'Magento_Widget');

        $result = $this->converter->convert($before);
        $this->assertSame($after, $result?->content);
        $this->assertSame(['slider'], array_keys($result->options));
        $this->assertNull($this->converter->convert($after), 'a second run changes nothing');
    }

    public function testWidgetWithoutParametersGetsThem(): void
    {
        $options = <<<'XML'
        <parameters>
            <parameter name="pagebuilder_preview" xsi:type="block" visible="false">
                <block class="MageOS\PageBuilderWidget\Block\Adminhtml\Widget\PreviewOptions">
                    <data>
                        <item name="css" xsi:type="string">V_M::a.css</item>
                    </data>
                </block>
            </parameter>
        </parameters>
XML;
        foreach (['', "        <parameters/>\n"] as $empty) {
            $before = $this->file(
                "    <widget id=\"w\">\n$empty        <previewCss>V_M::a.css</previewCss>\n    </widget>\n"
            );
            $this->assertSame(
                $this->file("    <widget id=\"w\">\n" . $options . "\n    </widget>\n", 'Magento_Widget'),
                $this->converter->convert($before)?->content
            );
        }
    }

    public function testSingleLineFileAndWindowsLineEndings(): void
    {
        $line = '<widgets xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><widget id="w"><parameters>'
            . '<parameter name="a" xsi:type="text"/></parameters><previewJs>V_M::a.js</previewJs></widget></widgets>';
        $content = (string) $this->converter->convert($line)?->content;
        $this->assertStringNotContainsString('previewJs', $content);
        $this->assertSame(2, simplexml_load_string($content)->widget->parameters->parameter->count());

        $windows = str_replace("\n", "\r\n", $this->file(
            "    <widget id=\"w\">\n        <previewCss>V_M::a.css</previewCss>\n    </widget>\n"
        ));
        $content = (string) $this->converter->convert($windows)?->content;
        $this->assertSame(substr_count($content, "\n"), substr_count($content, "\r\n"));
    }

    public function testReferencesToFilesRemovedIn20AreLeftOut(): void
    {
        $result = $this->converter->convert($this->file(<<<'XML'
    <widget id="products_list">
        <previewTemplates>
            <previewTemplate name="a.phtml" xsi:type="string">MageOS_PageBuilderWidget::widget-preview/a.phtml</previewTemplate>
        </previewTemplates>
        <previewBlock>MageOS\PageBuilderWidget\Block\Adminhtml\Widget\Preview\ProductsList</previewBlock>
        <previewCss>MageOS_PageBuilderWidget::css/widget/preview/products_list_and_grid.css</previewCss>
        <previewBlockArguments>
            <argument name="viewModel" xsi:type="object">MageOS\PageBuilderWidget\ViewModel\Adminhtml\Widget\Preview\ProductImagePreview</argument>
        </previewBlockArguments>
    </widget>

XML));
        $this->assertSame(
            $this->file("    <widget id=\"products_list\">\n    </widget>\n", 'Magento_Widget'),
            $result?->content
        );
        $this->assertCount(4, $result->dropped);
        $this->assertSame([], $result->options);
    }

    public function testFileWithoutOldSyntaxIsNotTouched(): void
    {
        $this->assertNull($this->converter->convert($this->file("    <widget id=\"w\"/>\n", 'Magento_Widget')));
        $this->assertNull($this->converter->convert(
            $this->file("    <!-- <previewCss>x</previewCss> -->\n", 'Magento_Widget')
        ));
    }

    #[DataProvider('manualProvider')]
    public function testWhatCannotBeConvertedIsRefused(string $body, string $message): void
    {
        $this->expectException(ConversionException::class);
        $this->expectExceptionMessage($message);
        $this->converter->convert($this->file($body));
    }

    public static function manualProvider(): array
    {
        return [
            'both syntaxes' => [
                '<widget id="w"><parameters><parameter name="pagebuilder_preview" xsi:type="block"/></parameters>'
                . '<previewCss>a</previewCss></widget>',
                'merge them by hand',
            ],
            'argument type' => [
                '<widget id="w"><previewBlockArguments><argument name="a" xsi:type="array">x</argument>'
                . '</previewBlockArguments></widget>',
                'unsupported type "array"',
            ],
            'broken XML' => ['<widget id="w"><previewCss>a</widget>', 'not valid XML'],
        ];
    }
}
