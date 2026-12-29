<?php

declare(strict_types=1);

namespace Nebula\Media\Test\Unit\Model;

use Magento\Backend\Model\UrlInterface as BackendUrlInterface;
use Magento\Cms\Helper\Wysiwyg\Images;
use Magento\Cms\Model\Wysiwyg\Images\Storage;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\Filesystem\DriverInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Nebula\Media\Model\AllowedMediaFolders;
use Nebula\Media\Model\CoreAssetMetadata;
use Nebula\Media\Model\MediaPathSubscriberPool;
use Nebula\Media\Model\Index\MediaIndexer;
use Nebula\Media\Model\MediaPicker;
use Nebula\Media\Model\MediaThumbnailPool;
use Nebula\Media\Model\ResourceModel\AssetIndex;
use Nebula\Media\Model\AssetMetadataWriter;
use Nebula\Media\Model\DuplicateFinder;
use Nebula\Media\Model\TrashBin;
use Nebula\Media\Model\ResourceModel\PathAlias;
use Nebula\Media\Api\V1\MediaUsageSourceInterface;
use Nebula\Media\Model\Usage\CoreContentUsageSource;
use Nebula\Media\Model\Usage\MediaUsage;
use Nebula\Media\Model\Usage\MediaUsagePool;

/**
 * Pins the RC1 path-traversal guard on MediaPicker::deleteFile().
 *
 * The file id is a client-supplied base64 string. A crafted value such as
 * base64("../../app/etc/env.php") must be rejected before Storage::deleteFile()
 * is ever called, and the resolved path must stay under the media storage root.
 */
class MediaPickerTest extends TestCase
{
    private const ROOT = '/var/www/pub/media/wysiwyg';

    /** @var \Magento\Cms\Helper\Wysiwyg\Images&\PHPUnit\Framework\MockObject\MockObject */
    private $imagesHelper;

    /** @var \Magento\Cms\Model\Wysiwyg\Images\Storage&\PHPUnit\Framework\MockObject\MockObject */
    private $storage;

    /** @var \Magento\Framework\Filesystem\DriverInterface&\PHPUnit\Framework\MockObject\MockObject */
    private $fileDriver;

    /** @var \Nebula\Media\Model\AllowedMediaFolders&\PHPUnit\Framework\MockObject\MockObject */
    private $allowedFolders;

    /** @var \Magento\Backend\Model\UrlInterface&\PHPUnit\Framework\MockObject\MockObject */
    private $backendUrl;

    /** @var \Nebula\Media\Model\ResourceModel\AssetIndex&\PHPUnit\Framework\MockObject\MockObject */
    private $assetIndex;

    /** @var \Nebula\Media\Model\MediaThumbnailPool&\PHPUnit\Framework\MockObject\MockObject */
    private $thumbnails;

    private MediaPicker $picker;

    protected function setUp(): void
    {
        $this->assetIndex = $this->createMock(AssetIndex::class);
        $this->assetIndex->method('getPage')->willReturn(['files' => [], 'total' => 0]);
        $this->assetIndex->method('getSummary')->willReturn(['assets' => 0, 'directories' => 0, 'indexed_at' => 0]);
        $this->thumbnails = $this->createMock(MediaThumbnailPool::class);

        $this->imagesHelper = $this->createMock(Images::class);
        $this->imagesHelper->method('getStorageRoot')->willReturn(self::ROOT);

        $this->storage = $this->createMock(Storage::class);

        // deleteFile() (the path under test) never touches the file driver; it is
        // only used by the create-directory / rename / upload paths. A bare mock
        // satisfies the constructor signature without affecting these assertions.
        $this->fileDriver = $this->createMock(DriverInterface::class);

        $this->allowedFolders = $this->createMock(AllowedMediaFolders::class);
        // Listing permission is asked on every read now. These fixtures all browse a
        // permitted folder; the refusal itself is covered in AllowedMediaFoldersTest.
        $this->allowedFolders->method('isListable')->willReturn(true);

        $this->backendUrl = $this->createMock(BackendUrlInterface::class);

        $this->picker = new MediaPicker(
            $this->imagesHelper,
            $this->storage,
            $this->filesystemReturning($this->fileDriver),
            $this->allowedFolders,
            new MediaPathSubscriberPool($this->createMock(LoggerInterface::class)),
            $this->assetIndex,
            $this->createMock(MediaIndexer::class),
            $this->thumbnails,
            $this->createMock(CoreAssetMetadata::class),
            new MediaUsagePool($this->createMock(LoggerInterface::class), [
                $this->createMock(MediaUsageSourceInterface::class),
            ]),
            $this->createMock(PathAlias::class),
            $this->createMock(AssetMetadataWriter::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(TrashBin::class),
            $this->createMock(LoggerInterface::class)
        );
    }

    /**
     * A Filesystem whose media directory hands back the given driver.
     *
     * MediaPicker takes the driver from the media directory rather than as a constructor
     * argument, so that a store on remote storage gets the driver its media is actually on.
     *
     * @param \Magento\Framework\Filesystem\DriverInterface&\PHPUnit\Framework\MockObject\MockObject $driver
     * @return \Magento\Framework\Filesystem&\PHPUnit\Framework\MockObject\MockObject
     */
    private function filesystemReturning($driver)
    {
        $directory = $this->createMock(WriteInterface::class);
        $directory->method('getDriver')->willReturn($driver);

        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($directory);

        return $filesystem;
    }

    /**
     * Traversal payloads — these contain a `..` segment and MUST be rejected
     * outright (the resolved path could otherwise escape the media root).
     *
     * @return array<string, array{0: string}>
     */
    public static function traversalFileIdProvider(): array
    {
        return [
            'parent traversal'    => ['../../app/etc/env.php'],
            'deep traversal'      => ['foo/../../../etc/passwd'],
            'single dotdot'       => ['..'],
            'backslash traversal' => ['..\\..\\app\\etc\\env.php'],
        ];
    }

    #[DataProvider('traversalFileIdProvider')]
    public function testDeleteRejectsTraversalAndNeverDeletes(string $rawPath): void
    {
        // The controller passes a base64-encoded file id.
        $fileId = base64_encode($rawPath);

        // The sink must never be reached for a traversal id.
        $this->storage->expects($this->never())->method('deleteFile');

        $this->expectException(LocalizedException::class);
        $this->picker->deleteFile($fileId);
    }

    public function testLeadingSlashIsNeutralisedNotEscaped(): void
    {
        // A leading-slash "absolute" path has no `..` segment, so it is not a
        // traversal — the leading slash is stripped and it resolves *under* the
        // media root (harmless), e.g. /etc/passwd -> <root>/etc/passwd. The
        // guarantee under test is that it never resolves OUTSIDE the root.
        $fileId = base64_encode('/etc/passwd');

        $this->imagesHelper->method('convertPathToId')->willReturn('root-id');
        $this->imagesHelper->method('getBaseUrl')->willReturn('http://example.test/media/wysiwyg');
        $this->storage->method('getDirsCollection')->willReturn([]);
        $this->storage->method('getFilesCollection')->willReturn([]);

        $this->storage->expects($this->once())
            ->method('deleteFile')
            ->with($this->callback(static fn (string $p): bool => str_starts_with($p, self::ROOT . '/')));

        $this->picker->deleteFile($fileId, MediaPicker::ROOT_ID);
    }

    public function testDeleteRejectsNonBase64Garbage(): void
    {
        $this->storage->expects($this->never())->method('deleteFile');

        $this->expectException(LocalizedException::class);
        // strict base64_decode fails → invalid.
        $this->picker->deleteFile('!!!not base64!!!');
    }

    public function testDeleteRejectsEmptyId(): void
    {
        $this->storage->expects($this->never())->method('deleteFile');

        $this->expectException(LocalizedException::class);
        $this->picker->deleteFile('');
    }

    /**
     * The reason the usage seam exists: a file something still points at cannot be deleted by
     * accident, and the merchant is told where to look rather than given a count.
     */
    public function testDeleteRefusesWhenASourceFindsAReference(): void
    {
        $source = $this->createMock(MediaUsageSourceInterface::class);
        $source->method('getLabel')->willReturn('CMS content');
        $source->method('findUsages')->willReturn([
            'subdir/photo.jpg' => [new MediaUsage('CMS content', 'cms_page', '12', 'content')],
        ]);

        $picker = $this->pickerWithUsageSources(['core' => $source]);

        $this->storage->expects($this->never())->method('deleteFile');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('cms_page #12');

        $picker->deleteFile(base64_encode('subdir/photo.jpg'));
    }

    /**
     * @return array<string, array{callable(MediaPicker): mixed, string}>
     */
    public static function destructiveOperations(): array
    {
        $id = base64_encode('subdir/photo.jpg');

        return [
            'delete' => [static fn (MediaPicker $picker) => $picker->deleteFile($id), 'Cannot delete'],
            'trash' => [static fn (MediaPicker $picker) => $picker->trashFiles([$id]), 'Cannot delete'],
            'move' => [static fn (MediaPicker $picker) => $picker->moveFiles([$id], 'target-id'), 'Cannot move'],
            'rename' => [static fn (MediaPicker $picker) => $picker->renameFile($id, 'other'), 'Cannot rename'],
        ];
    }

    /**
     * @param callable(MediaPicker): mixed $operation
     */
    #[DataProvider('destructiveOperations')]
    public function testRefusesWhenTheUsageCheckFails(callable $operation, string $refusal): void
    {
        $source = $this->createMock(MediaUsageSourceInterface::class);
        $source->method('getLabel')->willReturn('Broken source');
        $source->method('findUsages')->willThrowException(new \RuntimeException('unavailable'));

        $this->storage->expects($this->never())->method('deleteFile');
        $this->fileDriver->expects($this->never())->method('rename');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($refusal . ': The usage check failed');

        $operation($this->pickerWithUsageSources(['broken' => $source]));
    }

    /**
     * @param callable(MediaPicker): mixed $operation
     */
    #[DataProvider('destructiveOperations')]
    public function testRefusesAndNamesTheReference(callable $operation, string $refusal): void
    {
        $source = $this->createMock(MediaUsageSourceInterface::class);
        $source->method('getLabel')->willReturn('CMS content');
        $source->method('findUsages')->willReturn([
            'subdir/photo.jpg' => [new MediaUsage('CMS content', 'cms_page', '12', 'content', 'About us')],
        ]);

        $this->storage->expects($this->never())->method('deleteFile');
        $this->fileDriver->expects($this->never())->method('rename');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessageMatches('/' . $refusal . ': still used in .*cms_page #12 "About us"/');

        $operation($this->pickerWithUsageSources(['core' => $source]));
    }

    public function testMoveRefusesAndNamesTheReferenceWhenOneIsFound(): void
    {
        $source = $this->createMock(MediaUsageSourceInterface::class);
        $source->method('getLabel')->willReturn('CMS content');
        $source->method('findUsages')->willReturn([
            'subdir/photo.jpg' => [new MediaUsage('CMS content', 'cms_page', '12', 'content')],
        ]);

        $picker = $this->pickerWithUsageSources(['core' => $source]);

        $this->fileDriver->expects($this->never())->method('rename');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('cms_page #12');

        $picker->moveFiles([base64_encode('subdir/photo.jpg')], 'target-id');
    }

    public function testMoveRejectsAnEmptySelection(): void
    {
        $this->fileDriver->expects($this->never())->method('rename');

        $this->expectException(LocalizedException::class);
        $picker = $this->pickerWithUsageSources([]);
        $picker->moveFiles([], 'target-id');
    }

    public function testMoveRefusesAFileCoreNeverIndexed(): void
    {
        $picker = $this->pickerWithUsageSources(['core' => $this->unindexedSource()]);

        $this->fileDriver->expects($this->never())->method('rename');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('not in Magento\'s media gallery index');

        $picker->moveFiles([base64_encode('subdir/photo.jpg')], 'target-id');
    }

    public function testDeleteProceedsForAnUnindexedFileNothingRefersTo(): void
    {
        $picker = $this->pickerWithUsageSources(['core' => $this->unindexedSource()]);

        $this->imagesHelper->method('convertPathToId')->willReturn('root-id');
        $this->imagesHelper->method('getBaseUrl')->willReturn('http://example.test/media/wysiwyg');
        $this->storage->method('getDirsCollection')->willReturn([]);
        $this->storage->expects($this->once())->method('deleteFile');

        $picker->deleteFile(base64_encode('subdir/photo.jpg'));
    }

    private function unindexedSource(): CoreContentUsageSource
    {
        $source = $this->createMock(CoreContentUsageSource::class);
        $source->method('findUsages')->willReturn([]);
        $source->method('findUnknownPaths')->willReturn(['subdir/photo.jpg']);

        return $source;
    }

    /**
     * A traversal id must stop the whole batch, not just itself. The guard and the validation both
     * run over the entire selection before anything is renamed, so a single bad id cannot leave
     * half a move applied.
     */
    public function testATraversalIdInABatchMovesNothing(): void
    {
        $picker = $this->pickerWithUsageSources([]);

        $this->fileDriver->expects($this->never())->method('rename');

        $this->expectException(LocalizedException::class);

        $picker->moveFiles(
            [base64_encode('subdir/photo.jpg'), base64_encode('../../app/etc/env.php')],
            'target-id'
        );
    }

    /**
     * @param array<string, MediaUsageSourceInterface> $sources
     */
    private function pickerWithUsageSources(array $sources): MediaPicker
    {
        // The move tests must fail on the USAGE GUARD, so everything before it has to succeed.
        // Without these three the tests still throw LocalizedException and still pass — for the
        // wrong reason: an unresolvable target, a denied folder, or a missing source file. Each
        // would leave the guard itself completely untested.
        $this->imagesHelper->method('convertIdToPath')->willReturn(self::ROOT . '/target');
        $this->allowedFolders->method('isAllowedAbsolute')->willReturn(true);
        $this->fileDriver->method('isExists')->willReturnCallback(
            // The source exists, the destination does not: a collision is a different refusal and
            // has its own test.
            static fn (string $path): bool => !str_contains($path, '/target/') && !str_ends_with($path, '/other.jpg')
        );

        return new MediaPicker(
            $this->imagesHelper,
            $this->storage,
            $this->filesystemReturning($this->fileDriver),
            $this->allowedFolders,
            new MediaPathSubscriberPool($this->createMock(LoggerInterface::class)),
            $this->assetIndex,
            $this->createMock(MediaIndexer::class),
            $this->thumbnails,
            $this->createMock(CoreAssetMetadata::class),
            new MediaUsagePool($this->createMock(LoggerInterface::class), $sources),
            $this->createMock(PathAlias::class),
            $this->createMock(AssetMetadataWriter::class),
            $this->createMock(DuplicateFinder::class),
            $this->createMock(TrashBin::class),
            $this->createMock(LoggerInterface::class)
        );
    }

    public function testDeleteOfLegitimateFileResolvesUnderRootAndDeletes(): void
    {
        $fileId = base64_encode('subdir/photo.jpg');
        $expected = self::ROOT . '/subdir/photo.jpg';

        $this->storage->expects($this->once())
            ->method('deleteFile')
            ->with($expected);

        // deleteFile() also rebuilds the listing via getContents(); stub the
        // collections it walks so the happy path completes without a real DB.
        $this->imagesHelper->method('convertPathToId')->willReturn('root-id');
        $this->imagesHelper->method('getBaseUrl')->willReturn('http://example.test/media/wysiwyg');
        $this->storage->method('getDirsCollection')->willReturn([]);
        $this->storage->method('getFilesCollection')->willReturn([]);

        $result = $this->picker->deleteFile($fileId, MediaPicker::ROOT_ID);

        $this->assertArrayHasKey('contents', $result);
    }
}
