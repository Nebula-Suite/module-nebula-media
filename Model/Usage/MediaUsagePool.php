<?php

declare(strict_types=1);

namespace Nebula\Media\Model\Usage;

use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;
use Nebula\Media\Api\V1\MediaUsageSourceInterface;
use Throwable;

/**
 * The registry of usage sources, filled through `di.xml`.
 *
 * Same shape as {@see \Nebula\Media\Model\MediaThumbnailPool}: validate the interface at
 * construction and name the offender.
 *
 * BUT THE FAILURE RULE IS INVERTED, and this is the only interesting thing about the class. The
 * thumbnail pool skips a provider that throws, because a missing thumbnail costs a tile its
 * preview. Here, skipping a source that throws would mean reporting "this image is used nowhere"
 * about an image that is used, and the merchant would then move or delete it and find out from a
 * broken storefront. So a source that fails does not reduce the answer, it destroys it: the report
 * comes back {@see UsageReport::$complete} false, and every caller is required to refuse.
 *
 * Order does not matter. Every source is asked and the results are merged, because two sources
 * finding the same file used in different places are both right.
 */
class MediaUsagePool
{
    /** @var MediaUsageSourceInterface[] */
    private array $sources = [];

    /**
     * @param MediaUsageSourceInterface[] $sources
     * @throws LocalizedException
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        array $sources = []
    ) {
        foreach ($sources as $key => $source) {
            if (!$source instanceof MediaUsageSourceInterface) {
                throw new LocalizedException(
                    __('Media usage source "%1" does not implement MediaUsageSourceInterface.', (string) $key)
                );
            }

            $this->sources[] = $source;
        }
    }

    /**
     * Every reference every source knows of, plus whether that answer can be trusted.
     *
     * @param string[] $relativePaths
     */
    public function findUsages(array $relativePaths): UsageReport
    {
        $paths = array_values(array_unique(array_filter($relativePaths, static fn ($p) => $p !== '')));

        if ($paths === []) {
            return new UsageReport([], true, []);
        }

        // No sources at all is NOT a complete answer of "nothing uses these". It is an install
        // whose usage seam nobody filled, and reporting confidence there is how a merchant loses a
        // homepage. Free always registers Source A, so this is reachable only by removing it.
        if ($this->sources === []) {
            return new UsageReport([], false, [(string) __('No media usage sources are registered.')], false);
        }

        $usages = [];
        $problems = [];
        $complete = true;
        $searched = true;

        foreach ($this->sources as $source) {
            try {
                $found = $source->findUsages($paths);
            } catch (Throwable $exception) {
                $complete = false;
                $searched = false;
                $problems[] = (string) __(
                    'The usage check failed: the "%1" source could not be read.',
                    $source->getLabel()
                );
                $this->logger->warning(sprintf(
                    'Nebula media usage source %s failed: %s',
                    $source::class,
                    $exception->getMessage()
                ));

                continue;
            }

            foreach ($found as $path => $entries) {
                foreach ($entries as $entry) {
                    // Two sources can know the same reference; keep the one that can name it.
                    $key = $entry->entityType . '|' . $entry->entityId . '|' . $entry->field;

                    if (!isset($usages[(string) $path][$key]) || $entry->title !== null) {
                        $usages[(string) $path][$key] = $entry;
                    }
                }
            }

            if ($source instanceof CoreContentUsageSource) {
                $unknown = $source->findUnknownPaths($paths);

                if ($unknown !== []) {
                    $complete = false;
                    $problems[] = (string) __(
                        '%1 file(s) are not in Magento\'s media gallery index, so their usage is unknown. '
                        . 'Run media gallery synchronisation and try again.',
                        count($unknown)
                    );
                }
            }
        }

        return new UsageReport(array_map('array_values', $usages), $complete, $problems, $searched);
    }

    /**
     * Whether every one of these paths is provably referenced from nowhere.
     *
     * The question a destructive action should ask. False covers both "it is used" and "we cannot
     * tell", which are different reasons to stop and the same decision.
     *
     * @param string[] $relativePaths
     */
    public function isProvablyUnused(array $relativePaths): bool
    {
        $report = $this->findUsages($relativePaths);

        return $report->complete && $report->usages === [];
    }
}
