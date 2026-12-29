<?php

declare(strict_types=1);

namespace Nebula\Media\Model\Usage;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Nebula\Media\Api\V1\MediaUsageSourceInterface;
use RuntimeException;

/**
 * Source B: the content itself, read at the moment of the question.
 *
 * Core's `media_content_asset` only holds a link when the asset row existed as the entity was saved,
 * or after a content synchronisation. This source needs neither. It searches every store view and
 * disabled entities too.
 */
class ContentFieldUsageSource implements MediaUsageSourceInterface
{
    /** Above this many files, rows are narrowed by folder instead of by file name. */
    private const NAME_SEARCH_LIMIT = 10;

    private const CONDITIONS_PER_QUERY = 100;

    private const CMS = [
        'cms_page' => ['table' => 'cms_page', 'id' => 'page_id', 'title' => 'title'],
        'cms_block' => ['table' => 'cms_block', 'id' => 'block_id', 'title' => 'title'],
    ];

    /** Where an image attribute's bare value is relative to. */
    private const IMAGE_DIRECTORIES = [
        'catalog_category' => 'catalog/category',
        'catalog_product' => 'catalog/product',
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EavConfig $eavConfig,
        private readonly CoreContentFields $contentFields,
        private readonly MediaReferenceMatcher $matcher
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('CMS content');
    }

    /**
     * @param string[] $relativePaths
     * @return array<string, MediaUsage[]>
     */
    public function findUsages(array $relativePaths): array
    {
        if ($relativePaths === []) {
            return [];
        }

        $usages = [];
        $needles = $this->needles($relativePaths);

        foreach ($this->contentFields->get() as $entityType => $fields) {
            foreach ($fields as $field) {
                if (isset(self::CMS[$entityType])) {
                    $this->searchCms($entityType, $field, $needles, $relativePaths, $usages);
                } else {
                    $this->searchAttribute($entityType, $field, $needles, $relativePaths, $usages);
                }
            }
        }

        return array_map('array_values', $usages);
    }

    /**
     * @param string[] $needles
     * @param string[] $paths
     * @param array<string, array<string, MediaUsage>> $usages
     */
    private function searchCms(string $entityType, string $field, array $needles, array $paths, array &$usages): void
    {
        $cms = self::CMS[$entityType];
        $select = $this->resource->getConnection()->select()->from(
            $this->resource->getTableName($cms['table']),
            ['id' => $cms['id'], 'title' => $cms['title'], 'value' => $field]
        );

        foreach ($this->narrowed($select, $field, $needles) as $query) {
            $this->collect($query, $entityType, $field, $paths, '', $usages);
        }
    }

    /**
     * @param string[] $needles
     * @param string[] $paths
     * @param array<string, array<string, MediaUsage>> $usages
     */
    private function searchAttribute(
        string $entityType,
        string $field,
        array $needles,
        array $paths,
        array &$usages
    ): void {
        $attribute = $this->eavConfig->getAttribute($entityType, $field);

        if (!$attribute->getAttributeId()) {
            throw new RuntimeException(sprintf('Unknown %s attribute "%s".', $entityType, $field));
        }

        $connection = $this->resource->getConnection();
        $isImage = $attribute->getFrontendInput() === 'image';

        if ($attribute->getBackendType() === 'static') {
            $column = $field;
            $select = $connection->select()->from(
                $attribute->getBackendTable(),
                ['id' => 'entity_id', 'value' => $column]
            );
        } else {
            $column = 'value';
            $select = $connection->select()
                ->from($attribute->getBackendTable(), ['id' => $attribute->getEntityIdField(), 'value' => $column])
                ->where('attribute_id = ?', (int) $attribute->getAttributeId());
        }

        // An image field can hold a bare file name, which no folder search would find.
        $queries = $isImage
            ? [$select->where($connection->quoteIdentifier($column) . " <> ''")]
            : $this->narrowed($select, $column, $needles);

        foreach ($queries as $query) {
            $base = $isImage ? (self::IMAGE_DIRECTORIES[$entityType] ?? '') : '';
            $this->collect($query, $entityType, $field, $paths, $base, $usages);
        }
    }

    /**
     * The same query, narrowed to rows that mention one of the needles.
     *
     * @param string[] $needles
     * @return Select[]
     */
    private function narrowed(Select $select, string $column, array $needles): array
    {
        $connection = $this->resource->getConnection();
        $column = $connection->quoteIdentifier($column);
        $queries = [];

        foreach (array_chunk($needles, self::CONDITIONS_PER_QUERY) as $chunk) {
            $conditions = array_map(
                static fn (string $needle): string => $connection->quoteInto(
                    $column . ' LIKE ?',
                    '%' . addcslashes($needle, '\\%_') . '%'
                ),
                $chunk
            );
            $queries[] = (clone $select)->where(implode(' OR ', $conditions));
        }

        return $queries;
    }

    /**
     * @param string[] $paths
     * @return string[] what a row must mention to be worth reading
     */
    private function needles(array $paths): array
    {
        $byName = count($paths) <= self::NAME_SEARCH_LIMIT;
        $needles = [];

        foreach ($paths as $path) {
            $directory = dirname($path);
            $needle = $this->matcher->searchFragment(
                $byName || $directory === '.' ? basename($path) : $directory . '/'
            );
            $needles[$needle] = $needle;
        }

        return array_values($needles);
    }

    /**
     * @param string[] $paths
     * @param array<string, array<string, MediaUsage>> $usages
     */
    private function collect(
        Select $select,
        string $entityType,
        string $field,
        array $paths,
        string $baseDirectory,
        array &$usages
    ): void {
        $files = array_combine($paths, $paths);
        $lengths = array_values(array_unique(array_map('strlen', $paths)));
        $statement = $this->resource->getConnection()->query($select);

        while ($row = $statement->fetch()) {
            foreach ($this->matcher->referencedFiles((string) $row['value'], $files, $lengths, $baseDirectory) as $path) {
                $usages[$path][$entityType . '|' . $row['id'] . '|' . $field] = new MediaUsage(
                    $this->getLabel(),
                    $entityType,
                    (string) $row['id'],
                    $field,
                    isset($row['title']) ? (string) $row['title'] : null
                );
            }
        }
    }
}
