<?php

declare(strict_types=1);

namespace Nebula\Media\Test\Unit\Model;

use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\PathValidator;
use Magento\Framework\Filesystem\Directory\Write;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Filesystem\DriverPool;
use Magento\Framework\Filesystem\File\WriteFactory;
use Nebula\Media\Model\ResourceModel\AssetIndex;
use Nebula\Media\Model\ResourceModel\Trash;
use Nebula\Media\Model\TrashBin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Purging runs against a real directory: what matters is which bytes are gone afterwards.
 */
class TrashBinPurgeTest extends TestCase
{
    private string $root;

    private string $media;

    /** @var array<int, array{entity_id: int, trash_path: string}> */
    private array $rows = [];

    /** @var string[] */
    private array $warnings = [];

    private TrashBin $bin;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/nebula-purge-' . bin2hex(random_bytes(4));
        $this->media = $this->root . '/media';
        mkdir($this->media, 0777, true);

        $driver = new File();
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn(new Write(
            new WriteFactory(new DriverPool()),
            $driver,
            $this->media,
            0777,
            new PathValidator($driver)
        ));

        $trash = $this->createStub(Trash::class);
        $trash->method('getExpired')->willReturnCallback(fn (int $now, int $afterId): array => array_slice(
            array_values(array_filter($this->rows, static fn (array $row): bool => $row['entity_id'] > $afterId)),
            0,
            Trash::EXPIRED_PAGE_SIZE
        ));
        $trash->method('forget')->willReturnCallback(function (array $ids): void {
            $this->rows = array_filter(
                $this->rows,
                static fn (array $row): bool => !in_array($row['entity_id'], $ids, true)
            );
        });

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message): void {
            $this->warnings[] = $message;
        });

        $this->bin = new TrashBin($filesystem, $trash, $this->createStub(AssetIndex::class), $logger);
    }

    protected function tearDown(): void
    {
        (new File())->deleteDirectory($this->root);
    }

    public function testAnExpiredFileGoesWithItsRowAndOthersStay(): void
    {
        $this->file('media/nebula/trash/old/wysiwyg/a.jpg');
        $this->file('media/nebula/trash/new/wysiwyg/b.jpg');
        $this->file('media/wysiwyg/a.jpg');
        $this->row('nebula/trash/old/wysiwyg/a.jpg');

        $this->assertSame(1, $this->bin->purgeExpired());
        $this->assertFileDoesNotExist($this->media . '/nebula/trash/old/wysiwyg/a.jpg');
        $this->assertFileExists($this->media . '/nebula/trash/new/wysiwyg/b.jpg');
        $this->assertFileExists($this->media . '/wysiwyg/a.jpg');
        $this->assertSame([], $this->rows);
    }

    public function testASecondRunDoesNothing(): void
    {
        $this->file('media/nebula/trash/old/a.jpg');
        $this->row('nebula/trash/old/a.jpg');

        $this->bin->purgeExpired();

        $this->assertSame(0, $this->bin->purgeExpired());
        $this->assertSame([], $this->warnings);
    }

    public function testARowWhoseFileIsAlreadyGoneIsDropped(): void
    {
        $this->row('nebula/trash/old/a.jpg');

        $this->assertSame(1, $this->bin->purgeExpired());
        $this->assertSame([], $this->rows);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pathsOutsideTheTrash(): array
    {
        return [
            'library file' => ['wysiwyg/keep.jpg'],
            'climbing out' => ['nebula/trash/old/../../../wysiwyg/keep.jpg'],
            'out of media' => ['nebula/trash/old/../../../../outside/keep.jpg'],
            'look-alike folder' => ['nebula/trash-old/a/keep.jpg'],
            'batch folder' => ['nebula/trash/old'],
            'folder in a batch' => ['nebula/trash/old/folder'],
            'the trash itself' => ['nebula/trash/'],
        ];
    }

    #[DataProvider('pathsOutsideTheTrash')]
    public function testOnlyAFileInsideTheTrashIsDeleted(string $path): void
    {
        $kept = [
            'media/wysiwyg/keep.jpg',
            'outside/keep.jpg',
            'media/nebula/trash-old/a/keep.jpg',
            'media/nebula/trash/old/folder/keep.jpg',
        ];
        array_map($this->file(...), $kept);
        $this->row($path);

        $this->assertSame(0, $this->bin->purgeExpired());

        foreach ($kept as $file) {
            $this->assertFileExists($this->root . '/' . $file);
        }

        $this->assertCount(1, $this->rows);
        $this->assertCount(1, $this->warnings);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function links(): array
    {
        return [
            'linked folder' => ['outside', 'old/sub', 'nebula/trash/old/sub/keep.jpg'],
            'linked batch' => ['outside', 'linked', 'nebula/trash/linked/keep.jpg'],
            'link to a folder' => ['outside', 'old/sub', 'nebula/trash/old/sub'],
            'link to a file' => ['outside/keep.jpg', 'old/a.jpg', 'nebula/trash/old/a.jpg'],
        ];
    }

    #[DataProvider('links')]
    public function testASymlinkIsNeverFollowed(string $target, string $link, string $path): void
    {
        $this->file('outside/keep.jpg');
        $this->file('media/nebula/trash/old/.keep');
        symlink($this->root . '/' . $target, $this->media . '/nebula/trash/' . $link);
        $this->row($path);

        $this->assertSame(0, $this->bin->purgeExpired());
        $this->assertFileExists($this->root . '/outside/keep.jpg');
        $this->assertCount(1, $this->rows);
        $this->assertCount(1, $this->warnings);
    }

    public function testFailingRowsDoNotHoldBackTheRest(): void
    {
        for ($i = 0; $i < Trash::EXPIRED_PAGE_SIZE; $i++) {
            $this->row('wysiwyg/not-in-the-trash.jpg');
        }

        $this->file('media/nebula/trash/old/a.jpg');
        $this->row('nebula/trash/old/a.jpg');

        $this->assertSame(1, $this->bin->purgeExpired());
        $this->assertFileDoesNotExist($this->media . '/nebula/trash/old/a.jpg');
        $this->assertCount(Trash::EXPIRED_PAGE_SIZE, $this->warnings);
    }

    private function file(string $path): void
    {
        $path = $this->root . '/' . $path;

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, 'x');
    }

    private function row(string $trashPath): void
    {
        $this->rows[] = ['entity_id' => count($this->rows) + 1, 'trash_path' => $trashPath];
    }
}
