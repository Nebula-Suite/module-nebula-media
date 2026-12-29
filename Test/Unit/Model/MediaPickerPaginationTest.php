<?php

declare(strict_types=1);

namespace Nebula\Media\Test\Unit\Model;

use Magento\Backend\Model\UrlInterface as BackendUrlInterface;
use Magento\Cms\Helper\Wysiwyg\Images;
use Magento\Cms\Model\Wysiwyg\Images\Storage;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadInterface;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\Filesystem\DriverInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Nebula\Media\Model\AllowedMediaFolders;
use Nebula\Media\Model\CoreAssetMetadata;
use Nebula\Media\Model\Index\MediaIndexer;
use Nebula\Media\Model\ListingView;
use Nebula\Media\Model\MediaPathSubscriberPool;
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
 * Paging, now that the index does the slicing.
 *
 * This file used to assert that `getContents()` sliced a PHP array of DataObjects. It does not:
 * the page and its total come from one indexed query per request, so what is left to pin here is
 * the part that stayed in PHP and the part that is a contract with the client.
 *
 *   1. The page is CLAMPED against the total before the query runs, so OFFSET is always inside
 *      the result set. Deleting the last file on page 4 of 4 lands on the new last page rather
 *      than on a blank grid whose pager has gone.
 *   2. The view the user is on travels with every mutation. Without it a rename on page 4 of a
 *      filtered view answers with page 1 of an unfiltered one.
 *   3. `ListingView` normalises what the client sends, including the sort, which reaches an
 *      ORDER BY and therefore must never be a client string.
 */
class MediaPickerPaginationTest extends TestCase
{
    private const ROOT = '/var/www/pub/media';

    /** @var \Nebula\Media\Model\ResourceModel\AssetIndex&\PHPUnit\Framework\MockObject\MockObject */
    private $assetIndex;

    private MediaPicker $picker;

    /** @var array<int, \Nebula\Media\Model\ListingView> every view the index was asked for */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->asked = [];

        $imagesHelper = $this->createMock(Images::class);
        $imagesHelper->method('getStorageRoot')->willReturn(self::ROOT);
        $imagesHelper->method('getBaseUrl')->willReturn('http://example.test/media');
        $imagesHelper->method('convertPathToId')->willReturn('some-id');
        $imagesHelper->method('convertIdToPath')->willReturn(self::ROOT . '/wysiwyg');

        $storage = $this->createMock(Storage::class);
        $storage->method('getDirsCollection')->willReturn([]);

        $driver = $this->createMock(DriverInterface::class);
        $write = $this->createMock(WriteInterface::class);
        $write->method('getDriver')->willReturn($driver);
        $read = $this->createMock(ReadInterface::class);
        // No mtime, so the freshness check finds nothing to rescan and stays out of the way.
        $read->method('stat')->willReturn([]);

        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($write);
        $filesystem->method('getDirectoryRead')->willReturn($read);

        $allowed = $this->createMock(AllowedMediaFolders::class);
        // Listing permission is asked on every read now. These fixtures browse a permitted
        // folder; the refusal itself is covered in AllowedMediaFoldersTest.
        $allowed->method('isListable')->willReturn(true);
        $allowed->method('isAllowedAbsolute')->willReturn(true);

        $this->assetIndex = $this->createMock(AssetIndex::class);
        $this->assetIndex->method('getSummary')
            ->willReturn(['assets' => 30, 'directories' => 1, 'indexed_at' => 1_700_000_000]);

        $backendUrl = $this->createMock(BackendUrlInterface::class);
        $backendUrl->method('getUrl')->willReturn('http://example.test/admin/route');

        $this->picker = new MediaPicker(
            $imagesHelper,
            $storage,
            $filesystem,
            $allowed,
            new MediaPathSubscriberPool($this->createMock(LoggerInterface::class)),
            $this->assetIndex,
            $this->createMock(MediaIndexer::class),
            $this->createMock(MediaThumbnailPool::class),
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
     * Make the index answer with `$total` rows and record every view it was asked for.
     */
    private function indexHolds(int $total): void
    {
        $this->assetIndex->method('getPage')->willReturnCallback(
            function (string $directory, ListingView $view) use ($total): array {
                $this->asked[] = $view;

                $files = [];
                if ($view->limit > 0) {
                    $offset = ($view->page - 1) * $view->limit;
                    for ($i = $offset; $i < min($offset + $view->limit, $total); $i++) {
                        $files[] = [
                            'path' => 'wysiwyg/photo-' . $i . '.jpg',
                            'basename' => 'photo-' . $i . '.jpg',
                            'extension' => 'jpg',
                            'mime' => 'image/jpeg',
                            'size' => 2048,
                            'width' => 800,
                            'height' => 600,
                            'mtime' => 1,
                        ];
                    }
                }

                return ['files' => $files, 'total' => $total];
            }
        );
    }

    /** The last view the index was asked to serve, which is the page after clamping. */
    private function servedView(): ListingView
    {
        return $this->asked[count($this->asked) - 1];
    }

    public function testAPageIsRequestedFromTheIndexWithTheUsersView(): void
    {
        $this->indexHolds(30);

        $result = $this->picker->getContents('some-id', ListingView::of(2, 12, 'hero', 'date', 'desc'));

        $served = $this->servedView();
        self::assertSame(2, $served->page);
        self::assertSame(12, $served->limit);
        self::assertSame('hero', $served->search);
        self::assertSame('date', $served->sort);
        self::assertSame('desc', $served->direction);
        self::assertCount(12, $result['files']);
        self::assertSame(30, $result['pagination']['total']);
    }

    /**
     * Clamped BEFORE the query, not after: an OFFSET past the end returns nothing, and a grid
     * that renders nothing looks identical to an empty folder.
     */
    public function testAPagePastTheEndIsClampedBeforeTheQueryRuns(): void
    {
        $this->indexHolds(13);

        $result = $this->picker->getContents('some-id', ListingView::of(9, 12));

        self::assertSame(2, $this->servedView()->page);
        self::assertSame(2, $result['pagination']['page']);
        self::assertCount(1, $result['files']);
    }

    public function testTheSearchNarrowsTheTotalTheClientIsToldAbout(): void
    {
        $this->indexHolds(1);

        $result = $this->picker->getContents('some-id', ListingView::of(1, 12, 'photo-1.jpg'));

        self::assertSame(1, $result['pagination']['total']);
        self::assertSame('photo-1.jpg', $result['pagination']['search']);
    }

    public function testTheSortTravelsBackToTheClientSoTheHeaderCanShowIt(): void
    {
        $this->indexHolds(5);

        $result = $this->picker->getContents('some-id', ListingView::of(1, 12, '', 'size', 'desc'));

        self::assertSame('size', $result['pagination']['sort']);
        self::assertSame('desc', $result['pagination']['direction']);
    }

    /**
     * The freshness panel needs to be able to say "the index is empty" and "it last moved then",
     * because an index nobody can see the state of is one nobody trusts.
     */
    public function testTheResponseCarriesTheIndexState(): void
    {
        $this->indexHolds(30);

        $freshness = $this->picker->getContents('some-id', ListingView::of(1, 12))['freshness'];

        self::assertTrue($freshness['indexed']);
        self::assertSame(30, $freshness['assets']);
        self::assertSame(1_700_000_000, $freshness['indexedAt']);
    }

    public function testADeleteRebuildsTheListingOnTheUsersOwnView(): void
    {
        $this->indexHolds(30);

        $result = $this->picker->deleteFile(
            base64_encode('wysiwyg/photo-1.jpg'),
            'some-id',
            ListingView::of(3, 5, 'photo')
        );

        self::assertSame(3, $result['contents']['pagination']['page']);
        self::assertSame(5, $result['contents']['pagination']['limit']);
        self::assertSame('photo', $result['contents']['pagination']['search']);
    }

    /**
     * The sort reaches an ORDER BY, so an unknown value must become a known one rather than
     * travelling any further.
     */
    public function testTheViewNormalisesNonsenseRatherThanTrustingIt(): void
    {
        $view = ListingView::of(-4, -100, '  spaced  ', 'drop table', 'sideways');

        self::assertSame(1, $view->page);
        self::assertSame(0, $view->limit);
        self::assertSame('spaced', $view->search);
        self::assertSame('name', $view->sort);
        self::assertSame('asc', $view->direction);
    }
}
