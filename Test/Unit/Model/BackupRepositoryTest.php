<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Test\Unit\Model;

use MageOS\WidgetMigration\Model\BackupRepository;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class BackupRepositoryTest extends TestCase
{
    private AdapterInterface&MockObject $connection;
    private BackupRepository $repository;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => 'pfx_' . $name);
        $this->repository = new BackupRepository($resource);
    }

    public function testSaveInsertsEveryColumn(): void
    {
        $this->connection->expects($this->once())->method('insert')->with('pfx_mageos_widget_migration_backup', [
            'run_id' => 'run-1',
            'entity_type' => 'catalog_category',
            'entity_id' => 132,
            'store_id' => 3,
            'content' => 'old',
            'migrated_hash' => 'hash',
        ]);

        $this->repository->save('run-1', 'catalog_category', 132, 3, 'old', 'hash');
    }

    public function testPurgeOfOneRunIsLimitedToThatRun(): void
    {
        $this->connection->expects($this->once())->method('delete')
            ->with('pfx_mageos_widget_migration_backup', ['run_id = ?' => 'run-1'])
            ->willReturn(4);

        $this->assertSame(4, $this->repository->purge('run-1'));
    }

    public function testPurgeWithoutRunDeletesAll(): void
    {
        $this->connection->expects($this->once())->method('delete')
            ->with('pfx_mageos_widget_migration_backup', '')
            ->willReturn(9);

        $this->assertSame(9, $this->repository->purge());
    }

    public function testGetByRunFiltersOnTheRunId(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->expects($this->once())->method('where')->with('run_id = ?', 'run-1')->willReturnSelf();
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchAll')->with($select)->willReturn([['entity_id' => 1]]);

        $this->assertSame([['entity_id' => 1]], $this->repository->getByRun('run-1'));
    }
}
