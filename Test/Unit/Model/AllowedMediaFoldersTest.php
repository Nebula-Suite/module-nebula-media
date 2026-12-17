<?php

declare(strict_types=1);

namespace Nebula\Media\Test\Unit\Model;

use Magento\Cms\Helper\Wysiwyg\Images;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Nebula\Media\Model\AllowedMediaFolders;

/**
 * The gate must agree with Magento's own `Storage::isDirectoryAllowed()` on every path,
 * because the two run on the same store against the same config and a disagreement means
 * one surface permits what the other refuses.
 */
class AllowedMediaFoldersTest extends TestCase
{
    private const ROOT = '/var/www/pub/media';

    /**
     * The default install: `wysiwyg` from Magento_Cms, `catalog/category` from Magento_Catalog.
     */
    private function service(array $folders = ['wysiwyg', 'catalog/category']): AllowedMediaFolders
    {
        $imagesHelper = $this->createMock(Images::class);
        $imagesHelper->method('getStorageRoot')->willReturn(self::ROOT);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturn($folders);

        return new AllowedMediaFolders($imagesHelper, $scopeConfig);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function relativeDirectoryProvider(): array
    {
        return [
            'configured root'          => ['wysiwyg', true],
            'nested under a root'      => ['wysiwyg/campaigns/autumn', true],
            'trailing slash'           => ['wysiwyg/campaigns/', true],
            'second configured root'   => ['catalog/category', true],
            'nested under the second'  => ['catalog/category/banners', true],

            // The `\b(?!-)` case. A prefix check would pass this and it must not.
            'hyphen lookalike'         => ['wysiwyg-backup', false],
            'hyphen lookalike nested'  => ['wysiwyg-backup/secrets', false],

            'product images'           => ['catalog/product', false],
            'sibling of a root'        => ['catalogue/category', false],
            'downloadables'            => ['downloadable/files', false],
            'customer uploads'         => ['customer', false],
            'the media root itself'    => ['', false],
            'thumbnails'               => ['.thumbs', false],
        ];
    }

    #[DataProvider('relativeDirectoryProvider')]
    public function testIsAllowed(string $relative, bool $expected): void
    {
        $this->assertSame($expected, $this->service()->isAllowed($relative));
    }

    public function testTheRootItselfIsNeverAllowed(): void
    {
        $this->assertFalse($this->service()->isAllowedAbsolute(self::ROOT));
        $this->assertFalse($this->service()->isAllowedAbsolute(self::ROOT . '/'));
    }

    public function testAPathOutsideTheRootIsRefused(): void
    {
        $this->assertFalse($this->service()->isAllowedAbsolute('/etc/passwd'));
        $this->assertFalse($this->service()->isAllowedAbsolute('/var/www/pub/media-other/wysiwyg'));
    }

    public function testAnAbsolutePathInsideAnAllowedFolderIsAllowed(): void
    {
        $this->assertTrue($this->service()->isAllowedAbsolute(self::ROOT . '/wysiwyg/campaigns'));
    }

    /**
     * A third module appending to the config node widens Nebula and core together, which is
     * the reason this reads the config rather than carrying its own list.
     */
    public function testAThirdPartyFolderIsHonoured(): void
    {
        $service = $this->service(['wysiwyg', 'catalog/category', 'brand/assets']);

        $this->assertTrue($service->isAllowed('brand/assets/logos'));
    }

    /**
     * The failure mode worth a test of its own: an empty alternation compiles to `/^()/`,
     * which matches every string, so a misconfigured store would allow the entire media tree
     * rather than none of it.
     */
    public function testNoConfiguredFoldersAllowsNothingRatherThanEverything(): void
    {
        $service = $this->service([]);

        $this->assertFalse($service->isAllowed('wysiwyg'));
        $this->assertFalse($service->isAllowed('anything/at/all'));
        $this->assertSame([], $service->getAllowedRoots());
    }

    /**
     * The deny list wins over configuration, so a broad or careless config value cannot hand
     * the media browser purchased downloadables or customer uploads.
     */
    public function testTheDenyListOverridesConfiguration(): void
    {
        $service = $this->service(['wysiwyg', 'downloadable', 'customer']);

        $this->assertFalse($service->isAllowed('downloadable/files'));
        $this->assertFalse($service->isAllowed('customer'));
        $this->assertTrue($service->isAllowed('wysiwyg'));
    }

    /**
     * Listing is a WEAKER permission than writing, and it has to be.
     *
     * The tree renders the path down to the allowed folders, so with `catalog/category` allowed the
     * root and `catalog` must both open or there is no way to reach it. Neither yields files:
     * everything outside an allowed folder is indexed `is_browsable = 0`, so an ancestor lists its
     * subfolders and nothing else.
     */
    public function testAncestorsOfAnAllowedFolderAreListableButNotWritable(): void
    {
        $folders = $this->service();

        $this->assertTrue($folders->isListable(''), 'the root, or the tree cannot render');
        $this->assertTrue($folders->isListable('catalog'), 'on the way to catalog/category');

        $this->assertFalse($folders->isAllowed(''), 'and none of them may be written to');
        $this->assertFalse($folders->isAllowed('catalog'));
    }

    public function testAnAllowedFolderIsBothListableAndWritable(): void
    {
        $folders = $this->service();

        foreach (['wysiwyg', 'wysiwyg/womens', 'catalog/category'] as $directory) {
            $this->assertTrue($folders->isListable($directory), $directory . ' must list');
            $this->assertTrue($folders->isAllowed($directory), $directory . ' must be writable');
        }
    }

    /**
     * The point of the exercise. These came back as EMPTY listings before, rather than refusals,
     * because the only thing stopping them was `is_browsable` on rows — a flag baked at index time.
     * Narrow the config without reindexing and that flag is stale.
     */
    public function testTheFoldersThatAreNobodysBusinessAreNotListable(): void
    {
        $folders = $this->service();

        foreach (
            [
            'downloadable',
            'downloadable/files',
            'customer',
            'customer_address',
            'import',
            'export',
            ] as $directory
        ) {
            $this->assertFalse($folders->isListable($directory), $directory . ' must not list');
        }
    }

    /**
     * A sibling that merely shares a prefix with an allowed folder is not on the way to it.
     * `catalog/categoryhero` is not `catalog/category`.
     */
    public function testAPrefixLookalikeIsNotAnAncestor(): void
    {
        $folders = $this->service();

        $this->assertFalse($folders->isListable('catalogue'));
        $this->assertFalse($folders->isListable('catalog/categoryhero'));
        $this->assertFalse($folders->isListable('wysiwygg'));
    }

    /**
     * With nothing configured, nothing but the root lists. An empty config must not read as
     * "everything", which is the failure mode the deny pattern was written to avoid.
     */
    public function testAnEmptyConfigurationListsOnlyTheRoot(): void
    {
        $folders = $this->service([]);

        $this->assertTrue($folders->isListable(''));
        $this->assertFalse($folders->isListable('wysiwyg'));
        $this->assertFalse($folders->isListable('catalog'));
    }
}
