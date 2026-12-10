<?php
declare(strict_types=1);

namespace MageOS\WidgetMigration\Model;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\Cms\Model\Block;
use Magento\Cms\Model\BlockFactory;
use Magento\Cms\Model\Page;
use Magento\Cms\Model\PageFactory;
use Magento\Cms\Model\ResourceModel\Block as BlockResource;
use Magento\Cms\Model\ResourceModel\Block\CollectionFactory as BlockCollectionFactory;
use Magento\Cms\Model\ResourceModel\Page as PageResource;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/**
 * Loads and saves CMS pages, CMS blocks and category descriptions through their models, so cache tags are
 * cleaned (and category URLs and indexes kept in sync) like when saving in the admin.
 */
class ContentStorage
{
    public const TYPE_PAGE = 'cms_page';
    public const TYPE_BLOCK = 'cms_block';
    public const TYPE_CATEGORY = 'catalog_category';

    public function __construct(
        private readonly PageFactory $pageFactory,
        private readonly PageResource $pageResource,
        private readonly PageCollectionFactory $pageCollectionFactory,
        private readonly BlockFactory $blockFactory,
        private readonly BlockResource $blockResource,
        private readonly BlockCollectionFactory $blockCollectionFactory,
        private readonly CategoryFactory $categoryFactory,
        private readonly CategoryResource $categoryResource,
        private readonly EavConfig $eavConfig,
        private readonly ResourceConnection $connection
    ) {
    }

    /**
     * @return string[]
     */
    public static function getTypes(): array
    {
        return [self::TYPE_PAGE, self::TYPE_BLOCK, self::TYPE_CATEGORY];
    }

    /**
     * Items of a type as ID and store view pairs (the store view is 0 for pages and blocks).
     *
     * @param int[] $ids Limit to these IDs; all when empty
     * @return array<int, array{id: int, store: int}>
     */
    public function getItems(string $type, array $ids = []): array
    {
        if ($type === self::TYPE_CATEGORY) {
            return $this->getCategoryItems($ids);
        }

        $collection = $type === self::TYPE_PAGE
            ? $this->pageCollectionFactory->create()
            : $this->blockCollectionFactory->create();
        if ($ids) {
            $collection->addFieldToFilter($type === self::TYPE_PAGE ? 'page_id' : 'block_id', ['in' => $ids]);
        }

        return array_map(
            static fn ($id): array => ['id' => (int) $id, 'store' => 0],
            $collection->getAllIds()
        );
    }

    public function load(string $type, int $id, int $store = 0): Page|Block|Category|null
    {
        if ($type === self::TYPE_PAGE) {
            $entity = $this->pageFactory->create();
            $this->pageResource->load($entity, $id);
        } elseif ($type === self::TYPE_BLOCK) {
            $entity = $this->blockFactory->create();
            $this->blockResource->load($entity, $id);
        } else {
            $entity = $this->categoryFactory->create();
            $entity->setStoreId($store);
            $this->categoryResource->load($entity, $id);
        }

        return $entity->getId() ? $entity : null;
    }

    public function getContent(Page|Block|Category $entity): string
    {
        return (string) ($entity instanceof Category ? $entity->getDescription() : $entity->getContent());
    }

    public function setContent(Page|Block|Category $entity, string $content): void
    {
        $entity instanceof Category ? $entity->setDescription($content) : $entity->setContent($content);
    }

    public function getLabel(Page|Block|Category $entity): string
    {
        return (string) ($entity instanceof Category ? $entity->getName() : $entity->getIdentifier());
    }

    /**
     * @throws LocalizedException
     */
    public function save(Page|Block|Category $entity): void
    {
        match (true) {
            $entity instanceof Page => $this->pageResource->save($entity),
            $entity instanceof Block => $this->blockResource->save($entity),
            default => $this->categoryResource->save($entity),
        };
    }

    /**
     * Reads the stored content straight from the database and locks the row until the transaction ends
     * (SELECT ... FOR UPDATE), so a concurrent edit cannot be overwritten unnoticed.
     *
     * @return string|null Null when the row does not exist
     */
    public function readContentForUpdate(string $type, int $id, int $store = 0): ?string
    {
        $connection = $this->connection->getConnection();
        $select = $connection->select();
        match ($type) {
            self::TYPE_PAGE => $select->from($this->connection->getTableName('cms_page'), ['content'])
                ->where('page_id = ?', $id),
            self::TYPE_BLOCK => $select->from($this->connection->getTableName('cms_block'), ['content'])
                ->where('block_id = ?', $id),
            default => $select->from($this->connection->getTableName('catalog_category_entity_text'), ['value'])
                ->where('attribute_id = ?', (int) $this->eavConfig->getAttribute('catalog_category', 'description')->getId())
                ->where('entity_id = ?', $id)
                ->where('store_id = ?', $store),
        };
        $select->forUpdate(true);
        $value = $connection->fetchOne($select);

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * @param int[] $ids
     * @return array<int, array{id: int, store: int}>
     */
    private function getCategoryItems(array $ids): array
    {
        $connection = $this->connection->getConnection();
        $select = $connection->select()
            ->from($this->connection->getTableName('catalog_category_entity_text'), ['entity_id', 'store_id'])
            ->where('attribute_id = ?', (int) $this->eavConfig->getAttribute('catalog_category', 'description')->getId())
            ->where('value LIKE ?', '%{{widget%')
            ->order(['entity_id', 'store_id']);
        if ($ids) {
            $select->where('entity_id IN (?)', $ids);
        }

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['entity_id'], 'store' => (int) $row['store_id']],
            $connection->fetchAll($select)
        );
    }
}
