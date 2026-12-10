<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Test\Unit\Model;

use MageOS\WidgetMigration\Model\BackupRepository;
use MageOS\WidgetMigration\Model\ContentConverter;
use MageOS\WidgetMigration\Model\ContentStorage;
use MageOS\WidgetMigration\Model\Migrator;
use Magento\Cms\Model\Page;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[AllowMockObjectsWithoutExpectations]
class MigratorTest extends TestCase
{
    private const WIDGET = '{{widget type="Vendor\\Module\\Block\\One" a="b"}}';
    private const OLD = '<div data-content-type="text" data-appearance="default" data-element="main"><div>' . self::WIDGET . '</div></div>';
    private const NEW = '<div data-content-type="widget" data-appearance="default" data-element="main">' . self::WIDGET . '</div>';

    private ContentStorage&MockObject $storage;
    private BackupRepository&MockObject $backups;
    private AdapterInterface&MockObject $connection;
    private Migrator $migrator;

    /** @var array<int, string> content of the fake entities by object id */
    private array $contents = [];

    /** @var array<string, string> what the database holds, by "type:id:store" (the locked read) */
    private array $stored = [];

    protected function setUp(): void
    {
        $this->storage = $this->createMock(ContentStorage::class);
        $this->storage->method('getContent')->willReturnCallback(fn ($e): string => $this->contents[spl_object_id($e)]);
        $this->storage->method('setContent')->willReturnCallback(function ($e, string $content): void {
            $this->contents[spl_object_id($e)] = $content;
        });
        $this->storage->method('getLabel')->willReturn('label');
        $this->storage->method('readContentForUpdate')->willReturnCallback(
            fn (string $type, int $id, int $store = 0): ?string => $this->stored[$type . ':' . $id . ':' . $store] ?? null
        );

        $this->backups = $this->createMock(BackupRepository::class);
        $this->connection = $this->createMock(AdapterInterface::class);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);

        $this->migrator = new Migrator($this->storage, new ContentConverter(), $this->backups, $resource);
    }

    private function entity(int $id, string $content): Page&MockObject
    {
        $entity = $this->createMock(Page::class);
        $entity->method('getId')->willReturn($id);
        $this->contents[spl_object_id($entity)] = $content;

        return $entity;
    }

    private function items(array $items, array $entities, ?string $type = null): void
    {
        foreach ($items as $item) {
            $entity = $entities[$item['id'] . ':' . $item['store']] ?? null;
            if ($entity !== null) {
                foreach (['cms_page', 'cms_block', 'catalog_category'] as $t) {
                    $this->stored[$t . ':' . $item['id'] . ':' . $item['store']] = $this->contents[spl_object_id($entity)];
                }
            }
        }
        $this->storage->method('getItems')->willReturn($items);
        $this->storage->method('load')->willReturnCallback(
            static fn (string $type, int $id, int $store = 0) => $entities[$id . ':' . $store] ?? null
        );
    }

    public function testDryRunReportsButWritesNothing(): void
    {
        $entity = $this->entity(152, self::OLD);
        $this->items([['id' => 152, 'store' => 0]], ['152:0' => $entity]);
        $this->backups->expects($this->never())->method('save');
        $this->storage->expects($this->never())->method('save');
        $this->connection->expects($this->never())->method('beginTransaction');

        $report = $this->migrator->migrate(['cms_block'], [], false, 'run-1');

        $this->assertSame(Migrator::STATUS_CHANGED, $report[0]['status']);
        $this->assertSame(1, $report[0]['converted']);
        $this->assertSame(self::OLD, $this->contents[spl_object_id($entity)]);
    }

    public function testApplyBacksUpThenSavesInOneTransaction(): void
    {
        $entity = $this->entity(132, self::OLD);
        $this->items([['id' => 132, 'store' => 3]], ['132:3' => $entity]);
        $calls = [];
        $this->connection->method('beginTransaction')->willReturnCallback(function () use (&$calls) { $calls[] = 'begin'; return $this->connection; });
        $this->connection->method('commit')->willReturnCallback(function () use (&$calls) { $calls[] = 'commit'; return $this->connection; });
        $this->connection->expects($this->never())->method('rollBack');
        $this->backups->expects($this->once())->method('save')
            ->with('run-1', 'catalog_category', 132, 3, self::OLD, hash('sha256', self::NEW))
            ->willReturnCallback(function () use (&$calls): void { $calls[] = 'backup'; });
        $this->storage->expects($this->once())->method('save')->with($entity)
            ->willReturnCallback(function () use (&$calls): void { $calls[] = 'save'; });

        $report = $this->migrator->migrate(['catalog_category'], [132], true, 'run-1');

        $this->assertSame(['begin', 'backup', 'save', 'commit'], $calls);
        $this->assertSame(3, $report[0]['store']);
        $this->assertSame(self::NEW, $this->contents[spl_object_id($entity)]);
    }

    public function testContentEditedSinceItWasReadIsNotOverwritten(): void
    {
        $entity = $this->entity(152, self::OLD);
        $this->items([['id' => 152, 'store' => 0]], ['152:0' => $entity]);
        $this->stored['cms_block:152:0'] = self::OLD . '<p>edited by someone else</p>';
        $this->connection->expects($this->once())->method('beginTransaction');
        $this->connection->expects($this->once())->method('rollBack');
        $this->connection->expects($this->never())->method('commit');
        $this->backups->expects($this->never())->method('save');
        $this->storage->expects($this->never())->method('save');

        $report = $this->migrator->migrate(['cms_block'], [], true, 'run-1');

        $this->assertSame(Migrator::STATUS_CONFLICT, $report[0]['status']);
        $this->assertSame(self::OLD, $this->contents[spl_object_id($entity)]);
    }

    public function testRowThatDisappearedBeforeTheWriteIsNotWritten(): void
    {
        $entity = $this->entity(152, self::OLD);
        $this->items([['id' => 152, 'store' => 0]], ['152:0' => $entity]);
        unset($this->stored['cms_block:152:0']);
        $this->storage->expects($this->never())->method('save');

        $report = $this->migrator->migrate(['cms_block'], [], true, 'run-1');

        $this->assertSame(Migrator::STATUS_CONFLICT, $report[0]['status']);
    }

    public function testStoreViewIsPassedToLoad(): void
    {
        $this->storage->method('getItems')->willReturn([['id' => 132, 'store' => 4]]);
        $this->storage->expects($this->once())->method('load')->with('catalog_category', 132, 4)->willReturn(null);

        $this->assertSame([], $this->migrator->migrate(['catalog_category'], [], false, 'run-1'));
    }

    public function testFailedSaveRollsBackAndTheRunContinues(): void
    {
        $failing = $this->entity(1, self::OLD);
        $fine = $this->entity(2, self::OLD);
        $this->items([['id' => 1, 'store' => 0], ['id' => 2, 'store' => 0]], ['1:0' => $failing, '2:0' => $fine]);
        $this->storage->method('save')->willReturnCallback(static function ($entity) use ($failing): void {
            if ($entity === $failing) {
                throw new RuntimeException('boom');
            }
        });
        $this->connection->expects($this->exactly(2))->method('beginTransaction');
        $this->connection->expects($this->once())->method('rollBack');
        $this->connection->expects($this->once())->method('commit');

        $report = $this->migrator->migrate(['cms_page'], [], true, 'run-1');

        $this->assertSame(Migrator::STATUS_ERROR, $report[0]['status']);
        $this->assertSame('boom', $report[0]['message']);
        $this->assertSame(Migrator::STATUS_CHANGED, $report[1]['status']);
    }

    public function testNothingToConvertIsOmittedAndSkippedOnlyIsReportedUnchanged(): void
    {
        $plain = $this->entity(1, '<div data-content-type="html">hi</div>');
        $mixed = $this->entity(2, '<div data-content-type="text" data-appearance="default" data-element="main"><div>Hi ' . self::WIDGET . '</div></div>');
        $done = $this->entity(3, self::NEW);
        $this->items(
            [['id' => 1, 'store' => 0], ['id' => 2, 'store' => 0], ['id' => 3, 'store' => 0]],
            ['1:0' => $plain, '2:0' => $mixed, '3:0' => $done]
        );
        $this->backups->expects($this->never())->method('save');

        $report = $this->migrator->migrate(['cms_page'], [], true, 'run-1');

        $this->assertCount(1, $report);
        $this->assertSame(2, $report[0]['id']);
        $this->assertSame(Migrator::STATUS_UNCHANGED, $report[0]['status']);
        $this->assertSame(1, $report[0]['skipped']);
    }

    public function testRunIdLooksLikeAUuid(): void
    {
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $this->migrator->generateRunId()
        );
        $this->assertNotSame($this->migrator->generateRunId(), $this->migrator->generateRunId());
    }

    private function backupRow(string $type, int $id, int $store, string $content, string $hash): array
    {
        return ['entity_type' => $type, 'entity_id' => $id, 'store_id' => $store, 'content' => $content, 'migrated_hash' => $hash];
    }

    public function testRestorePutsTheOriginalBackWhenContentIsUnchangedSinceMigration(): void
    {
        $entity = $this->entity(132, self::NEW);
        $this->items([], ['132:3' => $entity]);
        $this->backups->method('getByRun')->with('run-1')
            ->willReturn([$this->backupRow('catalog_category', 132, 3, self::OLD, hash('sha256', self::NEW))]);
        $this->storage->expects($this->once())->method('save')->with($entity);

        $report = $this->migrator->restore('run-1', ['catalog_category'], []);

        $this->assertSame(Migrator::STATUS_RESTORED, $report[0]['status']);
        $this->assertSame(3, $report[0]['store']);
        $this->assertSame(self::OLD, $this->contents[spl_object_id($entity)]);
    }

    public function testRestoreRefusesContentEditedSinceTheMigration(): void
    {
        $entity = $this->entity(152, self::NEW . ' edited');
        $this->items([], ['152:0' => $entity]);
        $this->backups->method('getByRun')
            ->willReturn([$this->backupRow('cms_block', 152, 0, self::OLD, hash('sha256', self::NEW))]);
        $this->storage->expects($this->never())->method('save');

        $report = $this->migrator->restore('run-1', ['cms_block'], []);

        $this->assertSame(Migrator::STATUS_MODIFIED, $report[0]['status']);
        $this->assertSame(self::NEW . ' edited', $this->contents[spl_object_id($entity)]);
    }

    public function testRestoreReportsMissingEntities(): void
    {
        $this->items([], []);
        $this->backups->method('getByRun')
            ->willReturn([$this->backupRow('cms_page', 9, 0, self::OLD, hash('sha256', self::NEW))]);

        $this->assertSame(Migrator::STATUS_MISSING, $this->migrator->restore('run-1', ['cms_page'], [])[0]['status']);
    }

    public function testRestoreHonoursTypeAndIdFilters(): void
    {
        $block = $this->entity(152, self::NEW);
        $this->items([], ['152:0' => $block, '154:0' => $this->entity(154, self::NEW), '152:3' => $this->entity(152, self::NEW)]);
        $hash = hash('sha256', self::NEW);
        $this->backups->method('getByRun')->willReturn([
            $this->backupRow('cms_block', 152, 0, self::OLD, $hash),
            $this->backupRow('cms_block', 154, 0, self::OLD, $hash),
            $this->backupRow('cms_page', 152, 0, self::OLD, $hash),
        ]);

        $report = $this->migrator->restore('run-1', ['cms_block'], [152]);

        $this->assertCount(1, $report);
        $this->assertSame(['cms_block', 152], [$report[0]['type'], $report[0]['id']]);
    }

    public function testRestoreOfAnUnknownRunDoesNothing(): void
    {
        $this->backups->method('getByRun')->willReturn([]);

        $this->assertSame([], $this->migrator->restore('nope', ['cms_page'], []));
    }
}
