<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

class BackupRepository
{
    private const TABLE = 'mageos_widget_migration_backup';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function save(
        string $runId,
        string $type,
        int $entityId,
        int $storeId,
        string $content,
        string $migratedHash
    ): void
    {
        $this->getConnection()->insert($this->getTable(), [
            'run_id' => $runId,
            'entity_type' => $type,
            'entity_id' => $entityId,
            'store_id' => $storeId,
            'content' => $content,
            'migrated_hash' => $migratedHash,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getByRun(string $runId): array
    {
        $select = $this->getConnection()->select()
            ->from($this->getTable())
            ->where('run_id = ?', $runId)
            ->order('backup_id DESC');

        return $this->getConnection()->fetchAll($select);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listRuns(): array
    {
        $select = $this->getConnection()->select()
            ->from($this->getTable(), ['run_id', 'items' => 'COUNT(*)', 'created_at' => 'MIN(created_at)'])
            ->group('run_id')
            ->order('created_at DESC');

        return $this->getConnection()->fetchAll($select);
    }

    /**
     * @param string|null $runId All runs when null
     */
    public function purge(?string $runId = null): int
    {
        return (int) $this->getConnection()->delete(
            $this->getTable(),
            $runId === null ? '' : ['run_id = ?' => $runId]
        );
    }

    private function getConnection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    private function getTable(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
