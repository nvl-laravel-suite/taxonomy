<?php

declare(strict_types=1);

namespace Nvl\Taxonomy\Services;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Nvl\Taxonomy\Models\Term;
use Nvl\Taxonomy\Support\TaxonomyRegistry;

/**
 * Reloads mutation targets through their registered taxonomy model under a row lock.
 *
 * @internal
 */
final readonly class TermModelResolver
{
    /**
     * Create the registered term model resolver.
     */
    public function __construct(
        private TaxonomyRegistry $taxonomies,
    ) {}

    /**
     * Resolve one existing mutation target through its registered model.
     */
    public function lock(Term|string $term): Term
    {
        $id = $this->canonicalId($term);

        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel(Term::class, [$id]);
        }

        $baseTerm = TermModelRegistry::query()->lockForUpdate()->findOrFail($id);

        return $this->hydrateLocked($baseTerm);
    }

    /**
     * Lock a primary term and an optional secondary term in deterministic ID order
     * to prevent AB-BA deadlocks under concurrent moves and reparenting deletes.
     *
     * @return array{0: Term, 1: ?Term}
     */
    public function lockPair(Term|string $primary, ?string $secondaryId): array
    {
        $primaryId = $this->canonicalId($primary);

        if (! Str::isUuid($primaryId)) {
            throw (new ModelNotFoundException)->setModel(Term::class, [$primaryId]);
        }

        if ($secondaryId === null) {
            return [$this->lock($primaryId), null];
        }

        if ($secondaryId === $primaryId) {
            $locked = $this->lock($primaryId);

            return [$locked, $locked];
        }

        $uuids = Str::isUuid($secondaryId) ? [$primaryId, $secondaryId] : [$primaryId];
        $rows = TermModelRegistry::query()
            ->whereKey($uuids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $basePrimary = $rows->get($primaryId);
        if (! $basePrimary instanceof Term) {
            throw (new ModelNotFoundException)->setModel(Term::class, [$primaryId]);
        }

        $hydrated = [];
        foreach ($rows as $rowId => $baseTerm) {
            $hydrated[(string) $rowId] = $this->hydrateLocked($baseTerm);
        }

        return [
            $hydrated[$primaryId],
            $hydrated[$secondaryId] ?? null,
        ];
    }

    private function canonicalId(Term|string $term): string
    {
        $id = $term instanceof Term
            ? $term->getRawOriginal($term->getKeyName())
            : $term;

        if (! is_string($id)) {
            throw new InvalidArgumentException('A canonical taxonomy term identifier is required.');
        }

        return $id;
    }

    private function hydrateLocked(Term $baseTerm): Term
    {
        $taxonomy = $baseTerm->taxonomy;
        $modelClass = $this->taxonomies->get($taxonomy)->model;

        if ($baseTerm instanceof $modelClass) {
            return $baseTerm;
        }

        return $modelClass::query()->where('taxonomy', $taxonomy)->lockForUpdate()->findOrFail($baseTerm->id);
    }
}
