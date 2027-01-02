<?php

declare(strict_types=1);

namespace Nebula\Media\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Nebula\Media\Model\Index\MediaIndexer;
use Nebula\Media\Model\ListingView;

/**
 * Reads and writes the media listing index.
 *
 * Every method here is shaped by one rule: nothing may be proportional to the size of the library.
 * A folder's worth of rows is fine, a library's worth is not, and the class this replaces
 * (`Storage::getFilesCollection()`) failed that rule by reading every byte of every image before
 * pagination applied.
 *
 * Paths are addressed by sha256 digest rather than by string. See `etc/db_schema.xml` for why:
 * a (directory, basename) index is four bytes under InnoDB's limit at utf8mb4, which is not a
 * margin anyone should build on.
 */
class AssetIndex
{
    public const TABLE = 'nebula_media_asset';
    public const DIRECTORY_TABLE = 'nebula_media_directory';

    /** Columns the listing needs. Deliberately not `*`: the pHash bands are dead weight in a grid. */
    private const LISTING_COLUMNS = [
        'path',
        'basename',
        'extension',
        'mime',
        'size',
        'width',
        'height',
        'mtime',
    ];

    /** Sortable columns, mapped so a client string can never reach SQL. */
    private const SORTS = [
        'name' => 'basename',
        'date' => 'mtime',
        'size' => 'size',
        'width' => 'width',
        'height' => 'height',
    ];

    public function __construct(
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * Rows this request has already read, keyed by media-relative path.
     *
     * Request-scoped ONLY. Every write below clears it rather than trying to patch it: the map
     * exists to stop a listing re-reading its own rows, and a write in the same request is rare
     * enough that throwing the map away costs nothing and cannot be subtly wrong.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $loaded = [];

    /**
     * The digest a path is addressed by.
     *
     * HEX, not raw binary, and the reason is the write path rather than the read one. Magento's
     * `insertOnDuplicate` interpolates values into the SQL string instead of binding them, and the
     * adapter refuses any statement whose text contains a `;` outside a quoted context. Raw sha256
     * bytes contain 0x3B often, so a bulk upsert fails on roughly one batch in eight with
     * "Multiple queries can't be executed" — which looks like intermittent corruption and is
     * really an encoding choice. See etc/db_schema.xml.
     */
    public function hash(string $relativePath): string
    {
        return hash('sha256', $relativePath);
    }

    /**
     * One page of one directory, plus the total under the SAME predicates.
     *
     * The count is taken with the identical WHERE clause in the same request, which is the whole
     * point: paging with OFFSET against a count computed under different predicates is how a pager
     * ends up promising pages that do not exist. That is Magento's own `FetchBatches` defect, and
     * it is worth not repeating.
     *
     * @return array{files: array<int, array<string, mixed>>, total: int}
     */
    public function getPage(string $directory, ListingView $view): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);

        $where = $this->listingConditions($directory, $view->search, $view->kind);

        $countSelect = $connection->select()->from($table, ['COUNT(*)']);
        foreach ($where as $condition => $value) {
            $countSelect->where($condition, $value);
        }
        $total = (int) $connection->fetchOne($countSelect);

        $select = $connection->select()->from($table, self::LISTING_COLUMNS);
        foreach ($where as $condition => $value) {
            $select->where($condition, $value);
        }

        $select->order($this->orderExpression($view));

        if ($view->limit > 0) {
            // The caller clamps the page against `total` before asking, so OFFSET is always
            // inside the result set.
            $select->limit($view->limit, ($view->page - 1) * $view->limit);
        }

        $files = $connection->fetchAll($select);

        foreach ($files as $row) {
            $this->loaded[(string) $row['path']] = $row;
        }

        return ['files' => $files, 'total' => $total];
    }

    /**
     * The WHERE clause shared by the page and its count.
     *
     * `is_browsable` leads every read. The media root holds `downloadable/files` and `customer/`
     * as well as `wysiwyg`, so a listing that forgets this predicate does not merely show too
     * much, it hands a `Magento_Cms::media_gallery` holder things the ACL never meant to cover.
     *
     * @return array<string, mixed>
     */
    private function listingConditions(string $directory, string $search, string $kind): array
    {
        $where = [
            'is_browsable = ?' => 1,
            'directory_hash = ?' => $this->hash($directory),
        ];

        if ($kind === ListingView::KIND_FILE) {
            $where['extension IN (?)'] = MediaIndexer::FILE_EXTENSIONS;
        } elseif ($kind === ListingView::KIND_IMAGE) {
            $where['extension NOT IN (?)'] = MediaIndexer::FILE_EXTENSIONS;
        }

        if ($search !== '') {
            // LIKE on basename, which the (directory_hash, basename) index still narrows by
            // directory first. Recursive search across subfolders is Phase 3 and changes this
            // predicate rather than this method's shape.
            $where['basename LIKE ?'] = '%' . $this->escapeLike($search) . '%';
        }

        return $where;
    }

    /**
     * Escape the LIKE wildcards a user can type, so a search for "100%" is a search for "100%".
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * The ORDER BY terms, as a LIST rather than one comma-joined string.
     *
     * This returned a string until it was measured at 50,000 rows, and every sort except by name
     * failed outright with "Unknown column 'mtime DESC, basename' in 'order clause'". Zend's
     * `order()` treats a single string as ONE term and quotes it as an identifier, so a comma
     * inside it becomes part of the column name rather than a separator. Passing the terms
     * separately is the whole fix.
     *
     * It went unnoticed because nothing renders a sort control yet, so every listing in the
     * application asked for the one ordering that happened to work.
     *
     * @return string[]
     */
    private function orderExpression(ListingView $view): array
    {
        $column = self::SORTS[$view->sort] ?? 'basename';
        $direction = $view->direction === 'desc' ? 'DESC' : 'ASC';

        // A stable tiebreak, so two files with the same mtime do not swap places between pages
        // and make a row appear twice or not at all.
        return $column === 'basename'
            ? [sprintf('basename %s', $direction)]
            : [sprintf('%s %s', $column, $direction), 'basename ASC'];
    }


    /**
     * One asset by media-relative path, or null when the index has never seen it.
     *
     * Answers from {@see self::$loaded} when the current request already listed this row. That is
     * not a general-purpose cache: every thumbnail provider asks for the row of a file the listing
     * just returned, so without the map a fifty-tile page issues fifty single-row queries for rows
     * it is holding. Request-scoped, so it cannot go stale across a write.
     *
     * @return array<string, mixed>|null
     */
    public function getByPath(string $relativePath): ?array
    {
        if (isset($this->loaded[$relativePath])) {
            return $this->loaded[$relativePath];
        }

        $connection = $this->resource->getConnection();

        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE), self::LISTING_COLUMNS)
            ->where('path_hash = ?', $this->hash($relativePath))
            ->limit(1);

        $row = $connection->fetchRow($select);

        return $row === false || $row === [] ? null : $row;
    }

    /**
     * What the index already knows about one directory, keyed by hex path hash.
     *
     * Bounded by the directory, which is the unit the indexer works in. This is what makes the
     * cheap pass cheap: with mtime and size in hand, a file whose stat has not moved needs no
     * dimension read at all.
     *
     * @return array<string, array{mtime: int, size: int, width: ?int, height: ?int}>
     */
    public function getDirectorySignatures(string $directory): array
    {
        $connection = $this->resource->getConnection();

        $select = $connection->select()
            ->from(
                $this->resource->getTableName(self::TABLE),
                ['path_hash', 'mtime', 'size', 'width', 'height']
            )
            ->where('directory_hash = ?', $this->hash($directory));

        $signatures = [];
        foreach ($connection->fetchAll($select) as $row) {
            $signatures[(string) $row['path_hash']] = [
                'mtime' => (int) $row['mtime'],
                'size' => (int) $row['size'],
                'width' => $row['width'] === null ? null : (int) $row['width'],
                'height' => $row['height'] === null ? null : (int) $row['height'],
            ];
        }

        return $signatures;
    }

    /**
     * Write a batch of rows, replacing what is there.
     *
     * `insertOnDuplicate` rather than a read-then-write, so a concurrent upload cannot lose a row
     * between the two. The columns listed are the ones the walk owns; `content_hash` and the pHash
     * bands are deliberately absent, so an upload that computed a content hash does not have it
     * erased by the next reindex.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public function upsert(array $rows): void
    {
        $this->loaded = [];

        if ($rows === []) {
            return;
        }

        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName(self::TABLE),
            $rows,
            [
                'directory_hash',
                'path',
                'directory',
                'basename',
                'extension',
                'mime',
                'size',
                'width',
                'height',
                'mtime',
                'is_browsable',
                'indexed_at',
            ]
        );
    }

    /**
     * Forget files that are no longer on disk.
     *
     * Takes the hashes that ARE still there and deletes the rest of the directory, so a file
     * removed outside the admin (FTP, a deploy, another module) does not linger in the listing.
     * Scoped to one directory, so the statement is bounded however large the library is.
     *
     * @param string[] $survivingHashes sha256 hex digests
     */
    public function pruneDirectory(string $directory, array $survivingHashes): int
    {
        $this->loaded = [];

        $connection = $this->resource->getConnection();
        $where = ['directory_hash = ?' => $this->hash($directory)];

        if ($survivingHashes !== []) {
            $where['path_hash NOT IN (?)'] = $survivingHashes;
        }

        return (int) $connection->delete($this->resource->getTableName(self::TABLE), $where);
    }

    /**
     * Drop a directory's rows entirely. Used when the directory itself is gone.
     */
    public function forgetDirectory(string $directory): void
    {
        $this->loaded = [];

        $connection = $this->resource->getConnection();
        $hash = $this->hash($directory);

        $connection->delete($this->resource->getTableName(self::TABLE), ['directory_hash = ?' => $hash]);
        $connection->delete($this->resource->getTableName(self::DIRECTORY_TABLE), ['directory_hash = ?' => $hash]);
    }


    /**
     * Forget one file.
     *
     * Targeted maintenance, so a delete costs one statement rather than a directory walk. Without
     * it the next browse notices the directory's mtime moved and re-reads the whole folder, which
     * on a 5,000 file folder is precisely the cost this index was built to remove.
     */
    public function forgetPath(string $relativePath): void
    {
        $this->loaded = [];

        $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            ['path_hash = ?' => $this->hash($relativePath)]
        );
    }

    /**
     * Follow a file to its new name, keeping everything the index already knows about it.
     *
     * A rename changes the path and therefore the identity, but not the bytes: size, dimensions,
     * mtime and any content hash are all still true. Re-deriving them would mean reading the file
     * again for no new information.
     */
    public function movePath(string $from, string $to): void
    {
        $this->loaded = [];

        $directory = trim((string) dirname($to), '.');
        $directory = $directory === '/' ? '' : ltrim($directory, '/');

        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE),
            [
                'path_hash' => $this->hash($to),
                'directory_hash' => $this->hash($directory),
                'path' => $to,
                'directory' => $directory,
                'basename' => basename($to),
                'indexed_at' => time(),
            ],
            ['path_hash = ?' => $this->hash($from)]
        );
    }

    /**
     * Move a whole subtree, as a prefix update.
     *
     * Not expressed as a list of file moves on purpose: a folder rename over a few thousand assets
     * must not become a few thousand statements, and enumerating the folder to build that list is
     * the walk we are avoiding. Two statements whatever the folder holds.
     *
     * The `directory_hash` cannot be updated in the same expression, because it is a digest of a
     * value being rewritten in the same statement, so the rows are re-hashed afterwards from the
     * paths they now hold.
     */
    public function moveDirectory(string $from, string $to): void
    {
        $this->loaded = [];

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);

        $rewrite = static fn (string $column): \Zend_Db_Expr => new \Zend_Db_Expr(sprintf(
            'CONCAT(%s, SUBSTRING(%s, %d))',
            $connection->quote($to),
            $connection->quoteIdentifier($column),
            strlen($from) + 1
        ));

        // The trailing `/` matters: without it, renaming `hero` also rewrites `hero-banners`.
        foreach ([['path = ?' => $from], ['path LIKE ?' => $from . '/%']] as $where) {
            $connection->update(
                $table,
                ['path' => $rewrite('path'), 'directory' => $rewrite('directory')],
                $where
            );
        }

        // Re-derive the digests from the paths the rows now hold. Bounded by the subtree.
        $select = $connection->select()
            ->from($table, ['entity_id', 'path', 'directory'])
            ->where('path = ?', $to)
            ->orWhere('path LIKE ?', $to . '/%');

        foreach ($connection->fetchAll($select) as $row) {
            $connection->update(
                $table,
                [
                    'path_hash' => $this->hash((string) $row['path']),
                    'directory_hash' => $this->hash((string) $row['directory']),
                ],
                ['entity_id = ?' => (int) $row['entity_id']]
            );
        }

        $connection->delete(
            $this->resource->getTableName(self::DIRECTORY_TABLE),
            ['directory = ?' => $from]
        );
    }

    /**
     * Forget a directory and everything beneath it.
     */
    /**
     * Every indexed path in a directory and everything beneath it.
     *
     * Bounded by the subtree rather than the library, and capped, because the only caller is a
     * destructive action asking "what am I about to affect?" and a merchant deleting a folder of
     * fifty thousand files does not need fifty thousand of them named — reaching the cap is itself
     * the answer. `is_browsable` is deliberately NOT a predicate here: a file the listing hides is
     * still a file that will be deleted, and pretending otherwise is how a check misses the one
     * that mattered.
     *
     * @return string[]
     */
    public function getPathsUnder(string $directory, int $limit = 500): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);

        $select = $connection->select()
            ->from($table, ['path'])
            ->where('path LIKE ?', $this->escapeLike($directory) . '/%')
            ->limit($limit);

        return array_map('strval', $connection->fetchCol($select));
    }

    public function forgetDirectoryTree(string $directory): void
    {
        $this->loaded = [];

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $directories = $this->resource->getTableName(self::DIRECTORY_TABLE);

        foreach ([['path LIKE ?' => $directory . '/%'], ['directory = ?' => $directory]] as $where) {
            $connection->delete($table, $where);
        }

        foreach ([['directory = ?' => $directory], ['directory LIKE ?' => $directory . '/%']] as $where) {
            $connection->delete($directories, $where);
        }
    }


    /**
     * Whether this asset's thumbnail has been generated, failed, or never tried.
     *
     * 0 unknown, 1 generated, 2 failed. The failed state is the one that earns the column: a
     * corrupt or truncated image otherwise gets a fresh decode attempt on every page load for the
     * rest of its life, and the only symptom is a listing that is inexplicably slow.
     */
    /**
     * Set (or clear) the locally stored alt text for a path.
     *
     * Null clears it, which is what happens when the value moves to core: two stores holding a
     * value for the same file is how they start disagreeing.
     */
    public function setLocalTitle(string $relativePath, ?string $title): void
    {
        $this->loaded = [];

        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE),
            ['local_title' => $title],
            ['path_hash = ?' => $this->hash($relativePath)]
        );
    }

    /**
     * Record where an asset's pristine original was preserved.
     *
     * Write-once by contract: {@see getBackup()} answers null only while an asset has never been
     * replaced, and the caller is expected to check before calling this. Recording a second backup
     * would replace a pristine original with an already-edited one, which is the opposite of what
     * the feature is for.
     *
     * @param string $relativePath the asset that was replaced
     * @param string $copyPath    media-relative path the original was moved to
     */
    public function setBackup(string $relativePath, string $copyPath, int $takenAt): void
    {
        $this->loaded = [];

        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE),
            ['original_copy_path' => $copyPath, 'original_copy_at' => $takenAt],
            ['path_hash = ?' => $this->hash($relativePath)]
        );
    }

    /**
     * Where this asset's original is, and when it was preserved, or null if it has never been
     * replaced.
     *
     * @return array{path: string, created_at: int}|null
     */
    public function getBackup(string $relativePath): ?array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE), ['original_copy_path', 'original_copy_at'])
            ->where('path_hash = ?', $this->hash($relativePath))
            ->limit(1);

        $row = $connection->fetchRow($select);
        if (!$row || ($row['original_copy_path'] ?? '') === '' || $row['original_copy_path'] === null) {
            return null;
        }

        return ['path' => (string) $row['original_copy_path'], 'created_at' => (int) $row['original_copy_at']];
    }

    /**
     * Forget an asset's backup pointer, after the backup itself has been consumed or removed.
     *
     * Deliberately separate from deleting the file: a pointer to a file that is gone is worse than
     * no pointer, because Restore then offers an action that cannot succeed.
     */
    public function clearBackup(string $relativePath): void
    {
        $this->loaded = [];

        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE),
            ['original_copy_path' => null, 'original_copy_at' => null],
            ['path_hash = ?' => $this->hash($relativePath)]
        );
    }

    /**
     * Locally stored alt text, keyed by path, for the paths that have any.
     *
     * @param string[] $relativePaths
     * @return array<string, string>
     */
    public function getLocalTitles(array $relativePaths): array
    {
        if ($relativePaths === []) {
            return [];
        }

        $connection = $this->resource->getConnection();

        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->resource->getTableName(self::TABLE), ['path', 'local_title'])
                ->where('path IN (?)', $relativePaths)
                ->where('local_title IS NOT NULL')
                ->where('local_title != ?', '')
        );

        $titles = [];
        foreach ($rows as $row) {
            $titles[(string) $row['path']] = (string) $row['local_title'];
        }

        return $titles;
    }

    /**
     * Set the sha1 of a file's contents.
     *
     * Written on the upload path only. The CLI walk deliberately does not hash every file: reading
     * 50,000 images to fill a column is a different job with a different cost, and pretending
     * otherwise would make a reindex unaffordable. See {@see \Nebula\Media\Model\DuplicateFinder}
     * for what that sparseness means for the answers.
     */
    public function setContentHash(string $relativePath, ?string $contentHash): void
    {
        $this->loaded = [];

        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE),
            ['content_hash' => $contentHash],
            ['path_hash = ?' => $this->hash($relativePath)]
        );
    }

    /**
     * Files with these exact bytes, excluding one path.
     *
     * The exclusion is the file that just arrived: it is indexed and hashed before this runs, so
     * without it every upload reports itself as its own duplicate.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findByContentHash(string $contentHash, string $excludePath): array
    {
        $connection = $this->resource->getConnection();

        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE), ['path', 'basename', 'directory', 'size', 'mtime'])
            ->where('content_hash = ?', $contentHash)
            ->where('path_hash != ?', $this->hash($excludePath))
            ->limit(10);

        return $connection->fetchAll($select);
    }

    /**
     * How much of a directory has ever been hashed.
     *
     * The difference between "no duplicate" and "we have not looked". A folder filled by the CLI
     * walk has `hashed` of zero, and a caller that treats a miss there as an answer is inventing
     * one.
     *
     * @return array{total: int, hashed: int}
     */
    public function hashCoverage(string $directory): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);

        $row = $connection->fetchRow(
            $connection->select()
                ->from($table, [
                    'total' => 'COUNT(*)',
                    'hashed' => new \Zend_Db_Expr('SUM(CASE WHEN content_hash IS NOT NULL THEN 1 ELSE 0 END)'),
                ])
                ->where('directory_hash = ?', $this->hash($directory))
                ->where('is_browsable = ?', 1)
        );

        return [
            'total' => (int) ($row['total'] ?? 0),
            'hashed' => (int) ($row['hashed'] ?? 0),
        ];
    }

    public function getThumbState(string $relativePath): int
    {
        $connection = $this->resource->getConnection();

        $select = $connection->select()
            ->from($this->resource->getTableName(self::TABLE), ['thumb_state'])
            ->where('path_hash = ?', $this->hash($relativePath))
            ->limit(1);

        return (int) $connection->fetchOne($select);
    }

    public function setThumbState(string $relativePath, int $state): void
    {
        $this->loaded = [];

        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE),
            ['thumb_state' => $state],
            ['path_hash = ?' => $this->hash($relativePath)]
        );
    }

    /**
     * Remember when a directory was walked and what its mtime was at the time.
     */
    public function recordDirectory(string $directory, int $sourceMtime, int $fileCount): void
    {
        $this->loaded = [];

        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName(self::DIRECTORY_TABLE),
            [
                'directory_hash' => $this->hash($directory),
                'directory' => $directory,
                'source_mtime' => $sourceMtime,
                'file_count' => $fileCount,
                'indexed_at' => time(),
            ],
            ['directory', 'source_mtime', 'file_count', 'indexed_at']
        );
    }

    /**
     * The directory mtime recorded at the last walk, or null if never walked.
     */
    public function getRecordedMtime(string $directory): ?int
    {
        $connection = $this->resource->getConnection();

        $select = $connection->select()
            ->from($this->resource->getTableName(self::DIRECTORY_TABLE), ['source_mtime'])
            ->where('directory_hash = ?', $this->hash($directory))
            ->limit(1);

        // CAST FIRST. `fetchOne()` is DECLARED as returning a string and actually returns `false`
        // when there is no row, so a strict `=== ''` on the raw value never fires. The comment
        // that used to be here said the `=== false` branch was dead code the analyser was right to
        // flag; the analyser was reading the declared type and the declared type is a lie.
        //
        // It was harmless here only by luck: `(int) false` is 0, every caller compares against a
        // real mtime, and 0 never matches one — so an unrecorded directory read as "stale" and got
        // walked, which is the correct outcome for the wrong reason. A directory legitimately
        // recorded with mtime 0 must read as "never recorded" anyway, since 0 is not a freshness signal worth trusting.
        $value = (string) $connection->fetchOne($select);

        return $value === '' ? null : (int) $value;
    }

    /**
     * How many assets are indexed, and when the index last moved. For the freshness panel.
     *
     * @return array{assets: int, directories: int, indexed_at: int}
     */
    public function getSummary(): array
    {
        $connection = $this->resource->getConnection();
        $assets = $this->resource->getTableName(self::TABLE);
        $directories = $this->resource->getTableName(self::DIRECTORY_TABLE);

        return [
            'assets' => (int) $connection->fetchOne(
                $connection->select()->from($assets, ['COUNT(*)'])->where('is_browsable = ?', 1)
            ),
            'directories' => (int) $connection->fetchOne(
                $connection->select()->from($directories, ['COUNT(*)'])
            ),
            'indexed_at' => (int) $connection->fetchOne(
                $connection->select()->from($directories, ['MAX(indexed_at)'])
            ),
        ];
    }
}
