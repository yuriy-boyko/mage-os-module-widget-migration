<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Test\Unit\Console\Command;

use MageOS\WidgetMigration\Console\Command\MigratePreviewConfigCommand;
use MageOS\WidgetMigration\Model\PreviewConfig\Migrator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[AllowMockObjectsWithoutExpectations]
class MigratePreviewConfigCommandTest extends TestCase
{
    private Migrator&MockObject $migrator;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->migrator = $this->createMock(Migrator::class);
        $this->tester = new CommandTester(new MigratePreviewConfigCommand($this->migrator));
    }

    private function row(string $status): array
    {
        return [
            'component' => 'V_M', 'file' => 'f.xml', 'widgets' => 1, 'status' => $status, 'message' => '',
            'notes' => ['check <info>this</info>'],
        ];
    }

    public function testDryRunIsTheDefault(): void
    {
        $this->migrator->expects($this->once())->method('migrate')->with(['V_M'], false)
            ->willReturn([$this->row(Migrator::STATUS_CHANGED)]);

        $this->assertSame(0, $this->tester->execute(['--module' => ['V_M']]));
        $this->assertStringContainsString('Dry run', $this->tester->getDisplay());
        $this->assertStringContainsString('check <info>this</info>', $this->tester->getDisplay());
    }

    public function testApplyIsRefusedWithoutPageBuilderWidget20(): void
    {
        $this->migrator->method('isNewSyntaxSupported')->willReturn(false);
        $this->migrator->expects($this->never())->method('migrate');

        $this->assertSame(1, $this->tester->execute(['--apply' => true]));
    }

    public function testUnknownModuleIsRefused(): void
    {
        $this->migrator->method('getUnknown')->willReturn(['V_Typo']);
        $this->migrator->expects($this->never())->method('migrate');

        $this->assertSame(1, $this->tester->execute(['--module' => ['V_Typo']]));
    }

    public function testErrorGivesExitCodeOne(): void
    {
        $this->migrator->method('isNewSyntaxSupported')->willReturn(true);
        $this->migrator->expects($this->once())->method('migrate')->with([], true)
            ->willReturn([$this->row(Migrator::STATUS_ERROR)]);

        $this->assertSame(1, $this->tester->execute(['--apply' => true]));
    }
}
