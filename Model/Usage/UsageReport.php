<?php

declare(strict_types=1);

namespace Nebula\Media\Model\Usage;

/**
 * What the usage sources found, and whether they found all of it.
 *
 * The second half is the point. A bare list of usages cannot express "and one source was down", so
 * a caller reading a bare empty list has no way to tell "nothing references this" from "we could
 * not check", and will pick the convenient one. Carrying `complete` alongside makes the difference
 * impossible to ignore: {@see hasBlockingUsages()} answers false only when the answer is both
 * empty and trustworthy.
 */
class UsageReport
{
    /**
     * @param array<string, MediaUsage[]> $usages keyed by media-relative path
     * @param bool $complete whether every source answered
     * @param string[] $problems merchant-facing reasons the answer is incomplete
     * @param bool $searched whether every source ran; false means the content itself was not checked
     */
    public function __construct(
        public readonly array $usages,
        public readonly bool $complete,
        public readonly array $problems,
        public readonly bool $searched = true
    ) {
    }

    /**
     * Whether a destructive action on these paths must be refused.
     *
     * FAILS CLOSED: an incomplete answer blocks exactly as a found reference does. That is the
     * safe direction, because the cost of a false stop is a merchant re-running a sync, and the
     * cost of a false go-ahead is a storefront page pointing at a file that no longer exists.
     */
    public function hasBlockingUsages(): bool
    {
        return !$this->complete || $this->usages !== [];
    }

    /**
     * @return MediaUsage[]
     */
    public function for(string $relativePath): array
    {
        return $this->usages[$relativePath] ?? [];
    }

    public function countFor(string $relativePath): int
    {
        return count($this->for($relativePath));
    }

    /**
     * Every distinct reference, flattened, for a summary line.
     *
     * @return MediaUsage[]
     */
    public function all(): array
    {
        return $this->usages === [] ? [] : array_merge(...array_values($this->usages));
    }
}
