<?php

declare(strict_types=1);

namespace Nebula\Media\Model;

use InvalidArgumentException;
use Magento\Cms\Helper\Wysiwyg\Images;
use Magento\Cms\Model\Wysiwyg\Images\Storage;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\DriverInterface;
use Psr\Log\LoggerInterface;
use Nebula\Media\Model\Index\MediaIndexer;
use Nebula\Media\Model\ResourceModel\AssetIndex;
use Nebula\Media\Model\ResourceModel\PathAlias;
use Nebula\Media\Model\Usage\MediaUsagePool;
use Throwable;

/**
 * Backend media browser facade for the Nebula media picker.
 *
 * Wraps Magento's WYSIWYG image storage to list directories/files, build the
 * folder tree and breadcrumbs, and handle upload / create-directory / delete
 * for the Nebula admin media picker UI. All client-supplied path identifiers
 * are resolved relative to the configured media storage root.
 *
 * Two different id encodings arrive here from the client and they are not
 * interchangeable. **Directory ids** are `Images::convertPathToId()` and resolve
 * through `resolvePath()`. **File ids** are a plain `base64_encode()` of the
 * media-relative path and resolve through `resolveFilePath()`. Parameters are
 * named `$pathId` and `$fileId` accordingly; a method taking `$pathId` will not
 * accept a file id and vice versa.
 */
class MediaPicker
{
    /** @var string Sentinel id representing the media storage root node. */
    public const ROOT_ID = '__root__';

    private const OPERATION_DELETE = 'delete';
    private const OPERATION_MOVE = 'move';
    private const OPERATION_RENAME = 'rename';

    /** @var \Magento\Framework\Filesystem\DriverInterface|null Media directory driver, resolved once. */
    private ?DriverInterface $driver = null;


    /**
     * @param \Magento\Cms\Helper\Wysiwyg\Images $imagesHelper
     * @param \Magento\Cms\Model\Wysiwyg\Images\Storage $storage
     * @param \Magento\Framework\Filesystem $filesystem
     * @param \Nebula\Media\Model\AllowedMediaFolders $allowedFolders
     * @param \Nebula\Media\Model\MediaPathSubscriberPool $pathSubscribers
     * @param \Nebula\Media\Model\ResourceModel\AssetIndex $assetIndex
     * @param \Nebula\Media\Model\Index\MediaIndexer $mediaIndexer
     * @param \Nebula\Media\Model\MediaThumbnailPool $thumbnails
     * @param \Nebula\Media\Model\CoreAssetMetadata $coreMetadata
     * @param \Psr\Log\LoggerInterface $logger
     */
    public function __construct(
        private readonly Images $imagesHelper,
        private readonly Storage $storage,
        private readonly Filesystem $filesystem,
        private readonly AllowedMediaFolders $allowedFolders,
        private readonly MediaPathSubscriberPool $pathSubscribers,
        private readonly AssetIndex $assetIndex,
        private readonly MediaIndexer $mediaIndexer,
        private readonly MediaThumbnailPool $thumbnails,
        private readonly CoreAssetMetadata $coreMetadata,
        private readonly MediaUsagePool $usagePool,
        private readonly PathAlias $pathAlias,
        private readonly AssetMetadataWriter $metadataWriter,
        private readonly DuplicateFinder $duplicateFinder,
        private readonly TrashBin $trashBin,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * The media directory's own driver, not the concrete local one.
     *
     * Taken from the directory rather than injected as `Driver\File` so a store on remote
     * storage (S3, Azure) gets the driver its media directory is actually configured with.
     * A concrete binding here reads the local disk on a store whose media lives elsewhere,
     * which fails silently rather than loudly.
     */
    private function driver(): DriverInterface
    {
        if ($this->driver === null) {
            $this->driver = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA)->getDriver();
        }

        return $this->driver;
    }

    /**
     * Build the picker payload (current folder, breadcrumbs, sub-folders, files).
     *
     * @param string|null $pathId
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function getContents(?string $pathId = null, ?ListingView $view = null): array
    {
        $view ??= ListingView::all();
        $path = $this->resolvePath($pathId);
        $relativeDirectory = ltrim($this->toRelativePath($path), '/');

        // Checked HERE, against config, and not left to `is_browsable` on the rows.
        //
        // Measuring this exit criterion is what found it. A listing of `downloadable/files` or
        // `customer` already came back empty, so nothing leaked — but only because every row in
        // those folders carries `is_browsable = 0`, and that flag is baked at INDEX time from the
        // allowed-folder config. Narrow the config without reindexing and the flag is stale: rows
        // indexed while a folder was allowed stay browsable after it stops being, and the listing
        // serves a folder the configuration now forbids.
        //
        // Every write path already asked this. Only the read path trusted the data.
        if (!$this->allowedFolders->isListable($relativeDirectory)) {
            // Same wording as the write refusal, so a probe cannot tell "denied" from "absent" and
            // map the media tree by the difference.
            throw new LocalizedException(__('The requested media path is invalid.'));
        }

        // One syscall before serving, and the reason "I uploaded on the product page and the media
        // manager cannot see it" is not a support ticket. A directory's mtime moves when an entry
        // is added or removed, so this catches every change that alters the LISTING without
        // walking anything. A file edited in place does not move it, which is what the periodic
        // reindex is for.
        $fresh = $this->ensureDirectoryIndexed($relativeDirectory);

        // The count comes back under the same predicates as the page, in the same request, so the
        // pager can never promise a page the query will not produce.
        $total = $this->assetIndex->getPage($relativeDirectory, ListingView::of(1, 0, $view->search, 'name', 'asc', $view->kind))['total'];

        // Clamp rather than return an empty page. Deleting the last file on page 4 of 4 should
        // land the user on the new last page, not on a blank grid with no way back except the
        // pager they can no longer see.
        $lastPage = $view->limit > 0 ? max(1, (int) ceil($total / $view->limit)) : 1;
        $page = min($view->page, $lastPage);

        $result = $this->assetIndex->getPage(
            $relativeDirectory,
            ListingView::of($page, $view->limit, $view->search, $view->sort, $view->direction, $view->kind)
        );

        // One query each for the whole page, not one per row, and only for paths core can hold.
        $paths = array_column($result['files'], 'path');
        $metadata = $this->coreMetadata->forPaths($paths);
        $localTitles = $this->assetIndex->getLocalTitles($paths);

        return [
            'currentPath' => $this->buildDirectoryData($path),
            'breadcrumbs' => $this->buildBreadcrumbs($path),
            'directories' => $this->buildDirectoryEntries($path),
            'files' => array_map(
                fn (array $row) => $this->buildFileDataFromRow(
                    $row,
                    $metadata[$row['path']] ?? null,
                    $localTitles[$row['path']] ?? null
                ),
                $result['files']
            ),
            'pagination' => [
                'page' => $page,
                'limit' => $view->limit,
                'total' => $result['total'],
                'search' => $view->search,
                'sort' => $view->sort,
                'direction' => $view->direction,
            ],
            'freshness' => $fresh,
        ];
    }

    /**
     * Bring one directory's rows up to date if the filesystem has moved under them.
     *
     * Synchronous and scoped to the folder being browsed, which is what makes it affordable: the
     * cost is one `stat()` when nothing changed, and one directory walk when something did. The
     * alternative — trusting the last CLI run — means an upload made anywhere else in Magento is
     * invisible here until a cron fires, and "the file I just added is not in the library" is the
     * fastest way to lose trust in an index.
     *
     * @return array{indexed: bool, assets: int, indexedAt: int, rescanned: bool}
     */
    private function ensureDirectoryIndexed(string $relativeDirectory): array
    {
        $rescanned = false;

        if ($relativeDirectory !== '') {
            try {
                $media = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
                $sourceMtime = (int) ($media->stat($relativeDirectory)['mtime'] ?? 0);

                if ($sourceMtime > 0 && $this->assetIndex->getRecordedMtime($relativeDirectory) !== $sourceMtime) {
                    $this->mediaIndexer->indexDirectory($media, $relativeDirectory);
                    $rescanned = true;
                }
            } catch (Throwable $exception) {
                // A stale listing is better than no listing. The freshness panel reports what the
                // index knows and when, so the merchant can see it is behind and reindex.
                $this->logger->warning(
                    'Nebula media freshness check failed for "' . $relativeDirectory . '": ' . $exception->getMessage()
                );
            }
        }

        $summary = $this->assetIndex->getSummary();

        return [
            'indexed' => $summary['directories'] > 0,
            'assets' => $summary['assets'],
            'indexedAt' => $summary['indexed_at'],
            'rescanned' => $rescanned,
        ];
    }

    /**
     * Build the full directory tree starting at the storage root.
     *
     * @return array<int, array<string, mixed>>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function getTree(): array
    {
        return [$this->buildTree($this->imagesHelper->getStorageRoot())];
    }

    /**
     * Upload an image (or, for a file listing, a PDF) into the given folder and return the new file plus listing.
     *
     * @param string|null $pathId
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function upload(?string $pathId = null, ?ListingView $view = null): array
    {
        $path = $this->resolvePath($pathId);
        $uploaded = $this->storage->uploadFile($path, $view?->kind === ListingView::KIND_FILE ? 'file' : 'image');
        $fileName = isset($uploaded['file']) ? (string) $uploaded['file'] : '';

        if ($fileName === '') {
            throw new LocalizedException(__('The uploaded file name is missing.'));
        }

        // The listing rebuild below re-reads the folder, which is what puts the new file in the
        // index. Hash it after that, so there is a row to hash against.
        $contents = $this->getContents($pathId, $view);

        $relativePath = ltrim($this->toRelativePath($path), '/') . '/' . $fileName;
        $relativePath = ltrim($relativePath, '/');

        // sha1 over bytes that were just written, so the read is warm and the column is indexed.
        // The upload has ALREADY happened at this point and is not undone by a duplicate: telling
        // a merchant "this is a copy of X" and letting them decide is a different thing from
        // refusing their upload on a guess, and the file is theirs either way.
        $duplicate = DuplicateVerdict::unknown();
        $contentHash = $this->duplicateFinder->hash($relativePath);

        if ($contentHash !== null) {
            $this->assetIndex->setContentHash($relativePath, $contentHash);
            $duplicate = $this->duplicateFinder->find(
                $contentHash,
                dirname($relativePath),
                $relativePath
            );
        }

        return [
            'file' => $this->findFileByName($path, $fileName),
            'contents' => $contents,
            'duplicate' => $duplicate->toArray(),
        ];
    }

    /**
     * Create a sub-directory under the given folder and return the refreshed tree.
     *
     * @param string|null $pathId
     * @param string $name
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function createDirectory(?string $pathId, string $name, ?ListingView $view = null): array
    {
        $path = $this->resolvePath($pathId);
        $result = $this->storage->createDirectory($name, $path);
        $directoryPath = isset($result['path']) ? (string) $result['path'] : '';

        if ($directoryPath === '') {
            throw new LocalizedException(__('The new directory path is missing.'));
        }

        return [
            'directory' => $this->buildDirectoryData($directoryPath),
            'contents' => $this->getContents($pathId, $view),
            'tree' => $this->getTree(),
        ];
    }

    /**
     * Delete a media file identified by its (base64) id and return the listing.
     *
     * @param string $fileId
     * @param string|null $pathId
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function deleteFile(string $fileId, ?string $pathId = null, ?ListingView $view = null): array
    {
        $absolutePath = $this->resolveFilePath($fileId);
        $relativePath = $this->toSubscriberPath($absolutePath);

        $this->assertUnused([$relativePath], self::OPERATION_DELETE);

        $this->storage->deleteFile($absolutePath);

        // Targeted, so a delete costs one statement. The directory's mtime has just moved, so
        // without re-stamping it the next browse would decide the folder had drifted and re-read
        // all of it — the exact cost the index exists to remove.
        $this->assetIndex->forgetPath($relativePath);
        $this->restampDirectory(dirname($relativePath));

        // After the bytes are gone, never before: a subscriber must not be told about a delete
        // that then fails.
        $this->pathSubscribers->deleted([$relativePath]);

        return [
            'contents' => $this->getContents($pathId, $view),
        ];
    }

    /**
     * Move one or more files into another folder.
     *
     * The workflow gap this closes: the picker could rename a file for two releases and could not
     * put it anywhere else, so reorganising a library meant downloading and re-uploading, which
     * loses every reference to it.
     *
     * All-or-nothing: the guard runs over the whole selection before a single file is touched.
     * Moving four of six and reporting a failure leaves a merchant with a half-tidied folder and no
     * clear way back.
     *
     * @param string[] $fileIds
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    public function moveFiles(
        array $fileIds,
        ?string $targetPathId,
        ?string $pathId = null,
        ?ListingView $view = null
    ): array {
        if ($fileIds === []) {
            throw new LocalizedException(__('Select at least one file to move.'));
        }

        $targetDirectory = $this->resolvePath($targetPathId);
        $this->assertDirectoryAllowed($targetDirectory);

        // Resolve and validate everything first. A traversal id or a file in a folder the merchant
        // may not write to must stop the whole operation, not the file it happens to reach.
        $plan = [];

        foreach ($fileIds as $fileId) {
            $source = $this->resolveFilePath((string) $fileId);
            $this->assertDirectoryAllowed(dirname($source));

            if (!$this->driver()->isExists($source)) {
                throw new LocalizedException(__('The requested file is invalid.'));
            }

            $basename = basename($source);
            $target = $targetDirectory . '/' . $basename;

            if ($target === $source) {
                throw new LocalizedException(__('"%1" is already in that folder.', $basename));
            }

            if ($this->driver()->isExists($target)) {
                throw new LocalizedException(
                    __('A file named "%1" already exists in the destination folder.', $basename)
                );
            }

            $plan[] = [
                'source' => $source,
                'target' => $target,
                'from' => $this->toSubscriberPath($source),
                'to' => $this->toSubscriberPath($target),
            ];
        }

        $this->assertUnused(array_column($plan, 'from'), self::OPERATION_MOVE);

        $moves = [];
        $touchedDirectories = [];

        foreach ($plan as $step) {
            $this->driver()->rename($step['source'], $step['target']);

            // The bytes did not change, only the location, so everything the index knows about the
            // file stays true. Targeted, so a move of six files costs six statements rather than a
            // re-walk of two folders.
            $this->assetIndex->movePath($step['from'], $step['to']);
            $this->pathAlias->record($step['from'], $step['to']);

            $touchedDirectories[dirname($step['from'])] = true;
            $touchedDirectories[dirname($step['to'])] = true;

            $moves[] = ['from' => $step['from'], 'to' => $step['to']];
        }

        // Both ends drifted: an entry left one folder and arrived in another, so both mtimes have
        // moved and both would otherwise be re-read on the next browse.
        foreach (array_keys($touchedDirectories) as $directory) {
            $this->restampDirectory($directory);
        }

        // After the bytes are moved, never before. A subscriber told about a move that then fails
        // has rewritten its rows to point at a file that is not there.
        //
        // Free's own thumbnail cache needs no purge here, and that is a property of its key rather
        // than an oversight: the key includes the path, so a moved file simply misses and
        // regenerates. Pro's derivatives are path-keyed rows and follow through this call.
        $this->pathSubscribers->moved($moves);

        return [
            'moved' => count($moves),
            'tree' => $this->getTree(),
            'contents' => $this->getContents($pathId, $view),
        ];
    }

    /**
     * Save alt text for one file, and hand back the row so the panel shows what was stored.
     *
     * Returns the rebuilt file rather than an acknowledgement, because where the value LANDED
     * decides what the panel should now show: core's title beats the local column on read, so a
     * write that fell back to local while core held a different value would otherwise leave the
     * merchant looking at a field that disagrees with what they just typed.
     *
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    public function saveAltText(string $fileId, string $altText): array
    {
        $absolutePath = $this->resolveFilePath($fileId);
        $this->assertDirectoryAllowed(dirname($absolutePath));

        if (!$this->driver()->isExists($absolutePath)) {
            throw new LocalizedException(__('The requested file is invalid.'));
        }

        $relativePath = $this->toSubscriberPath($absolutePath);

        $this->metadataWriter->saveAltText($relativePath, $altText);

        $row = $this->assetIndex->getByPath($relativePath);

        if ($row === null) {
            throw new LocalizedException(__('The requested file is invalid.'));
        }

        return [
            'file' => $this->buildFileDataFromRow(
                $row,
                $this->coreMetadata->forPaths([$relativePath])[$relativePath] ?? null,
                $this->assetIndex->getLocalTitles([$relativePath])[$relativePath] ?? null
            ),
        ];
    }

    /**
     * Move files to the trash, where they can be got back.
     *
     * Refused like a permanent delete: a trashed file is gone from every page that shows it.
     *
     * @param string[] $fileIds
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    public function trashFiles(array $fileIds, ?string $pathId = null, ?ListingView $view = null): array
    {
        if ($fileIds === []) {
            throw new LocalizedException(__('Select at least one file to delete.'));
        }

        $paths = [];

        foreach ($fileIds as $fileId) {
            $absolutePath = $this->resolveFilePath((string) $fileId);
            $this->assertDirectoryAllowed(dirname($absolutePath));
            $paths[] = $this->toSubscriberPath($absolutePath);
        }

        $this->assertUnused($paths, self::OPERATION_DELETE);

        $batchId = date('YmdHis') . bin2hex(random_bytes(2));
        $trashed = $this->trashBin->trash($paths, $batchId);

        $directories = [];
        foreach ($paths as $path) {
            $directories[dirname($path)] = true;
        }
        foreach (array_keys($directories) as $directory) {
            $this->restampDirectory($directory);
        }

        // Subscribers are told these paths are gone, because from every other module's point of
        // view they are: nothing outside this class knows the trash exists, and a subscriber that
        // treated a trashed file as present would keep serving a URL that 404s.
        $this->pathSubscribers->deleted($paths);

        return [
            'trashed' => $trashed,
            'batchId' => $batchId,
            'warnings' => [],
            'contents' => $this->getContents($pathId, $view),
        ];
    }

    /**
     * Put a trashed batch back, and say what could not go.
     *
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    public function restoreTrash(string $batchId, ?string $pathId = null, ?ListingView $view = null): array
    {
        $result = $this->trashBin->restore($batchId);

        // The restored files are on disk and not in the index. Rather than reindex their folders
        // one by one, let the freshness check do it: the directory mtimes moved when the files
        // arrived, so the next browse re-reads exactly the folders that changed.
        return [
            'restored' => $result['restored'],
            'blocked' => $result['blocked'],
            'tree' => $this->getTree(),
            'contents' => $this->getContents($pathId, $view),
        ];
    }

    /**
     * Refuse an operation that would break a reference, or whose references could not be checked.
     *
     * @param string[] $relativePaths
     * @param self::OPERATION_* $operation
     * @throws LocalizedException
     */
    private function assertUnused(array $relativePaths, string $operation): void
    {
        $report = $this->usagePool->findUsages($relativePaths);

        // A file core never indexed only stops a move: its content was still searched.
        $blocked = $operation === self::OPERATION_MOVE
            ? $report->hasBlockingUsages()
            : !$report->searched || $report->usages !== [];

        if (!$blocked) {
            return;
        }

        if ($report->usages === []) {
            $problems = implode(' ', $report->problems);

            throw new LocalizedException(match ($operation) {
                self::OPERATION_DELETE => __('Cannot delete: %1', $problems),
                self::OPERATION_MOVE => __('Cannot move: %1', $problems),
                self::OPERATION_RENAME => __('Cannot rename: %1', $problems),
            });
        }

        $found = $report->all();

        // Name the first few rather than a count, so the merchant can open them.
        $named = implode(', ', array_slice(array_map(static fn ($usage) => $usage->describe(), $found), 0, 3));
        $more = count($found) > 3 ? __(' and %1 more', count($found) - 3) : '';

        throw new LocalizedException(match ($operation) {
            self::OPERATION_DELETE => __(
                'Cannot delete: still used in %1%2. Remove the references first.',
                $named,
                $more
            ),
            self::OPERATION_MOVE => __(
                'Cannot move: still used in %1%2. Moving would break those references.',
                $named,
                $more
            ),
            self::OPERATION_RENAME => __(
                'Cannot rename: still used in %1%2. Renaming would break those references.',
                $named,
                $more
            ),
        });
    }

    /**
     * Every file below a folder, read from disk: the listing index can lag behind it.
     *
     * @return string[] media-relative paths
     */
    private function filesUnder(string $relativeDirectory): array
    {
        $driver = $this->driver();
        $directory = rtrim($this->imagesHelper->getStorageRoot(), '/') . '/' . $relativeDirectory;

        if (!$driver->isDirectory($directory)) {
            return [];
        }

        $files = array_filter($driver->readDirectoryRecursively($directory), [$driver, 'isFile']);

        return array_values(array_map(fn (string $path): string => $this->toSubscriberPath($path), $files));
    }

    /**
     * Delete a sub-directory (and its contents) and return the refreshed tree + parent listing.
     *
     * @param string|null $pathId
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function deleteDirectory(?string $pathId, ?ListingView $view = null): array
    {
        $path = $this->resolvePath($pathId);
        $this->assertNotRoot($path);

        $parentPath = dirname($path);
        $relativeDirectory = $this->toSubscriberPath($path);

        // A folder delete is the destructive action with the widest blast radius, so it is checked
        // against the same sources as a single file — before the bytes go, not after.
        $this->assertUnused($this->filesUnder($relativeDirectory), self::OPERATION_DELETE);

        $this->storage->deleteDirectory($path);

        $this->assetIndex->forgetDirectoryTree($relativeDirectory);
        $this->restampDirectory(dirname($relativeDirectory));

        $this->pathSubscribers->directoryDeleted($relativeDirectory);

        return [
            'tree' => $this->getTree(),
            'contents' => $this->getContents($this->toPathId($parentPath), $view),
        ];
    }

    /**
     * Rename a sub-directory (within its parent) and return the refreshed tree + new listing.
     *
     * @param string|null $pathId
     * @param string $newName
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function renameDirectory(?string $pathId, string $newName, ?ListingView $view = null): array
    {
        $path = $this->resolvePath($pathId);
        $this->assertNotRoot($path);
        $this->assertDirectoryAllowed($path);

        if (!$this->driver()->isExists($path)) {
            throw new LocalizedException(__('The requested folder is invalid.'));
        }

        $parentPath = dirname($path);
        $sanitizedName = $this->sanitizeDirectoryName($newName);
        $target = $parentPath . '/' . $sanitizedName;

        // The destination is checked too: the allow pattern is per path, not per parent, so a
        // rename could otherwise walk a folder out of an allowed subtree into a denied one.
        $this->assertDirectoryAllowed($target);

        if ($target !== $path) {
            if ($this->driver()->isExists($target)) {
                throw new LocalizedException(__('A folder named "%1" already exists here.', $sanitizedName));
            }

            $this->assertUnused($this->filesUnder($this->toSubscriberPath($path)), self::OPERATION_RENAME);

            $this->driver()->rename($path, $target);

            $fromRelative = $this->toSubscriberPath($path);
            $toRelative = $this->toSubscriberPath($target);

            $this->assetIndex->moveDirectory($fromRelative, $toRelative);

            $this->pathSubscribers->directoryMoved($fromRelative, $toRelative);
        }

        return [
            'tree' => $this->getTree(),
            'directory' => $this->buildDirectoryData($target),
            'contents' => $this->getContents($this->toPathId($target), $view),
        ];
    }

    /**
     * Rename a media file (within its folder), preserving its original extension.
     *
     * @param string $fileId
     * @param string $newName
     * @param string|null $pathId
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function renameFile(
        string $fileId,
        string $newName,
        ?string $pathId = null,
        ?ListingView $view = null
    ): array {
        $absolutePath = $this->resolveFilePath($fileId);
        $directory = dirname($absolutePath);
        $this->assertDirectoryAllowed($directory);

        if (!$this->driver()->isExists($absolutePath)) {
            throw new LocalizedException(__('The requested file is invalid.'));
        }

        $extension = strtolower((string) pathinfo($absolutePath, PATHINFO_EXTENSION));
        $sanitizedName = $this->sanitizeFileName($newName, $extension);
        $target = $directory . '/' . $sanitizedName;

        if ($target !== $absolutePath) {
            if ($this->driver()->isExists($target)) {
                throw new LocalizedException(__('A file named "%1" already exists in this folder.', $sanitizedName));
            }

            $this->assertUnused([$this->toSubscriberPath($absolutePath)], self::OPERATION_RENAME);

            $this->driver()->rename($absolutePath, $target);

            $from = $this->toSubscriberPath($absolutePath);
            $to = $this->toSubscriberPath($target);

            // The bytes did not change, only the name, so everything the index knows stays true.
            $this->assetIndex->movePath($from, $to);
            $this->restampDirectory(dirname($to));

            $this->pathSubscribers->moved([['from' => $from, 'to' => $to]]);
        }

        return [
            // The file's own directory, not `resolvePath($pathId)`. They are normally the same,
            // but `$pathId` is a client-supplied hint about which folder the UI is looking at,
            // and when it disagrees with the file the lookup used to search the wrong folder and
            // throw "The uploaded file could not be loaded." on a rename that in fact succeeded.
            'file' => $this->findFileByName($directory, $sanitizedName),
            'contents' => $this->getContents($pathId, $view),
        ];
    }


    /**
     * Record a directory's current mtime after we changed it ourselves.
     *
     * Every write in this class moves the containing directory's mtime, which is the signal the
     * freshness check uses to decide a folder has drifted and must be re-read. Since the index was
     * just updated in the same request, leaving the recorded mtime behind would make the very next
     * browse walk a folder we already know is correct — turning each delete into a full directory
     * read on exactly the libraries where that hurts.
     */
    private function restampDirectory(string $relativeDirectory): void
    {
        $relativeDirectory = trim($relativeDirectory, '.');
        $relativeDirectory = $relativeDirectory === '/' ? '' : ltrim($relativeDirectory, '/');

        if ($relativeDirectory === '') {
            return;
        }

        try {
            $media = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
            $mtime = (int) ($media->stat($relativeDirectory)['mtime'] ?? 0);
            $count = $this->assetIndex->getPage($relativeDirectory, ListingView::of(1, 0, '', 'name', 'asc', ListingView::KIND_ANY))['total'];

            $this->assetIndex->recordDirectory($relativeDirectory, $mtime, $count);
        } catch (Throwable $exception) {
            // Worst case the next browse re-reads the folder, which is correct but slower.
            $this->logger->warning(
                'Nebula media could not re-stamp "' . $relativeDirectory . '": ' . $exception->getMessage()
            );
        }
    }

    /**
     * An absolute path as a subscriber sees it: media-relative, no leading slash.
     *
     * Subscribers store paths the way the rest of Magento does (`wysiwyg/campaign/hero.jpg`),
     * never as absolute filesystem paths, so the conversion happens once here rather than in
     * every subscriber.
     *
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function toSubscriberPath(string $absolutePath): string
    {
        return ltrim($this->toRelativePath($absolutePath), '/');
    }

    /**
     * Build a safe, single-segment file name with the original extension enforced.
     *
     * Strips any path/traversal segments and illegal characters, and ignores any
     * extension the user typed so the stored format (and mime) can't be changed.
     *
     * @param string $newName
     * @param string $originalExtension
     * @return string
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function sanitizeFileName(string $newName, string $originalExtension): string
    {
        $base = pathinfo(str_replace(['\\', '/'], '', trim($newName)), PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^A-Za-z0-9_\- ]+/', '', $base));

        if ($base === '') {
            throw new LocalizedException(__('Please provide a valid file name.'));
        }

        return $originalExtension === '' ? $base : $base . '.' . $originalExtension;
    }

    /**
     * Build a safe, single-segment directory name (no extension, no separators).
     *
     * @param string $newName
     * @return string
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function sanitizeDirectoryName(string $newName): string
    {
        $base = basename(str_replace(['\\', '/'], '', trim($newName)));
        $base = trim((string) preg_replace('/[^A-Za-z0-9_\- ]+/', '', $base));

        if ($base === '' || $base === '.' || $base === '..') {
            throw new LocalizedException(__('Please provide a valid folder name.'));
        }

        return $base;
    }

    /**
     * Guard against modifying the storage root itself.
     *
     * @param string $path
     * @return void
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function assertNotRoot(string $path): void
    {
        $root = rtrim(str_replace('\\', '/', $this->imagesHelper->getStorageRoot()), '/');
        if (rtrim(str_replace('\\', '/', $path), '/') === $root) {
            throw new LocalizedException(__('The root media folder cannot be modified.'));
        }
    }

    /**
     * Refuse to touch a folder the media browser is not allowed to manage.
     *
     * Every operation that goes through `Storage` already inherits this check, privately.
     * The two rename methods talk to the driver directly, so they have to ask for it. The
     * message deliberately does not distinguish "denied" from "does not exist", so a probe
     * cannot map the media tree.
     *
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function assertDirectoryAllowed(string $absoluteDirectory): void
    {
        if (!$this->allowedFolders->isAllowedAbsolute($absoluteDirectory)) {
            throw new LocalizedException(__('The requested media path is invalid.'));
        }
    }

    /**
     * Recursively build a directory tree node and its children.
     *
     * @param string $path
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function buildTree(string $path): array
    {
        $node = $this->buildDirectoryData($path);
        $children = [];

        foreach ($this->storage->getDirsCollection($path) as $directory) {
            $directoryPath = (string) $directory->getFilename();
            $children[] = $this->buildTree($directoryPath);
        }

        $node['children'] = $children;

        return $node;
    }

    /**
     * Build the immediate sub-directory entries for a folder.
     *
     * @param string $path
     * @return array<int, array<string, mixed>>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function buildDirectoryEntries(string $path): array
    {
        $directories = [];

        foreach ($this->storage->getDirsCollection($path) as $directory) {
            $directories[] = $this->buildDirectoryData((string) $directory->getFilename());
        }

        return $directories;
    }

    /**
     * One listing row as the client consumes it.
     *
     * Replaces the DataObject path entirely. The old one came from
     * `Storage::getFilesCollection()`, which reached this point only after reading every byte of
     * every image in the folder to learn its dimensions; those numbers are columns now, so a page
     * of twelve tiles costs one indexed query and no file access at all.
     *
     * @param array<string, mixed> $row
     * @param array{title: ?string, description: ?string}|null $coreMetadata
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function buildFileDataFromRow(array $row, ?array $coreMetadata = null, ?string $localTitle = null): array
    {
        $relativePath = (string) $row['path'];
        $name = (string) $row['basename'];
        $fileUrl = rtrim($this->imagesHelper->getBaseUrl(), '/') . '/' . ltrim($relativePath, '/');
        $isFile = in_array((string) ($row['extension'] ?? ''), MediaIndexer::FILE_EXTENSIONS, true);

        return [
            'id' => base64_encode($relativePath),
            'name' => $name,
            'shortName' => $this->shortName($name),
            'relativePath' => '/' . ltrim($relativePath, '/'),
            'url' => $fileUrl,
            // Null is a legitimate answer from the pool: the grid falls back to the full image,
            // which is heavy but correct, rather than rendering a broken tile.
            'thumbUrl' => $isFile ? null : ($this->thumbnails->getThumbnailUrl($relativePath) ?? $fileUrl),
            'kind' => $isFile ? ListingView::KIND_FILE : ListingView::KIND_IMAGE,
            'width' => (int) ($row['width'] ?? 0),
            'height' => (int) ($row['height'] ?? 0),
            'size' => (int) ($row['size'] ?? 0),
            'mimeType' => (string) ($row['mime'] ?? ''),
            // What a merchant already wrote about this asset. Core's row wins where core HAS one,
            // because a value curated in Magento's own gallery UI must not be silently overridden.
            // The local column fills the gap rather than competing with it: core refuses whole
            // parts of the media tree, and has nothing at all for files its synchronisation has
            // not seen, which on a Nebula install is most of them. Absent from both means nobody
            // has described it and the picker keeps deriving alt text from the file name.
            'altText' => $coreMetadata['title'] ?? $localTitle,
            'description' => $coreMetadata['description'] ?? null,
        ];
    }

    /**
     * The truncated label a tile shows, matching what Magento's collection used to supply.
     */
    private function shortName(string $name): string
    {
        return mb_strlen($name) <= 20 ? $name : mb_substr($name, 0, 20) . '...';
    }

    /**
     * Build the metadata payload describing a single directory.
     *
     * @param string $path
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function buildDirectoryData(string $path): array
    {
        // Compare normalised, not raw. `getStorageRoot()` can come back with a trailing slash or
        // with backslashes, and a strict comparison against the raw value then misses the root
        // and labels it with `basename()`, which is "media".
        $root = rtrim(str_replace('\\', '/', $this->imagesHelper->getStorageRoot()), '/');
        $isRoot = rtrim(str_replace('\\', '/', $path), '/') === $root;

        return [
            'id' => $this->toPathId($path),
            'name' => $isRoot ? 'Media' : basename($path),
            'relativePath' => $this->toRelativePath($path),
            // Whether a merchant may WRITE here, which is not the same as whether they may look.
            // The tree shows ancestors of the allowed folders so the allowed ones are reachable —
            // the media root itself is the obvious case — and those ancestors accept nothing.
            //
            // Without this the UI offers every folder it can display as a move destination, the
            // server refuses with "The requested media path is invalid", and the merchant is told
            // their path is invalid about a folder the same screen just drew them. A destination
            // that cannot work should not be offered.
            'writable' => $this->allowedFolders->isAllowedAbsolute($path),
        ];
    }

    /**
     * Build the breadcrumb trail from the storage root down to the given folder.
     *
     * @param string $path
     * @return array<int, array<string, mixed>>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function buildBreadcrumbs(string $path): array
    {
        $breadcrumbs = [
            [
                'id' => self::ROOT_ID,
                'name' => 'Media',
                'relativePath' => '/',
            ],
        ];

        $relativePath = trim($this->toRelativePath($path), '/');
        if ($relativePath === '') {
            return $breadcrumbs;
        }

        $currentPath = $this->imagesHelper->getStorageRoot();
        foreach (explode('/', $relativePath) as $segment) {
            if ($segment === '') {
                continue;
            }

            $currentPath = rtrim($currentPath, '/') . '/' . $segment;
            $breadcrumbs[] = [
                'id' => $this->toPathId($currentPath),
                'name' => $segment,
                'relativePath' => $this->toRelativePath($currentPath),
            ];
        }

        return $breadcrumbs;
    }

    /**
     * Resolve a client path id to an absolute filesystem path under the root.
     *
     * @param string|null $pathId
     * @return string
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function resolvePath(?string $pathId): string
    {
        if ($pathId === null || $pathId === '' || $pathId === self::ROOT_ID) {
            return $this->imagesHelper->getStorageRoot();
        }

        try {
            return $this->imagesHelper->convertIdToPath($pathId);
        } catch (InvalidArgumentException $exception) {
            throw new LocalizedException(__('The requested media path is invalid.'), $exception);
        }
    }

    /**
     * Convert an absolute path to its storage path id (root maps to ROOT_ID).
     *
     * @param string $path
     * @return string
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function toPathId(string $path): string
    {
        $pathId = $this->imagesHelper->convertPathToId($path);

        return $pathId === '' ? self::ROOT_ID : $pathId;
    }

    /**
     * Convert an absolute path to a media-root-relative path (leading slash).
     *
     * @param string $path
     * @return string
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function toRelativePath(string $path): string
    {
        $root = rtrim($this->imagesHelper->getStorageRoot(), '/');
        $normalizedPath = str_replace('\\', '/', $path);
        $normalizedRoot = str_replace('\\', '/', $root);
        $relativePath = ltrim(substr($normalizedPath, strlen($normalizedRoot)), '/');

        return $relativePath === '' ? '/' : '/' . $relativePath;
    }

    /**
     * Metadata for a file that was just written, by name, within a folder.
     *
     * Serves the upload and rename responses, which hand the client back the single row it should
     * now show. Reads the index like everything else, so a caller cannot get a payload built two
     * different ways depending on which endpoint it hit — but reindexes the directory FIRST,
     * because the file was created moments ago by this same request and the index has not been
     * told yet.
     *
     * @return array<string, mixed>
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function findFileByName(string $absoluteDirectory, string $fileName): array
    {
        $relativeDirectory = ltrim($this->toRelativePath($absoluteDirectory), '/');
        $relativePath = ($relativeDirectory === '' ? '' : $relativeDirectory . '/') . $fileName;

        try {
            $this->mediaIndexer->indexDirectory(
                $this->filesystem->getDirectoryRead(DirectoryList::MEDIA),
                $relativeDirectory,
                true
            );
        } catch (Throwable $exception) {
            $this->logger->warning(
                'Nebula media could not index "' . $relativeDirectory . '" after a write: ' . $exception->getMessage()
            );
        }

        $row = $this->assetIndex->getByPath($relativePath);

        if ($row === null) {
            throw new LocalizedException(__('The uploaded file could not be loaded.'));
        }

        return $this->buildFileDataFromRow($row);
    }

    /**
     * Resolve a client-supplied (base64) file id to a safe absolute path.
     *
     * Rejects any traversal segment and proves the resolved path stays inside
     * the configured media root, so a crafted id can never escape it.
     *
     * @param string $fileId
     * @return string
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function resolveFilePath(string $fileId): string
    {
        $decoded = base64_decode($fileId, true);
        if ($decoded === false || $decoded === '') {
            throw new LocalizedException(__('The requested file is invalid.'));
        }

        $root = rtrim(str_replace('\\', '/', $this->imagesHelper->getStorageRoot()), '/');
        $relativePath = ltrim(str_replace('\\', '/', $decoded), '/');

        // Reject any traversal segment so a crafted (base64) file id can never
        // escape the configured media root.
        foreach (explode('/', $relativePath) as $segment) {
            if ($segment === '..') {
                throw new LocalizedException(__('The requested file is invalid.'));
            }
        }

        $absolutePath = $root . '/' . $relativePath;

        // Defence in depth: prove the resolved path stays inside the media root.
        if (strpos($absolutePath, $root . '/') !== 0) {
            throw new LocalizedException(__('The requested file is invalid.'));
        }

        return $absolutePath;
    }
}
