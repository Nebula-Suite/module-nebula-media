<?php

declare(strict_types=1);

namespace Nebula\Media\Model\Usage;

/**
 * One place one media file is referenced from.
 *
 * Deliberately not an entity: nothing loads or saves these. They exist to be counted, shown to a
 * merchant about to delete something, and — once Move lands — walked so each reference can be
 * rewritten to the new path.
 *
 * `entityId` is a string because core's `media_content_asset.entity_id` is a varchar, and it holds
 * things that are not integers.
 */
class MediaUsage
{
    public function __construct(
        public readonly string $sourceLabel,
        public readonly string $entityType,
        public readonly string $entityId,
        public readonly string $field,
        public readonly ?string $title = null
    ) {
    }

    /**
     * A line a merchant can act on, e.g. "CMS content · cms_page #12 "About us" (content)".
     */
    public function describe(): string
    {
        $name = $this->title === null || $this->title === '' ? '' : sprintf(' "%s"', $this->title);

        return sprintf('%s · %s #%s%s (%s)', $this->sourceLabel, $this->entityType, $this->entityId, $name, $this->field);
    }
}
