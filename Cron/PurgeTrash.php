<?php

declare(strict_types=1);

namespace Nebula\Media\Cron;

use Nebula\Media\Model\TrashBin;
use Psr\Log\LoggerInterface;

class PurgeTrash
{
    public function __construct(
        private readonly TrashBin $trashBin,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $purged = $this->trashBin->purgeExpired();

        if ($purged > 0) {
            $this->logger->info(sprintf('Nebula media purged %d expired file(s) from the trash.', $purged));
        }
    }
}
