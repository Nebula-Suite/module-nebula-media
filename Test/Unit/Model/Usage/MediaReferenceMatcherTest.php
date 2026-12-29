<?php

declare(strict_types=1);

namespace Nebula\Media\Test\Unit\Model\Usage;

use Nebula\Media\Model\Usage\MediaReferenceMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MediaReferenceMatcherTest extends TestCase
{
    private const PATH = 'wysiwyg/a.jpg';

    /**
     * @return array<string, array{string}>
     */
    public static function references(): array
    {
        return [
            'directive, double quotes' => ['<img src="{{media url="wysiwyg/a.jpg"}}">'],
            'directive, single quotes' => ["<img src=\"{{media url='wysiwyg/a.jpg'}}\">"],
            'directive, quot entity' => ['<img src="{{media url=&quot;wysiwyg/a.jpg&quot;}}">'],
            'directive, no quotes' => ['{{media url=wysiwyg/a.jpg}}'],
            'directive, leading slash' => ['{{media url="/wysiwyg/a.jpg"}}'],
            'escaped in JSON' => ['{\"image\":\"{{media url=wysiwyg\/a.jpg}}\"}'],
            'media URL' => ['<img src="https://shop.test/media/wysiwyg/a.jpg">'],
            'pub media URL with query' => ['<img src="/pub/media/wysiwyg/a.jpg?v=2">'],
            'CSS url' => ['background: url(/media/wysiwyg/a.jpg);'],
            'rendition' => ['{{media url=".renditions/wysiwyg/a.jpg"}}'],
            'end of sentence' => ['See /media/wysiwyg/a.jpg.'],
        ];
    }

    #[DataProvider('references')]
    public function testFindsAReference(string $content): void
    {
        $this->assertTrue((new MediaReferenceMatcher())->contains($content, self::PATH));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function others(): array
    {
        return [
            'longer file name' => ['{{media url="wysiwyg/aa.jpg"}}'],
            'longer extension' => ['{{media url="wysiwyg/a.jpg.png"}}'],
            'longer suffix' => ['<img src="/media/wysiwyg/a.jpg-large.jpg">'],
            'other folder' => ['{{media url="old/wysiwyg/a.jpg"}}'],
            'plain text' => ['The file wysiwyg/a.jpg was replaced.'],
        ];
    }

    #[DataProvider('others')]
    public function testIgnoresAnotherFile(string $content): void
    {
        $this->assertFalse((new MediaReferenceMatcher())->contains($content, self::PATH));
    }

    public function testFindsEncodedNames(): void
    {
        $matcher = new MediaReferenceMatcher();
        $path = 'wysiwyg/Été 1.jpg';

        $this->assertTrue($matcher->contains('<img src="/media/wysiwyg/%C3%89t%C3%A9%201.jpg">', $path));
        $this->assertTrue($matcher->contains('<img src="/media/wysiwyg/&Eacute;t&eacute;%201.jpg">', $path));
        $this->assertTrue($matcher->contains('{{media url="wysiwyg/Été 1.jpg"}}', $path));
    }

    public function testReadsAnImageFieldValue(): void
    {
        $matcher = new MediaReferenceMatcher();

        $this->assertTrue($matcher->isValueOf('a.jpg', 'catalog/category/a.jpg', 'catalog/category'));
        $this->assertTrue($matcher->isValueOf('/media/wysiwyg/a.jpg', self::PATH, 'catalog/category'));
        $this->assertTrue($matcher->isValueOf('/pub/media/wysiwyg/a.jpg', self::PATH));
        $this->assertFalse($matcher->isValueOf('aa.jpg', 'catalog/category/a.jpg', 'catalog/category'));
        $this->assertFalse($matcher->isValueOf('a.jpg', 'catalog/category/a.jpg'));
    }

    public function testManyFilesAtOnceMatchLikeOneAtATime(): void
    {
        $matcher = new MediaReferenceMatcher();
        $paths = [
            self::PATH,
            'wysiwyg/aa.jpg',
            'wysiwyg/a.jpg.png',
            'wysiwyg/Été 1.jpg',
            'wysiwyg/a (1).jpg',
            '.renditions/wysiwyg/a.jpg',
            'media/wysiwyg/a.jpg',
            'catalog/category/a.jpg',
            'a.jpg',
            ' lead.jpg',
            "'quoted'.jpg",
        ];
        $contents = [
            ...array_column(self::references(), 0),
            ...array_column(self::others(), 0),
            '<img src="/media/wysiwyg/%C3%89t%C3%A9%201.jpg">',
            '<img src="/media/wysiwyg/&Eacute;t&eacute;%201.jpg">',
            '{{media url="wysiwyg/a (1).jpg"}} and {{media url="wysiwyg/aa.jpg"}}',
            '/media/media/wysiwyg/a.jpg',
            "url\u{00A0}= \"  //wysiwyg/a.jpg",
            '{{media url=" lead.jpg"}} {{media url="\'quoted\'.jpg"}}',
            'a.jpg',
            '/pub/media/wysiwyg/a.jpg',
            '',
        ];
        $files = array_combine($paths, $paths);
        $lengths = array_values(array_unique(array_map('strlen', $paths)));

        foreach (['', 'catalog/category'] as $base) {
            foreach ($contents as $content) {
                $expected = array_values(array_filter(
                    $paths,
                    static fn (string $path): bool => $matcher->isValueOf($content, $path, $base)
                        || $matcher->contains($content, $path)
                ));
                $actual = $matcher->referencedFiles($content, $files, $lengths, $base);

                $this->assertEqualsCanonicalizing($expected, $actual, $content);
            }
        }
    }

    public function testSearchesPastBadlyEncodedContent(): void
    {
        $matcher = new MediaReferenceMatcher();
        $content = '<a href="/s?q=caf%E9">search</a>';

        $this->assertFalse($matcher->contains($content, self::PATH));
        $this->assertSame(
            [self::PATH],
            $matcher->referencedFiles(
                $content . ' {{media url="wysiwyg/a.jpg"}}',
                [self::PATH => self::PATH],
                [strlen(self::PATH)]
            )
        );
    }

    public function testNarrowsRowsOnAFragmentNoEncodingChanges(): void
    {
        $matcher = new MediaReferenceMatcher();
        $content = '<img src="/media/wysiwyg/%C3%89t%C3%A9%20(1).jpg">';

        $this->assertTrue($matcher->contains($content, 'wysiwyg/Été (1).jpg'));
        $this->assertSame('.jpg', $matcher->searchFragment('Été (1).jpg'));
        $this->assertSame('wysiwyg', $matcher->searchFragment('wysiwyg/Été 1/'));
        $this->assertSame('', $matcher->searchFragment('фото'));
    }
}
