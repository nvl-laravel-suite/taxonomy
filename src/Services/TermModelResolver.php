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
        $id = $term instanceof Term
            ? $term->getRawOriginal($term->getKeyName())
            : $term;

        if (! is_string($id)) {
            throw new InvalidArgumentException('A canonical taxonomy term identifier is required.');
        }

        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel(Term::class, [$id]);
        }
        $baseTerm = TermModelRegistry::query()->lockForUpdate()->findOrFail($id);
        $taxonomy = $baseTerm->taxonomy;

        $modelClass = $this->taxonomies->get($taxonomy)->model;

        if ($baseTerm instanceof $modelClass) {
            return $baseTerm;
        }

        return $modelClass::query()->where('taxonomy', $taxonomy)->lockForUpdate()->findOrFail($id);
    }
}
