<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Test\Unit\Model;

use MageOS\WidgetMigration\Model\ContentConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ContentConverterTest extends TestCase
{
    private const W1 = '{{widget type="Vendor\\Module\\Block\\One" template="a.phtml" value="x{y}"}}';
    private const W2 = '{{widget type="Vendor\\Module\\Block\\Two" rows="[^[`a`:`b`^]"}}';
    private const TEXT = '<div data-content-type="text" data-appearance="default" data-element="main">';
    private const ELEMENT = '<div data-content-type="widget" data-appearance="default" data-element="main">';

    private ContentConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new ContentConverter();
    }

    public function testContentWithoutWidgetsIsUntouched(): void
    {
        $result = $this->converter->convert('<div data-content-type="html">hello</div>');
        $this->assertFalse($result->isChanged());
        $this->assertSame(0, $result->skipped);
    }

    public function testSingleWidgetInDivWrapper(): void
    {
        $result = $this->converter->convert('<div data-content-type="row">' . self::TEXT . '<div>' . self::W1 . '</div></div></div>');
        $this->assertSame(
            '<div data-content-type="row">' . self::ELEMENT . self::W1 . '</div></div>',
            $result->content
        );
        $this->assertSame(1, $result->converted);
        $this->assertSame(0, $result->skipped);
    }

    public function testSeveralWidgetsAreSplitIntoOneElementEach(): void
    {
        $result = $this->converter->convert(self::TEXT . '<div>' . self::W1 . self::W2 . '</div></div>');
        $this->assertSame(self::ELEMENT . self::W1 . "</div>\n" . self::ELEMENT . self::W2 . '</div>', $result->content);
        $this->assertSame(2, $result->converted);
    }

    public function testParagraphAndBareWrappersAndWhitespace(): void
    {
        $this->assertSame(1, $this->converter->convert(self::TEXT . '<p>' . self::W1 . '</p></div>')->converted);
        $this->assertSame(1, $this->converter->convert(self::TEXT . "\n  " . self::W1 . "\n</div>")->converted);
        $this->assertSame(2, $this->converter->convert(self::TEXT . "<div>\n" . self::W1 . "\n" . self::W2 . "\n</div>\n</div>")->converted);
    }

    public function testMixedContentIsSkipped(): void
    {
        $content = self::TEXT . '<div>Intro text ' . self::W1 . '</div></div>';
        $result = $this->converter->convert($content);
        $this->assertSame($content, $result->content);
        $this->assertSame(0, $result->converted);
        $this->assertSame(1, $result->skipped);
    }

    public function testStyledTextElementIsSkipped(): void
    {
        $content = '<div data-content-type="text" data-appearance="default" data-element="main" data-pb-style="X1">'
            . '<div>' . self::W1 . '</div></div>';
        $result = $this->converter->convert($content);
        $this->assertFalse($result->isChanged());
        $this->assertSame(1, $result->skipped);
    }

    public function testExistingWidgetElementsAreNotCountedAsSkipped(): void
    {
        $content = self::ELEMENT . self::W1 . '</div>';
        $result = $this->converter->convert($content);
        $this->assertSame($content, $result->content);
        $this->assertSame(0, $result->skipped);
    }

    public function testConversionIsIdempotent(): void
    {
        $once = $this->converter->convert(self::TEXT . '<div>' . self::W1 . self::W2 . '</div></div>');
        $twice = $this->converter->convert($once->content);
        $this->assertSame($once->content, $twice->content);
        $this->assertFalse($twice->isChanged());
    }

    public function testDirectiveIsEncodedAsPageBuilderStoresIt(): void
    {
        $directive = '{{widget type="A" title="5&quot; pipe" text="&lt;b&gt; Tom &amp; Jerry" raw="a > b"}}';
        $result = $this->converter->convert(self::TEXT . '<p>' . $directive . '</p></div>');

        $this->assertSame(
            self::ELEMENT . '{{widget type="A" title="5&amp;quot; pipe" text="&amp;lt;b&amp;gt; Tom &amp;amp; Jerry"'
            . ' raw="a &gt; b"}}</div>',
            $result->content
        );
        // decoding that one layer, as the storefront does, gives the original directive
        $this->assertStringContainsString($directive, htmlspecialchars_decode($result->content, ENT_QUOTES | ENT_HTML5));
        $this->assertFalse($this->converter->convert($result->content)->isChanged());
    }

    public function testSplitTextMakesElementsOfParagraphsAndDropsBlankOnes(): void
    {
        $content = '<div data-content-type="row">' . self::TEXT . '<p>' . self::W1 . "</p>\r\n<p>&nbsp;</p>\r\n<p>\u{a0}<br></p>"
            . "\r\n<p>" . self::W2 . "</p>\r\n<p>&nbsp;</p></div></div>";
        $this->assertFalse($this->converter->convert($content)->isChanged(), 'only with the option');

        $result = $this->converter->convert($content, true);
        $this->assertSame(
            '<div data-content-type="row">' . self::ELEMENT . self::W1 . "</div>\n" . self::ELEMENT . self::W2 . '</div></div>',
            $result->content
        );
        $this->assertSame(2, $result->converted);
        $this->assertSame(0, $result->skipped);
        $this->assertFalse($this->converter->convert($result->content, true)->isChanged());
    }

    public function testSplitTextKeepsOtherContentInOrder(): void
    {
        $intro = '<h2>Title</h2><p>&nbsp;</p><div class="a"><div>Nested<br><img src="a.jpg"></div></div>';
        $result = $this->converter->convert(
            self::TEXT . $intro . '<p>' . self::W1 . '</p><p>Outro</p></div><div data-content-type="html">x</div>',
            true
        );
        $this->assertSame(
            self::TEXT . $intro . "</div>\n" . self::ELEMENT . self::W1 . "</div>\n" . self::TEXT . '<p>Outro</p></div>'
            . '<div data-content-type="html">x</div>',
            $result->content
        );
        $this->assertSame(1, $result->converted);
    }

    public function testSplitTextEncodesDirectivesAndIgnoresMarkupInTheirValues(): void
    {
        $result = $this->converter->convert(
            self::TEXT . '<p>{{widget type="A" text="&lt;b&gt;" raw="</p></div>"}}</p><p>Text</p></div>',
            true
        );
        $this->assertSame(
            self::ELEMENT . '{{widget type="A" text="&amp;lt;b&amp;gt;" raw="&lt;/p&gt;&lt;/div&gt;"}}</div>' . "\n"
            . self::TEXT . '<p>Text</p></div>',
            $result->content
        );
    }

    #[DataProvider('notSplitProvider')]
    public function testSplitTextLeavesAlone(string $body): void
    {
        $content = self::TEXT . $body . '</div>';
        $result = $this->converter->convert($content, true);
        $this->assertSame($content, $result->content);
        $this->assertSame(0, $result->converted);
        $this->assertSame(1, $result->skipped);
    }

    public static function notSplitProvider(): array
    {
        return [
            'text in the same paragraph' => ['<p>Intro ' . self::W1 . '</p>'],
            'nested in other markup' => ['<div class="x"><h1>T</h1><p>' . self::W1 . '</p></div>'],
            'wrapper with a style' => ['<p style="text-align: center">' . self::W1 . '</p><p>&nbsp;</p>'],
            'wrapper with an ID of its own' => ['<p id="offers">' . self::W1 . '</p>'],
            'generated ID used by a style' => ['<style>#html-body #OHF9WDP{color:red}</style><p id="OHF9WDP">' . self::W1 . '</p>'],
            'no wrapper' => ['Text ' . self::W1],
            'tags that do not match' => ['<p>' . self::W1 . '</p><p><b>x</p></b>'],
        ];
    }

    public function testSplitTextDropsAGeneratedIdThatNothingUses(): void
    {
        $result = $this->converter->convert(self::TEXT . '<p id="OHF9WDP">' . self::W1 . '</p></div>', true);
        $this->assertSame(self::ELEMENT . self::W1 . '</div>', $result->content);
    }

    public function testSplitTextLeavesStyledElementsAlone(): void
    {
        $content = '<div data-content-type="text" data-appearance="default" data-element="main" data-pb-style="X1">'
            . '<p>' . self::W1 . '</p><p>&nbsp;</p></div>';
        $this->assertSame($content, $this->converter->convert($content, true)->content);
    }
}
