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
use Nebula\Media\Model\Usage\MediaUsagePool;
use Nebula\Media\Api\V1\MediaUsageSourceInterface;

/**
 * Pins the allowed-folder gate on the two rename paths.
 *
 * Both used to call the driver's `rename()` directly, so unlike every other operation they
 * did not inherit `Storage::isDirectoryAllowed()`. Path confinement was never the issue: the
 * storage root here is `pub/media`, so `catalog/product` and `downloadable/files` are inside
 * it, and a `Magento_Cms::media_gallery` holder could rename either.
 *
 * These tests exist because there were none. Both methods were completely uncovered.
 */
class MediaPickerRenameTest extends TestCase
{
    /** The media root, not `pub/media/wysiwyg`. That difference is the whole point. */
    private const ROOT = '/var/www/pub/media';

    /** @var \Magento\Cms\Helper\Wysiwyg\Images&\PHPUnit\Framework\MockObject\MockObject */
    private $imagesHelper;

    /** @var \Magento\Cms\Model\Wysiwyg\Images\Storage&\PHPUnit\Framework\MockObject\MockObject */
    private $storage;

    /** @var \Magento\Framework\Filesystem\DriverInterface&\PHPUnit\Framework\MockObject\MockObject */
    private $driver;

    /** @var \Nebula\Media\Model\AllowedMediaFolders&\PHPUnit\Framework\MockObject\MockObject */
    private $allowedFolders;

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
        $this->imagesHelper->method('getBaseUrl')->willReturn('http://example.test/media');
        $this->imagesHelper->method('convertPathToId')->willReturn('some-id');
        $this->imagesHelper->method('convertIdToPath')->willReturnCallback(
            static fn (string $id): string => self::ROOT . '/' . base64_decode($id, true)
        );

        $this->storage = $this->createMock(Storage::class);
        $this->storage->method('getDirsCollection')->willReturn([]);
        $this->storage->method('getFilesCollection')->willReturn([]);

        $this->driver = $this->createMock(DriverInterface::class);
        $this->allowedFolders = $this->createMock(AllowedMediaFolders::class);
        // Listing permission is asked on every read now. These fixtures all browse a
        // permitted folder; the refusal itself is covered in AllowedMediaFoldersTest.
        $this->allowedFolders->method('isListable')->willReturn(true);

        $directory = $this->createMock(WriteInterface::class);
        $directory->method('getDriver')->willReturn($this->driver);
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($directory);

        $this->picker = new MediaPicker(
            $this->imagesHelper,
            $this->storage,
            $filesystem,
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
     * Folders a media-gallery role must not be able to rename through this surface.
     *
     * `wysiwyg-backup` is the interesting one: it is denied by the `\b(?!-)` in the pattern,
     * and a naive `str_starts_with($path, 'wysiwyg')` check would allow it.
     *
     * @return array<string, array{0: string}>
     */
    public static function deniedDirectoryProvider(): array
    {
        return [
            'product images'    => ['catalog/product'],
            'downloadables'     => ['downloadable/files'],
            'customer uploads'  => ['customer'],
            'prefix lookalike'  => ['wysiwyg-backup'],
            'import staging'    => ['import'],
        ];
    }

    #[DataProvider('deniedDirectoryProvider')]
    public function testRenameDirectoryRefusesADeniedFolder(string $relative): void
    {
        $this->allowedFolders->method('isAllowedAbsolute')->willReturn(false);

        $this->driver->expects($this->never())->method('rename');

        $this->expectException(LocalizedException::class);
        $this->picker->renameDirectory(base64_encode($relative), 'renamed');
    }

    #[DataProvider('deniedDirectoryProvider')]
    public function testRenameFileRefusesAFileInsideADeniedFolder(string $relative): void
    {
        $this->allowedFolders->method('isAllowedAbsolute')->willReturn(false);

        $this->driver->expects($this->never())->method('rename');

        $this->expectException(LocalizedException::class);
        $this->picker->renameFile(base64_encode($relative . '/photo.jpg'), 'renamed');
    }

    public function testRenameDirectoryAllowsAPermittedFolder(): void
    {
        $this->allowedFolders->method('isAllowedAbsolute')->willReturn(true);
        $this->driver->method('isExists')->willReturnCallback(
            // Source exists, destination does not.
            static fn (string $path): bool => $path === self::ROOT . '/wysiwyg/campaign'
        );

        $this->driver->expects($this->once())
            ->method('rename')
            ->with(self::ROOT . '/wysiwyg/campaign', self::ROOT . '/wysiwyg/autumn');

        $this->picker->renameDirectory(base64_encode('wysiwyg/campaign'), 'autumn');
    }

    /**
     * A rename must not be able to walk a folder out of an allowed subtree.
     *
     * The allow pattern is evaluated per path, not per parent, so checking only the source
     * would let an allowed folder be renamed into a denied sibling namespace.
     */
    public function testRenameDirectoryChecksTheDestinationToo(): void
    {
        $this->allowedFolders->method('isAllowedAbsolute')->willReturnCallback(
            static fn (string $path): bool => !str_contains($path, 'denied')
        );

        $this->driver->expects($this->never())->method('rename');

        $this->expectException(LocalizedException::class);
        $this->picker->renameDirectory(base64_encode('wysiwyg/campaign'), 'denied');
    }

    public function testRenameDirectoryStillRefusesTheRoot(): void
    {
        $this->allowedFolders->method('isAllowedAbsolute')->willReturn(true);

        $this->driver->expects($this->never())->method('rename');

        $this->expectException(LocalizedException::class);
        $this->picker->renameDirectory(MediaPicker::ROOT_ID, 'anything');
    }

    /**
     * The renamed file is looked up in its own directory, not in the client-supplied `pathId`.
     *
     * They are normally the same. When they disagree the lookup used to search the wrong
     * folder and throw "The uploaded file could not be loaded." on a rename that had in fact
     * already succeeded, leaving the UI showing a failure over a completed operation.
     */
    public function testRenameFileLooksTheResultUpInTheFilesOwnDirectory(): void
    {
        $this->allowedFolders->method('isAllowedAbsolute')->willReturn(true);
        $this->driver->method('isExists')->willReturnCallback(
            static fn (string $path): bool => $path === self::ROOT . '/wysiwyg/sub/photo.jpg'
        );

        // Watches the INDEX lookup rather than the file collection: the listing moved to
        // nebula_media_asset, so `findFileByName()` resolves a path and asks the index for it.
        // The behaviour under test is unchanged and still the point — which directory the
        // renamed file is looked up in.
        $asked = [];
        $this->assetIndex->method('getByPath')->willReturnCallback(
            function (string $path) use (&$asked): ?array {
                $asked[] = $path;

                return null;
            }
        );

        try {
            // Deliberately mismatched: the file is in wysiwyg/sub, the UI claims wysiwyg.
            $this->picker->renameFile(
                base64_encode('wysiwyg/sub/photo.jpg'),
                'renamed',
                base64_encode('wysiwyg')
            );
        } catch (LocalizedException) {
            // The stub answers null, so the lookup cannot succeed. What is under test is the
            // path it asked for, which the assertion below reads.
        }

        self::assertContains(
            'wysiwyg/sub/renamed.jpg',
            $asked,
            'The renamed file must be looked up in its own directory, not the client-supplied one.'
        );
    }
}
