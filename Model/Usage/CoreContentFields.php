<?php

declare(strict_types=1);

namespace Nebula\Media\Model\Usage;

use Magento\Framework\ObjectManagerInterface;
use ReflectionProperty;
use Throwable;

/**
 * The entity fields Magento tracks media in, including those other modules add to core's lists.
 *
 * Core keeps the lists as `fields` constructor arguments of its media content observers and
 * synchronizers, with no public reader.
 */
class CoreContentFields
{
    /**
     * @param ObjectManagerInterface $objectManager
     * @param array<string, string[]> $owners classes holding a `fields` list, by entity type
     * @param array<string, string[]> $fields fields searched even when those classes are unavailable
     */
    public function __construct(
        private readonly ObjectManagerInterface $objectManager,
        private readonly array $owners = [],
        private readonly array $fields = []
    ) {
    }

    /**
     * @return array<string, string[]> field names by entity type
     */
    public function get(): array
    {
        $result = [];

        foreach ($this->fields as $entityType => $fields) {
            $result[$entityType] = array_values($fields);
        }

        foreach ($this->owners as $entityType => $classes) {
            $lists = array_map(fn (string $class): array => $this->read($class), array_values($classes));
            $result[$entityType] = array_values(array_unique(array_merge($result[$entityType] ?? [], ...$lists)));
        }

        return $result;
    }

    /**
     * @return string[] empty when the owning module is disabled, which leaves the fixed fields
     */
    private function read(string $class): array
    {
        try {
            $owner = $this->objectManager->get($class);

            return array_values((array) (new ReflectionProperty($class, 'fields'))->getValue($owner));
        } catch (Throwable) {
            return [];
        }
    }
}
