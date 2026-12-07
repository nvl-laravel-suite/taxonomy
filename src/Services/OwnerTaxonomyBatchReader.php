<?php

declare(strict_types=1);

namespace Nvl\Taxonomy\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Nvl\Support\Enums\SystemActor;
use Nvl\Support\Owners\OwnerBatch;
use Nvl\Taxonomy\Contracts\TaxonomyBatchAuthorization;
use Nvl\Taxonomy\Exceptions\TaxonomyBatchReadException;
use Nvl\Taxonomy\Models\Term;
use Nvl\Taxonomy\Support\TaxonomyConfiguration;
use Nvl\Taxonomy\Support\TaxonomyRegistry;
use Nvl\Translatable\Services\ContentLocale;
use Nvl\Translatable\Services\RelatedTranslationStore;
use stdClass;

/**
 * Reads bounded authorized attachment facts and preloads native term models.
 *
 * @internal
 */
final readonly class OwnerTaxonomyBatchReader
{
    /** Retain canonical admission, SQL policy and translation projection dependencies. */
    public function __construct(
        private TaxonomyBatchOwnerAdmission $owners,
        private TaxonomyRegistry $vocabularies,
        private TaxonomyBatchQueryBuilder $queries,
        private TaxonomyBatchAuthorization $policy,
        private ContentLocale $locale,
        private RelatedTranslationStore $translations,
    ) {}

    /**
     * Read finite requested vocabularies without per-owner or per-term SQL.
     *
     * @param  list<Model>  $owners
     * @param  array<array-key, mixed>  $vocabularies
     * @return array{owners:stdClass,order:list<array{type:string,id:string}>}
     */
    public function read(array $owners, array $vocabularies, Authenticatable|SystemActor $actor, ?string $locale = null): array
    {
        $input = OwnerBatch::fromModels($owners);
        if (! array_is_list($vocabularies) || count($vocabularies) > 20) {
            throw new InvalidArgumentException('Taxonomy batches accept at most twenty declared vocabulary names.');
        }
        $requested = [];
        $locales = [];
        $metadataPaths = [];
        $locale ??= $this->locale->get();
        foreach ($vocabularies as $vocabulary) {
            if (! is_string($vocabulary)) {
                throw new InvalidArgumentException('Every requested taxonomy vocabulary must be a string.');
            }
            $definition = $this->vocabularies->get($vocabulary);
            $prototype = new $definition->model;
            if ($prototype->getConnection() !== TermModelRegistry::newInstance()->getConnection()) {
                throw new TaxonomyBatchReadException('Registered taxonomy terms require the canonical package connection.');
            }
            $translationDefinition = $prototype->translationDefinition();
            $locales[$vocabulary] = $translationDefinition->localeChain($locale);
            $metadataPaths[$vocabulary] = array_keys($definition->metadataRules);
            $requested[$vocabulary] = true;
        }
        $vocabularies = array_keys($requested);
        /** @var array<string, array<array-key, stdClass>> $values */
        $values = [];
        if ($input->isEmpty()) {
            return ['owners' => new stdClass, 'order' => []];
        }
        $admitted = $this->owners->admit($input, $vocabularies);
        $this->policy->authorizeOwners($actor, $admitted, $vocabularies);
        foreach ($admitted->identities() as $identity) {
            $empty = new stdClass;
            foreach ($vocabularies as $vocabulary) {
                $empty->{$vocabulary} = [];
            }
            $values[$identity->type][$identity->id] = $empty;
        }
        if ($vocabularies === []) {
            return $this->result($admitted, $values);
        }
        $termLimit = TaxonomyConfiguration::positiveLimit('bulk_terms', 500);
        /** @var Collection<int, stdClass&object{id: string, term_id: string, termable_type: string, termable_id: string, taxonomy: string, position: int, nvl_taxonomy_rank: int}> $facts */
        $facts = $this->queries->probe($this->queries->batch($admitted, $vocabularies, $this->policy, $actor), $termLimit)->get();
        $ids = [];
        foreach ($facts as $fact) {
            if ($fact->nvl_taxonomy_rank > $termLimit) {
                throw new TaxonomyBatchReadException("A requested owner vocabulary exceeds {$termLimit} visible terms.");
            }
            $ids[$fact->taxonomy][$fact->term_id] = true;
        }
        $terms = [];
        $displayRows = [];
        foreach ($vocabularies as $vocabulary) {
            $vocabularyIds = array_keys($ids[$vocabulary] ?? []);
            if ($vocabularyIds === []) {
                continue;
            }
            $query = $this->queries->terms($vocabulary, $this->policy, $actor);
            $prototype = $query->getModel();
            $paths = $metadataPaths[$vocabulary];
            $columns = ['id', 'taxonomy', 'slug', 'parent_id', 'position', 'revision'];
            if ($paths !== []) {
                $columns[] = 'meta';
            }
            $loaded = $query->whereIn($prototype->getQualifiedKeyName(), $vocabularyIds)
                ->get(array_map($prototype->qualifyColumn(...), $columns));
            foreach ($loaded as $term) {
                if ($paths !== [] && $term->meta !== null) {
                    $term->setAttribute('meta', $this->projectMetadata($term->meta, $paths));
                    $term->syncOriginalAttribute('meta');
                }
                $terms[$vocabulary][$term->id] = $term;
            }
            $definition = $prototype->translationDefinition();
            $translationModel = new $definition->translationModel;
            $translationQuery = $translationModel->newQuery()->withoutEagerLoads();
            $this->translations->scopeQuery($translationQuery, $prototype, $definition);
            $foreignKey = $translationModel->qualifyColumn($definition->foreignKey($prototype->getTable()));
            $translationQuery->whereIn($foreignKey, array_keys($terms[$vocabulary] ?? []));
            $translationQuery->whereIn($translationModel->qualifyColumn($definition->localeKey), $locales[$vocabulary]);
            foreach ($translationQuery->get(array_map($translationModel->qualifyColumn(...), ['id', $definition->foreignKey($prototype->getTable()), $definition->localeKey, 'name', 'description'])) as $row) {
                $ownerId = $row->getAttribute($definition->foreignKey($prototype->getTable()));
                if (! is_string($ownerId)) {
                    throw new TaxonomyBatchReadException('A taxonomy translation has invalid structural ownership.');
                }
                $displayRows[$vocabulary][$ownerId][] = $row;
            }
        }
        foreach ($facts as $fact) {
            $term = $terms[$fact->taxonomy][$fact->term_id] ?? null;
            if (! $term instanceof Term) {
                continue;
            }
            $rows = new \Illuminate\Database\Eloquent\Collection($displayRows[$fact->taxonomy][$fact->term_id] ?? []);
            $term->setRelation('translations', $rows);
            $attached = clone $term;
            $attached->preloadDisplayCopy($locale);
            $attached->setAttribute('pivot_position', $fact->position);
            $vocabularyTerms = $values[$fact->termable_type][$fact->termable_id]->{$fact->taxonomy};
            if (! is_array($vocabularyTerms)) {
                throw new TaxonomyBatchReadException('A vocabulary result must be a term list.');
            }
            $vocabularyTerms[] = $attached;
            $values[$fact->termable_type][$fact->termable_id]->{$fact->taxonomy} = $vocabularyTerms;
        }

        return $this->result($admitted, $values);
    }

    /**
     * @param  array<array-key,mixed>  $metadata
     * @param  list<string>  $paths
     * @return array<array-key,mixed>
     */
    private function projectMetadata(array $metadata, array $paths): array
    {
        if (in_array('*', $paths, true)) {
            return $metadata;
        }

        $projection = [];
        foreach ($metadata as $key => $value) {
            if (in_array((string) $key, $paths, true)) {
                $projection[$key] = $value;

                continue;
            }
            if (! is_array($value)) {
                continue;
            }
            $children = [];
            foreach ($paths as $path) {
                [$head, $tail] = array_pad(explode('.', $path, 2), 2, null);
                if ($tail !== null && ($head === (string) $key || $head === '*')) {
                    $children[] = $tail;
                }
            }
            if ($children !== [] && ($nested = $this->projectMetadata($value, $children)) !== []) {
                $projection[$key] = $nested;
            }
        }

        return $projection;
    }

    /**
     * @param  array<string, array<array-key, stdClass>>  $values
     * @return array{owners: stdClass, order: list<array{type: string, id: string}>}
     */
    private function result(OwnerBatch $batch, array $values): array
    {
        $owners = new stdClass;
        $order = [];
        foreach ($batch->identities() as $identity) {
            $owners->{$identity->type} ??= new stdClass;
            $owners->{$identity->type}->{$identity->id} = $values[$identity->type][$identity->id];
            $order[] = ['type' => $identity->type, 'id' => $identity->id];
        }

        return ['owners' => $owners, 'order' => $order];
    }
}
