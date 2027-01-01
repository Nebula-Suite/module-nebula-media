<?php

declare(strict_types=1);

namespace Nebula\Media\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;

/**
 * The trash ledger: where a deleted file went, and until when.
 *
 * Rows here are the only record that a file ever existed at its old path once the bytes have
 * moved, so everything that writes them writes them BEFORE the move is announced and after the
 * move has happened.
 */
class Trash
{
    public const TABLE = 'nebula_media_trash';

    public const EXPIRED_PAGE_SIZE = 500;

    public function __construct(
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public function record(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $this->resource->getConnection()->insertMultiple(
            $this->resource->getTableName(self::TABLE),
            $rows
        );
    }

    /**
     * Everything trashed in one action, oldest batch first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getBatch(string $batchId): array
    {
        $connection = $this->resource->getConnection();

        return $connection->fetchAll(
            $connection->select()
                ->from($this->resource->getTableName(self::TABLE))
                ->where('batch_id = ?', $batchId)
        );
    }

    /**
     * Recent batches with a count and a size, for a "recently deleted" list.
     *
     * Grouped rather than listing every row: a merchant looking for something they deleted is
     * looking for the ACTION — "the forty I removed on Tuesday" — not for one file among forty.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRecentBatches(int $limit = 20): array
    {
        $connection = $this->resource->getConnection();

        return $connection->fetchAll(
            $connection->select()
                ->from($this->resource->getTableName(self::TABLE), [
                    'batch_id',
                    'files' => 'COUNT(*)',
                    'bytes' => 'SUM(size)',
                    'deleted_at' => 'MIN(deleted_at)',
                    'retention_days' => 'MIN(retention_days)',
                ])
                ->group('batch_id')
                ->order('deleted_at DESC')
                ->limit($limit)
        );
    }

    /**
     * @param int[] $entityIds
     */
    public function forget(array $entityIds): void
    {
        if ($entityIds === []) {
            return;
        }

        $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            ['entity_id IN (?)' => $entityIds]
        );
    }

    /**
     * Rows whose retention has run out.
     *
     * The comparison uses the row's OWN `retention_days`, not current config, so shortening the
     * policy cannot retroactively destroy something trashed under a longer one. A merchant who
     * deleted a file expecting thirty days of grace gets thirty days.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getExpired(int $now, int $afterId = 0): array
    {
        $connection = $this->resource->getConnection();

        return $connection->fetchAll(
            $connection->select()
                ->from($this->resource->getTableName(self::TABLE))
                ->where('deleted_at + (retention_days * 86400) <= ?', $now)
                ->where('entity_id > ?', $afterId)
                ->order('entity_id ASC')
                ->limit(self::EXPIRED_PAGE_SIZE)
        );
    }
}
