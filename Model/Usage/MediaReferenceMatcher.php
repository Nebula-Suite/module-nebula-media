<?php

declare(strict_types=1);

namespace Nebula\Media\Model\Usage;

use RuntimeException;

/**
 * Whether a stored content value points at a media file, and what to search the database for.
 */
class MediaReferenceMatcher
{
    /**
     * Whether free text references this media-relative path, through a media directive or a media URL.
     */
    public function contains(string $content, string $path): bool
    {
        // `.renditions/` is the resized copy Magento's gallery inserts in place of a large image.
        $pattern = '~(?:/media/+|url\s*=\s*\\\\*["\']?\s*/*)(?:\.renditions/)?' . preg_quote($path, '~')
            . '(?![\p{L}\p{N}_\-\~%]|\.[\p{L}\p{N}])~u';

        foreach ([$content, $this->decode($content)] as $variant) {
            $found = preg_match($pattern, $variant);

            if ($found === false) {
                throw new RuntimeException('Content could not be searched: ' . preg_last_error_msg());
            }

            if ($found === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the whole value is this file, as image fields store it.
     *
     * @param string $value
     * @param string $path media-relative path
     * @param string $baseDirectory where a value without a media prefix is relative to, or ''
     */
    public function isValueOf(string $value, string $path, string $baseDirectory = ''): bool
    {
        return in_array($path, $this->wholeValuePaths($this->decode($value), $baseDirectory), true);
    }

    /**
     * Which of these files a stored value is or mentions.
     *
     * The value is read once and what it mentions is looked up, so the cost barely grows with the number of
     * files. contains() stays the judge of every mention.
     *
     * @param string $value
     * @param array<string, string> $files media-relative paths, keyed by themselves
     * @param int[] $lengths every byte length found among those paths
     * @param string $baseDirectory where a value without a media prefix is relative to, or ''
     * @return string[]
     */
    public function referencedFiles(string $value, array $files, array $lengths, string $baseDirectory = ''): array
    {
        $decoded = $this->decode($value);
        $found = [];

        foreach ($this->wholeValuePaths($decoded, $baseDirectory) as $path) {
            if (isset($files[$path])) {
                $found[$path] = $files[$path];
            }
        }

        foreach (array_unique([$value, $decoded]) as $variant) {
            foreach ($this->mentionOffsets($variant) as $offset) {
                foreach ($lengths as $length) {
                    $path = substr($variant, $offset, $length);

                    if (isset($files[$path]) && !isset($found[$path]) && $this->contains($value, $path)) {
                        $found[$path] = $files[$path];
                    }
                }
            }
        }

        return array_values($found);
    }

    /**
     * The paths a value stands for when the whole of it names one file.
     *
     * @return string[]
     */
    private function wholeValuePaths(string $decoded, string $baseDirectory): array
    {
        $value = ltrim(trim($decoded), '/');
        $paths = [(string) preg_replace('~^(?:pub/)?media/~', '', $value)];

        if ($baseDirectory !== '' && $value !== '') {
            $paths[] = $baseDirectory . '/' . $value;
        }

        return $paths;
    }

    /**
     * Every byte offset at which a path mentioned by contains() could begin.
     *
     * @return int[]
     */
    private function mentionOffsets(string $content): array
    {
        if (preg_match_all('~(?=(/media/|url\s*=))~u', $content, $anchors, PREG_OFFSET_CAPTURE) === false) {
            throw new RuntimeException('Content could not be searched: ' . preg_last_error_msg());
        }

        $offsets = [];

        foreach ($anchors[1] as [$anchor, $position]) {
            $start = $position + strlen($anchor);
            preg_match('~\G[\s\\\\"\'/]*~u', $content, $separators, 0, $start);

            for ($offset = $start; $offset <= $start + strlen($separators[0]); $offset++) {
                $offsets[] = $offset;

                if (substr_compare($content, '.renditions/', $offset, 12) === 0) {
                    $offsets[] = $offset + 12;
                }
            }
        }

        return $offsets;
    }

    /**
     * The longest part of a path or file name that reads the same however the content encodes the rest.
     *
     * What a row must hold to be worth reading. An empty string means every row is.
     */
    public function searchFragment(string $needle): string
    {
        preg_match_all('~[A-Za-z0-9_.\-]+~', $needle, $runs);

        return array_reduce(
            $runs[0],
            static fn (string $longest, string $run): string => strlen($run) > strlen($longest) ? $run : $longest,
            ''
        );
    }

    private function decode(string $content): string
    {
        // Reading stored content back, never output.
        // phpcs:disable Magento2.Functions.DiscouragedFunction
        $content = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // A stray `%E9` would otherwise leave bytes the /u patterns refuse to search.
        return mb_scrub(str_replace('\\/', '/', rawurldecode($content)), 'UTF-8');
        // phpcs:enable
    }
}
