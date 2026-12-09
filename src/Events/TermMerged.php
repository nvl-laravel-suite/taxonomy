<?php

declare(strict_types=1);

namespace Nvl\Taxonomy\Events;

use Nvl\Support\Contracts\DomainEvent;

/**
 * Captures both term identities for host integrations after a committed merge.
 *
 * @api
 */
final readonly class TermMerged implements DomainEvent
{
    public function __construct(
        public string $sourceId,
        public string $destinationId,
        public string $taxonomy,
        public int $destinationRevision,
    ) {}

    public function schemaVersion(): int
    {
        return 1;
    }
}
