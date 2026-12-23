<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Test\Unit\Model\PreviewConfig;

use MageOS\WidgetMigration\Model\PreviewConfig\AssetChecker;
use MageOS\WidgetMigration\Model\PreviewConfig\Migrator;
use MageOS\WidgetMigration\Model\PreviewConfig\XmlConverter;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Component\ComponentRegistrarInterface;
use Magento\Widget\Model\Config\SchemaLocator;
use PHPUnit\Framework\TestCase;

class MigratorTest extends TestCase
{
    private const XML = '<widgets xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><widget id="w">'
        . '<previewTemplates><previewTemplate name="a" xsi:type="string">V_App::p.phtml</previewTemplate>'
        . '</previewTemplates></widget></widgets>';

    private string $root;
    private Migrator $migrator;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/' . uniqid('widget-migration-', true);
        $paths = [];
        foreach (['V_App' => 'app/code/V/App', 'V_Vendor' => 'vendor/v/module', 'V_None' => 'app/code/V/None'] as $name => $path) {
            $paths[$name] = $this->root . '/' . $path;
            mkdir($paths[$name] . '/etc', 0777, true);
        }
        file_put_contents($paths['V_App'] . '/etc/widget.xml', self::XML);
        file_put_contents($paths['V_Vendor'] . '/etc/widget.xml', self::XML);
        mkdir($paths['V_App'] . '/view/adminhtml/templates', 0777, true);
        file_put_contents($paths['V_App'] . '/view/adminhtml/templates/p.phtml', '');

        $registrar = $this->createStub(ComponentRegistrarInterface::class);
        $registrar->method('getPaths')->willReturnCallback(
            static fn (string $type): array => $type === ComponentRegistrar::MODULE ? $paths : []
        );
        $registrar->method('getPath')->willReturnCallback(
            static fn (string $type, string $name): ?string => $paths[$name] ?? null
        );
        $directoryList = $this->createStub(DirectoryList::class);
        $directoryList->method('getRoot')->willReturn($this->root);
        $schema = $this->root . '/any.xsd';
        file_put_contents($schema, '<xs:schema xmlns:xs="http://www.w3.org/2001/XMLSchema"><xs:element name="widgets">'
            . '<xs:complexType><xs:sequence><xs:any processContents="skip"/></xs:sequence></xs:complexType></xs:element></xs:schema>');
        $schemaLocator = $this->createStub(SchemaLocator::class);
        $schemaLocator->method('getPerFileSchema')->willReturn($schema);

        $this->migrator = new Migrator(
            $registrar,
            $directoryList,
            new XmlConverter(),
            new AssetChecker($registrar),
            $schemaLocator
        );
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    private function read(string $path): string
    {
        return (string) file_get_contents($this->root . '/' . $path . '/etc/widget.xml');
    }

    public function testDryRunWritesNothingAndNamesAdminFiles(): void
    {
        $report = $this->migrator->migrate([], false);

        $this->assertSame(['V_App', 'V_Vendor'], array_column($report, 'component'));
        $this->assertSame('app/code/V/App/etc/widget.xml', $report[0]['file']);
        $this->assertStringContainsString('Move view/adminhtml/templates/p.phtml', $report[0]['notes'][0]);
        $this->assertSame(self::XML, $this->read('app/code/V/App'));
    }

    public function testApplyWritesAppCodeButNeverVendor(): void
    {
        $report = $this->migrator->migrate([], true);

        $this->assertSame([Migrator::STATUS_CHANGED, Migrator::STATUS_VENDOR], array_column($report, 'status'));
        $this->assertStringContainsString('pagebuilder_preview', $this->read('app/code/V/App'));
        $this->assertSame(self::XML, $this->read('vendor/v/module'));
        $this->assertSame(['V_Vendor'], array_column($this->migrator->migrate([], true), 'component'));
    }

    public function testModuleFilterAndUnknownModules(): void
    {
        $this->assertSame(['V_Vendor'], array_column($this->migrator->migrate(['V_Vendor'], false), 'component'));
        $this->assertSame(['V_Typo'], $this->migrator->getUnknown(['V_App', 'V_Typo']));
    }

    public function testBrokenFileIsReportedAndTheOthersContinue(): void
    {
        file_put_contents($this->root . '/app/code/V/App/etc/widget.xml', '<widgets><previewCss></widgets>');
        $report = $this->migrator->migrate([], true);
        $this->assertSame([Migrator::STATUS_ERROR, Migrator::STATUS_VENDOR], array_column($report, 'status'));
    }

    public function testNewSyntaxNeedsPageBuilderWidget20(): void
    {
        $this->assertFalse($this->migrator->isNewSyntaxSupported());
    }
}
