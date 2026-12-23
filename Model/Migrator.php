<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Model;

use Magento\Framework\App\ResourceConnection;
use Throwable;

class Migrator
{
    public const STATUS_CHANGED = 'changed';
    public const STATUS_UNCHANGED = 'unchanged';
    public const STATUS_ERROR = 'error';
    public const STATUS_RESTORED = 'restored';
    public const STATUS_MODIFIED = 'modified since migration';
    public const STATUS_MISSING = 'missing';
    public const STATUS_CONFLICT = 'edited during run';

    public function __construct(
        private readonly ContentStorage $storage,
        private readonly ContentConverter $converter,
        private readonly BackupRepository $backups,
        private readonly ResourceConnection $resource
    ) {
    }

    public function generateRunId(): string
    {
        return sprintf(
            '%08s-%04s-4%03s-%04s-%012s',
            bin2hex(random_bytes(4)),
            bin2hex(random_bytes(2)),
            substr(bin2hex(random_bytes(2)), 1),
            dechex(random_int(0x8000, 0xbfff)),
            bin2hex(random_bytes(6))
        );
    }

    /**
     * @param string[] $types
     * @param int[] $ids
     * @return array<int, array{type: string, id: int, store: int, label: string, status: string, converted: int, skipped: int, message: string}>
     */
    public function migrate(array $types, array $ids, bool $apply, string $runId, bool $splitText = false): array
    {
        $report = [];
        foreach ($types as $type) {
            foreach ($this->storage->getItems($type, $ids) as $item) {
                $id = $item['id'];
                $entity = $this->storage->load($type, $id, $item['store']);
                if ($entity === null) {
                    continue;
                }
                $original = $this->storage->getContent($entity);
                $result = $this->converter->convert($original, $splitText);
                if (!$result->isChanged() && $result->skipped === 0) {
                    continue;
                }

                $row = [
                    'type' => $type,
                    'id' => $id,
                    'store' => $item['store'],
                    'label' => $this->storage->getLabel($entity),
                    'status' => $result->isChanged() ? self::STATUS_CHANGED : self::STATUS_UNCHANGED,
                    'converted' => $result->converted,
                    'skipped' => $result->skipped,
                    'message' => '',
                ];

                if ($apply && $result->isChanged()) {
                    try {
                        if (!$this->write($type, $item['store'], $entity, $runId, $original, $result->content)) {
                            $row['status'] = self::STATUS_CONFLICT;
                            $row['message'] = 'Content changed since it was read; left as it is, run again';
                        }
                    } catch (Throwable $e) {
                        $row['status'] = self::STATUS_ERROR;
                        $row['message'] = $e->getMessage();
                    }
                }
                $report[] = $row;
            }
        }

        return $report;
    }

    /**
     * @param string[] $types
     * @param int[] $ids
     * @return array<int, array{type: string, id: int, store: int, label: string, status: string, message: string}>
     */
    public function restore(string $runId, array $types, array $ids): array
    {
        $report = [];
        foreach ($this->backups->getByRun($runId) as $backup) {
            $type = (string) $backup['entity_type'];
            $id = (int) $backup['entity_id'];
            $store = (int) $backup['store_id'];
            if (!in_array($type, $types, true) || ($ids && !in_array($id, $ids, true))) {
                continue;
            }

            $row = ['type' => $type, 'id' => $id, 'store' => $store, 'label' => '', 'status' => self::STATUS_RESTORED, 'message' => ''];
            $entity = $this->storage->load($type, $id, $store);
            if ($entity === null) {
                $row['status'] = self::STATUS_MISSING;
                $report[] = $row;
                continue;
            }
            $row['label'] = $this->storage->getLabel($entity);

            if (!hash_equals((string) $backup['migrated_hash'], hash('sha256', $this->storage->getContent($entity)))) {
                $row['status'] = self::STATUS_MODIFIED;
                $row['message'] = 'Content was edited after the migration (or already restored); left as it is';
                $report[] = $row;
                continue;
            }

            try {
                $this->storage->setContent($entity, (string) $backup['content']);
                $this->storage->save($entity);
            } catch (Throwable $e) {
                $row['status'] = self::STATUS_ERROR;
                $row['message'] = $e->getMessage();
            }
            $report[] = $row;
        }

        return $report;
    }

    /**
     * Saves the backup and the new content together: both are written, or neither. The row is locked and compared
     * with the content that was converted, so an edit made since it was read is never overwritten.
     *
     * @return bool False when the content changed in the meantime (nothing was written)
     */
    private function write(
        string $type,
        int $store,
        object $entity,
        string $runId,
        string $original,
        string $converted
    ): bool {
        $connection = $this->resource->getConnection();
        $connection->beginTransaction();
        try {
            if ($this->storage->readContentForUpdate($type, (int) $entity->getId(), $store) !== $original) {
                $connection->rollBack();

                return false;
            }
            $this->backups->save($runId, $type, (int) $entity->getId(), $store, $original, hash('sha256', $converted));
            $this->storage->setContent($entity, $converted);
            $this->storage->save($entity);
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return true;
    }
}
