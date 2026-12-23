<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Test\Unit\Console\Command;

use MageOS\WidgetMigration\Console\Command\MigrateWidgetsCommand;
use MageOS\WidgetMigration\Model\BackupRepository;
use MageOS\WidgetMigration\Model\Migrator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[AllowMockObjectsWithoutExpectations]
class MigrateWidgetsCommandTest extends TestCase
{
    private const ALL_TYPES = ['cms_page', 'cms_block', 'catalog_category'];

    private Migrator&MockObject $migrator;
    private BackupRepository&MockObject $backups;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->migrator = $this->createMock(Migrator::class);
        $this->backups = $this->createMock(BackupRepository::class);
        $this->tester = new CommandTester(new MigrateWidgetsCommand($this->migrator, $this->backups));
    }

    private function row(array $overrides = []): array
    {
        return $overrides + [
            'type' => 'cms_block', 'id' => 152, 'store' => 0, 'label' => 'footer', 'status' => Migrator::STATUS_CHANGED,
            'converted' => 1, 'skipped' => 0, 'message' => '',
        ];
    }

    #[DataProvider('invalidIdProvider')]
    public function testInvalidIdIsRejectedAndNothingRuns(string $id): void
    {
        $this->migrator->expects($this->never())->method('migrate');
        $this->migrator->expects($this->never())->method('restore');

        $exit = $this->tester->execute(['--type' => 'cms_block', '--id' => [$id], '--apply' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('positive integer', $this->tester->getDisplay());
    }

    public static function invalidIdProvider(): array
    {
        return [['abc'], ['0'], ['-3'], [''], ['12abc'], ['1.5']];
    }

    public function testIdWithoutTypeIsRejected(): void
    {
        $this->migrator->expects($this->never())->method('migrate');

        $exit = $this->tester->execute(['--id' => ['152'], '--apply' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--id needs --type', $this->tester->getDisplay());
    }

    public function testRestoreWithIdButWithoutTypeIsRejected(): void
    {
        $this->migrator->expects($this->never())->method('restore');

        $this->assertSame(1, $this->tester->execute(['--restore' => 'run-1', '--id' => ['152']]));
    }

    public function testUnknownTypeIsRejected(): void
    {
        $this->assertSame(1, $this->tester->execute(['--type' => 'product']));
        $this->assertStringContainsString('--type must be one of', $this->tester->getDisplay());
    }

    public function testDryRunPassesAllTypesAndNoIds(): void
    {
        $this->migrator->method('generateRunId')->willReturn('run-1');
        $this->migrator->expects($this->once())->method('migrate')
            ->with(self::ALL_TYPES, [], false, 'run-1')
            ->willReturn([$this->row()]);

        $exit = $this->tester->execute([]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Dry run', $this->tester->getDisplay());
        $this->assertStringNotContainsString('Run ID', $this->tester->getDisplay());
    }

    public function testApplyPrintsRunIdAndUndoCommand(): void
    {
        $this->migrator->method('generateRunId')->willReturn('run-1');
        $this->migrator->expects($this->once())->method('migrate')
            ->with(['cms_block'], [152, 154], true, 'run-1')
            ->willReturn([$this->row()]);

        $exit = $this->tester->execute(['--type' => 'cms_block', '--id' => ['152', '154'], '--apply' => true]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Run ID: run-1', $this->tester->getDisplay());
        $this->assertStringContainsString('--restore=run-1', $this->tester->getDisplay());
    }

    public function testSplitTextIsPassedOn(): void
    {
        $this->migrator->method('generateRunId')->willReturn('run-1');
        $this->migrator->expects($this->once())->method('migrate')
            ->with(['cms_page'], [155], false, 'run-1', true)
            ->willReturn([$this->row()]);

        $this->assertSame(
            0,
            $this->tester->execute(['--type' => 'cms_page', '--id' => ['155'], '--split-text' => true])
        );
    }

    public function testSplitTextWithRestoreIsRejected(): void
    {
        $this->migrator->expects($this->never())->method('restore');

        $this->assertSame(1, $this->tester->execute(['--restore' => 'run-1', '--split-text' => true]));
        $this->assertStringContainsString('--split-text', $this->tester->getDisplay());
    }

    public function testErrorStatusGivesFailureExitCode(): void
    {
        $this->migrator->method('generateRunId')->willReturn('run-1');
        $this->migrator->method('migrate')->willReturn([$this->row(['status' => Migrator::STATUS_ERROR])]);

        $this->assertSame(1, $this->tester->execute(['--apply' => true]));
    }

    public function testRestoreIsFilteredByTypeAndId(): void
    {
        $this->migrator->expects($this->once())->method('restore')
            ->with('run-1', ['catalog_category'], [132])
            ->willReturn([$this->row(['type' => 'catalog_category', 'id' => 132, 'status' => Migrator::STATUS_RESTORED])]);

        $exit = $this->tester->execute(['--restore' => 'run-1', '--type' => 'catalog_category', '--id' => ['132']]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('restored', $this->tester->getDisplay());
    }

    public function testConflictingModesAreRejected(): void
    {
        $this->migrator->expects($this->never())->method('restore');
        $this->migrator->expects($this->never())->method('migrate');
        $this->backups->expects($this->never())->method('purge');

        foreach ([
            ['--restore' => 'run-1', '--apply' => true],
            ['--restore' => 'run-1', '--list-backups' => true],
            ['--purge-backups' => 'run-1', '--restore' => 'run-1'],
            ['--list-backups' => true, '--apply' => true],
        ] as $options) {
            $this->assertSame(1, $this->tester->execute($options), json_encode($options));
            $this->assertStringContainsString('cannot be combined', $this->tester->getDisplay());
        }
    }

    public function testListAndPurgeRejectTypeAndId(): void
    {
        $this->assertSame(1, $this->tester->execute(['--list-backups' => true, '--type' => 'cms_page']));
        $this->assertSame(1, $this->tester->execute(['--purge-backups' => 'run-1', '--type' => 'cms_page', '--id' => ['1']]));
    }

    public function testEmptyRunIdIsRejected(): void
    {
        $this->backups->expects($this->never())->method('purge');

        $this->assertSame(1, $this->tester->execute(['--purge-backups' => '']));
        $this->assertSame(1, $this->tester->execute(['--restore' => '']));
    }

    public function testPurgeAllNeedsForce(): void
    {
        $this->backups->expects($this->never())->method('purge');

        $this->assertSame(1, $this->tester->execute(['--purge-backups' => 'all']));
        $this->assertStringContainsString('--force', $this->tester->getDisplay());
    }

    public function testPurgeAllWithForceAndPurgeOfOneRun(): void
    {
        $this->backups->expects($this->exactly(2))->method('purge')
            ->willReturnCallback(static fn (?string $runId): int => $runId === null ? 7 : 2);

        $this->assertSame(0, $this->tester->execute(['--purge-backups' => 'all', '--force' => true]));
        $this->assertStringContainsString('Deleted 7', $this->tester->getDisplay());
        $this->assertSame(0, $this->tester->execute(['--purge-backups' => 'run-1']));
        $this->assertStringContainsString('Deleted 2', $this->tester->getDisplay());
    }

    public function testListBackups(): void
    {
        $this->backups->method('listRuns')->willReturn([
            ['run_id' => 'run-1', 'items' => '4', 'created_at' => '2026-12-10 14:59:48'],
        ]);

        $this->assertSame(0, $this->tester->execute(['--list-backups' => true]));
        $this->assertStringContainsString('run-1', $this->tester->getDisplay());
    }

    public function testDatabaseValuesCannotInjectFormattingOrControlCharacters(): void
    {
        $this->migrator->method('generateRunId')->willReturn('run-1');
        $this->migrator->method('migrate')->willReturn([
            $this->row(['label' => "<fg=bogus>name\e[31m</>", 'message' => "line1\nline2 <error>x</error>"]),
        ]);

        $exit = $this->tester->execute(['--apply' => true]);
        $display = $this->tester->getDisplay();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('<fg=bogus>name', $display);
        $this->assertStringNotContainsString("\e", $display);
        $this->assertStringContainsString('line1 line2', $display);
    }
}
