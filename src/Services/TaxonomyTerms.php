<?php

declare(strict_types=1);

namespace Nvl\Taxonomy\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Nvl\Support\Enums\SystemActor;
use Nvl\Support\Events\DomainEventDispatcher;
use Nvl\Taxonomy\Enums\DeleteTermStrategy;
use Nvl\Taxonomy\Enums\TaxonomyMembershipOperation;
use Nvl\Taxonomy\Enums\TermChangeOperation;
use Nvl\Taxonomy\Events\TermChanged;
use Nvl\Taxonomy\Events\TermMerged;
use Nvl\Taxonomy\Exceptions\CircularHierarchyException;
use Nvl\Taxonomy\Exceptions\DuplicateSiblingSlugException;
use Nvl\Taxonomy\Exceptions\InvalidParentException;
use Nvl\Taxonomy\Exceptions\StaleTermVersionException;
use Nvl\Taxonomy\Exceptions\UnsafeTermDeletionException;
use Nvl\Taxonomy\Models\Term;
use Nvl\Taxonomy\Models\Termable;
use Nvl\Taxonomy\Ownership\TaxonomyOwnership;
use Nvl\Taxonomy\Support\TaxonomyConfiguration;
use Nvl\Taxonomy\Support\TaxonomyRegistry;
use Nvl\Taxonomy\Support\TermMergeContext;
use Nvl\Translatable\Enums\TranslationSyncMode;

/**
 * Complete atomic term mutations for registered vocabularies.
 *
 * @api
 */
final readonly class TaxonomyTerms
{
    public function __construct(
        private TermWriter $writer,
        private TaxonomyRegistry $taxonomies,
        private TermModelResolver $terms,
        private TermHierarchy $hierarchy,
        private TermMergeValidator $validator,
        private TaxonomyOwnerRegistry $owners,
        private DomainEventDispatcher $domainEvents,
        private TaxonomyActorPolicy $actors,
        private TaxonomyMembershipGuard $guard,
    ) {}

    /** @param array<string,mixed> $attributes */
    public function create(array $attributes, Authenticatable|SystemActor $actor): Term
    {
        $taxonomy = $attributes['taxonomy'] ?? null;
        if (! is_string($taxonomy) || $taxonomy === '') {
            throw new InvalidArgumentException('A taxonomy identifier is required.');
        }
        $this->actors->authorize($actor, 'create', taxonomy: $taxonomy);
        $definition = $this->taxonomies->get($taxonomy);
        $connection = (new ($definition->model))->getConnectionName();

        return DB::connection($connection)->transaction(function () use ($attributes): Term {
            $term = $this->writer->create($attributes);
            $this->domainEvents->dispatch(new TermChanged(
                $term->id,
                $term->taxonomy,
                TermChangeOperation::Created,
                $term->revision,
            ), $term->getConnection());

            return $term;
        }, TaxonomyConfiguration::transactionAttempts());
    }

    /** @param array<string,mixed> $attributes */
    public function update(
        Term|string $term,
        array $attributes,
        Authenticatable|SystemActor $actor,
        TranslationSyncMode $mode = TranslationSyncMode::Patch,
    ): Term {
        $termId = $term instanceof Term
            ? $term->getRawOriginal($term->getKeyName())
            : $term;

        if (! is_string($termId)) {
            throw new InvalidArgumentException('A canonical taxonomy term identifier is required.');
        }
        $connection = TermModelRegistry::newInstance()->getConnectionName();

        return DB::connection($connection)->transaction(function () use (
            $termId,
            $attributes,
            $mode,
            $actor,
        ): Term {
            $resolvedTerm = $this->terms->lock($termId);
            $this->taxonomies->get($resolvedTerm->taxonomy);
            $this->actors->authorize($actor, 'update', $resolvedTerm, $resolvedTerm->taxonomy);

            $updated = $this->writer->update($resolvedTerm, $attributes, $mode);
            $this->domainEvents->dispatch(new TermChanged(
                $updated->id,
                $updated->taxonomy,
                TermChangeOperation::Updated,
                $updated->revision,
            ), $updated->getConnection());

            return $updated;
        }, TaxonomyConfiguration::transactionAttempts());
    }

    public function delete(
        Term|string $term,
        int $expectedRevision,
        Authenticatable|SystemActor $actor,
        DeleteTermStrategy $strategy = DeleteTermStrategy::Restrict,
        ?string $reparentTo = null,
    ): bool {
        $connection = TermModelRegistry::newInstance()->getConnectionName();

        return DB::connection($connection)->transaction(function () use (
            $term,
            $expectedRevision,
            $strategy,
            $reparentTo,
            $actor,
        ): bool {
            $term = $this->terms->lock($term);
            $destination = $reparentTo === null ? null : $this->terms->lock($reparentTo);
            $actor = $this->actors->authorize($actor, 'delete', $term, $term->taxonomy, $destination);

            if ($term->revision !== $expectedRevision) {
                throw StaleTermVersionException::forTerm($term->id);
            }

            $hasAttachments = $term->attachments()->exists();
            $hasChildren = $term->children()->exists();

            if ($strategy === DeleteTermStrategy::Restrict && ($hasAttachments || $hasChildren)) {
                throw UnsafeTermDeletionException::because(
                    'Attached terms or terms with children require an explicit deletion strategy.',
                );
            }

            $descendants = $strategy === DeleteTermStrategy::Cascade ? $this->hierarchy->descendants($term) : new Collection;
            if ($strategy !== DeleteTermStrategy::Restrict) {
                $removed = [$term->id, ...$descendants->modelKeys()];
                $this->guard->reviewAttachedOwners(
                    $term->taxonomy,
                    $term->getConnection()->table((new Termable)->getTable())->where('taxonomy', $term->taxonomy)->whereIn('term_id', $removed),
                    $actor,
                    TaxonomyMembershipOperation::Delete,
                    static fn (array $current): array => array_values(array_diff($current, $removed)),
                );
            }

            if ($strategy === DeleteTermStrategy::Reparent) {
                if ($reparentTo === $term->id) {
                    throw new CircularHierarchyException(
                        'A deleted term cannot be its own reparenting destination.',
                    );
                }

                $children = $term->children()
                    ->lockForUpdate()
                    ->get();

                $this->hierarchy->validateMoves($children, $reparentTo, $term->id);
                $this->releaseSiblingSlug($term, $children);

                foreach ($children as $child) {
                    $child->parent_id = $reparentTo;
                    $this->saveTerm($child);
                    $this->domainEvents->dispatch(new TermChanged(
                        $child->id,
                        $child->taxonomy,
                        TermChangeOperation::Moved,
                        $child->revision,
                    ), $child->getConnection());
                }
            } elseif ($strategy === DeleteTermStrategy::Cascade) {
                foreach ($descendants->reverse() as $descendant) {
                    $descendant->attachments()->delete();
                    $this->domainEvents->dispatch(new TermChanged(
                        $descendant->id,
                        $descendant->taxonomy,
                        TermChangeOperation::Deleted,
                        $descendant->revision,
                    ), $descendant->getConnection());
                    $descendant->delete();
                }
            } elseif ($hasChildren) {
                throw UnsafeTermDeletionException::because(
                    'The selected deletion strategy does not handle child terms.',
                );
            }

            if ($strategy !== DeleteTermStrategy::Restrict) {
                $term->attachments()->delete();
            }

            $this->domainEvents->dispatch(new TermChanged(
                $term->id,
                $term->taxonomy,
                TermChangeOperation::Deleted,
                $term->revision,
            ), $term->getConnection());

            return (bool) $term->delete();
        }, TaxonomyConfiguration::transactionAttempts());
    }

    public function move(
        Term|string $term,
        Term|string|null $parent,
        Authenticatable|SystemActor $actor,
        int $position,
        int $expectedRevision,
    ): Term {
        $parentId = $parent instanceof Term ? $parent->getRawOriginal($parent->getKeyName()) : $parent;
        if ($parentId !== null && ! is_string($parentId)) {
            throw new InvalidArgumentException('A canonical parent identifier is required.');
        }
        if ($position < 0 || $position > Term::MAXIMUM_POSITION) {
            throw new InvalidArgumentException('Taxonomy term positions must be between 0 and '.Term::MAXIMUM_POSITION.'.');
        }

        $connection = TermModelRegistry::newInstance()->getConnectionName();

        return DB::connection($connection)->transaction(function () use (
            $term,
            $parentId,
            $position,
            $expectedRevision,
            $actor,
        ): Term {
            $term = $this->terms->lock($term);
            try {
                $parent = $parentId === null ? null : $this->terms->lock($parentId);
            } catch (ModelNotFoundException) {
                throw InvalidParentException::forTerm($term->taxonomy, $parentId);
            }
            $this->actors->authorize($actor, 'move', $term, $term->taxonomy, $parent);

            if ($term->revision !== $expectedRevision) {
                throw StaleTermVersionException::forTerm($term->id);
            }

            $this->hierarchy->validateMoves(new Collection([$term]), $parentId);

            $term->parent_id = $parentId;
            $term->position = $position;
            $this->saveTerm($term);
            $this->domainEvents->dispatch(new TermChanged(
                $term->id,
                $term->taxonomy,
                TermChangeOperation::Moved,
                $term->revision,
            ), $term->getConnection());

            return $term->refresh()->load('translations');
        }, TaxonomyConfiguration::transactionAttempts());
    }

    public function merge(
        Term|string $source,
        Term|string $destination,
        Authenticatable|SystemActor $actor,
        int $expectedSourceRevision,
        int $expectedDestinationRevision,
    ): Term {
        $sourceId = $source instanceof Term
            ? $source->getRawOriginal($source->getKeyName())
            : $source;
        $destinationId = $destination instanceof Term
            ? $destination->getRawOriginal($destination->getKeyName())
            : $destination;

        if (! is_string($sourceId) || ! is_string($destinationId)) {
            throw new InvalidArgumentException('Canonical merge term identifiers are required.');
        }
        $connection = $this->connectionFor();

        return DB::connection($connection)->transaction(function () use (
            $sourceId,
            $destinationId,
            $expectedSourceRevision,
            $expectedDestinationRevision,
            $connection,
            $actor,
        ): Term {
            [$context, $actor, $ownerScope] = $this->prepareMerge($connection, $sourceId, $destinationId, $expectedSourceRevision, $expectedDestinationRevision, $actor);
            $source = $context->source;
            $destination = $context->destination;
            $table = (new Termable)->getTable();
            $database = DB::connection($connection);
            $destinationAttachments = $database
                ->table($table)
                ->where('term_id', $destination->id)
                ->when(is_string($ownerScope), static fn ($query) => $query->where('owner_scope_key', $ownerScope))
                ->lockForUpdate()
                ->get(['termable_type', 'termable_id']);
            $destinationAttachmentKeys = [];

            foreach ($destinationAttachments as $attachment) {
                $destinationAttachmentKeys[$this->attachmentKey($attachment)] = true;
            }

            $database->table($table)
                ->where('term_id', $source->id)
                ->when(is_string($ownerScope), static fn ($query) => $query->where('owner_scope_key', $ownerScope))
                ->lockForUpdate()
                ->orderBy('id')
                ->chunkById(250, function ($attachments) use (
                    $database,
                    $table,
                    $destination,
                    $destinationAttachmentKeys,
                    $ownerScope,
                ): void {
                    $duplicates = [];
                    $transferable = [];

                    foreach ($attachments as $attachment) {
                        $this->assertAttachmentOwner($attachment, $ownerScope);
                        $key = $this->attachmentKey($attachment);
                        $attachmentId = $this->attachmentId($attachment);

                        // Same rule as mergedMembership(): drop the source beside an attached destination, else replace it in place.
                        if (isset($destinationAttachmentKeys[$key])) {
                            $duplicates[] = $attachmentId;
                        } else {
                            $transferable[] = $attachmentId;
                        }
                    }

                    if ($duplicates !== []) {
                        $database->table($table)->whereIn('id', $duplicates)
                            ->when(is_string($ownerScope), static fn ($query) => $query->where('owner_scope_key', $ownerScope))
                            ->delete();
                    }

                    if ($transferable !== []) {
                        $database->table($table)->whereIn('id', $transferable)
                            ->when(is_string($ownerScope), static fn ($query) => $query->where('owner_scope_key', $ownerScope))
                            ->update([
                                'term_id' => $destination->id,
                                'updated_at' => now(),
                            ]);
                    }
                });

            $this->releaseSiblingSlug($source, $context->children);

            foreach ($context->children as $child) {
                $child->parent_id = $destination->id;
                $this->saveTerm($child);
                $this->domainEvents->dispatch(new TermChanged(
                    $child->id,
                    $child->taxonomy,
                    TermChangeOperation::Moved,
                    $child->revision,
                ), $child->getConnection());
            }

            $destination->revision++;
            $destination->save();
            $this->domainEvents->dispatch(new TermChanged(
                $destination->id,
                $destination->taxonomy,
                TermChangeOperation::Merged,
                $destination->revision,
            ), $destination->getConnection());
            $this->domainEvents->dispatch(new TermChanged(
                $source->id,
                $source->taxonomy,
                TermChangeOperation::Deleted,
                $source->revision,
            ), $source->getConnection());
            $source->delete();
            $this->domainEvents->dispatch(new TermMerged($source->id, $destination->id, $destination->taxonomy, $destination->revision), $database);

            return $destination->refresh()->load('translations');
        }, TaxonomyConfiguration::transactionAttempts());
    }

    public function rebuild(Authenticatable|SystemActor $actor, ?string $taxonomy = null, bool $dryRun = false): int
    {
        $this->actors->authorize($actor, 'rebuild', taxonomy: $taxonomy);
        $connection = TermModelRegistry::newInstance()->getConnectionName();

        return DB::connection($connection)->transaction(function () use ($taxonomy, $dryRun): int {
            $changes = 0;

            foreach ($this->terms($taxonomy, lock: ! $dryRun)
                ->groupBy(static fn (Term $term): string => $term->taxonomy.'|'.$term->parent_key) as $children) {
                foreach ($children->values() as $index => $child) {
                    if ($child->position === $index) {
                        continue;
                    }

                    $changes++;

                    if ($dryRun) {
                        continue;
                    }

                    $child->position = $index;
                    $child->save();
                    $this->domainEvents->dispatch(new TermChanged(
                        $child->id,
                        $child->taxonomy,
                        TermChangeOperation::Reordered,
                        $child->revision,
                    ), $child->getConnection());
                }
            }

            return $changes;
        }, TaxonomyConfiguration::transactionAttempts());
    }

    public function validateMerge(
        Term|string $source,
        Term|string $destination,
        Authenticatable|SystemActor $actor,
        int $expectedSourceRevision,
        int $expectedDestinationRevision,
    ): void {
        $sourceId = $source instanceof Term
            ? $source->getRawOriginal($source->getKeyName())
            : $source;
        $destinationId = $destination instanceof Term
            ? $destination->getRawOriginal($destination->getKeyName())
            : $destination;

        if (! is_string($sourceId) || ! is_string($destinationId)) {
            throw new InvalidArgumentException('Canonical merge term identifiers are required.');
        }
        $connection = $this->connectionFor();

        DB::connection($connection)->transaction(
            fn () => $this->prepareMerge($connection, $sourceId, $destinationId, $expectedSourceRevision, $expectedDestinationRevision, $actor),
            TaxonomyConfiguration::transactionAttempts(),
        );
    }

    /**
     * Run every merge check that precedes mutation, so a preview and the write accept and reject the same merges.
     *
     * @return array{0: TermMergeContext, 1: Authenticatable|SystemActor, 2: string|null}
     */
    private function prepareMerge(
        ?string $connection,
        string $sourceId,
        string $destinationId,
        int $expectedSourceRevision,
        int $expectedDestinationRevision,
        Authenticatable|SystemActor $actor,
    ): array {
        $context = $this->validator->validate($sourceId, $destinationId, $expectedSourceRevision, $expectedDestinationRevision);
        $source = $context->source;
        $destination = $context->destination;
        $actor = $this->actors->authorize($actor, 'merge', $source, $source->taxonomy, $destination);
        $ownerScope = null;
        if (TaxonomyOwnership::declared()) {
            $ownerScope = $source->getRawOriginal('owner_scope_key');
            if (! is_string($ownerScope)) {
                throw TaxonomyOwnership::violation('A merged Taxonomy term lacks owner scope.');
            }
        }
        $this->guard->reviewAttachedOwners(
            $source->taxonomy,
            DB::connection($connection)->table((new Termable)->getTable())->where('taxonomy', $source->taxonomy)->where('term_id', $source->id)
                ->when(is_string($ownerScope), static fn ($query) => $query->where('owner_scope_key', $ownerScope)),
            $actor,
            TaxonomyMembershipOperation::Merge,
            static fn (array $current, array $positions): array => self::mergedMembership($current, $positions, $source->id, $destination->id),
        );

        return [$context, $actor, $ownerScope];
    }

    /**
     * Return one owner's ordered term ids after a merge, exactly as the attachment rows are written and read back.
     *
     * An owner already attached to the destination loses the source row and keeps the destination where it is;
     * otherwise the source row becomes the destination at the source's position, re-read by position then term id.
     *
     * @param  list<string>  $current
     * @param  array<string, int>  $positions
     * @return list<string>
     */
    private static function mergedMembership(array $current, array $positions, string $source, string $destination): array
    {
        if (in_array($destination, $current, true)) {
            return array_values(array_filter($current, static fn (string $id): bool => $id !== $source));
        }
        $positions[$destination] = $positions[$source];
        $merged = array_map(static fn (string $id): string => $id === $source ? $destination : $id, $current);
        usort($merged, static fn (string $left, string $right): int => $positions[$left] <=> $positions[$right] ?: strcmp($left, $right));

        return $merged;
    }

    private function attachmentKey(object $attachment): string
    {
        $attributes = get_object_vars($attachment);
        $type = $attributes['termable_type'] ?? null;
        $identifier = $attributes['termable_id'] ?? null;

        if (! is_string($type) || (! is_string($identifier) && ! is_int($identifier))) {
            throw new LogicException('A taxonomy attachment contains an invalid owner identifier.');
        }

        return $type.'|'.$identifier;
    }

    private function attachmentId(object $attachment): string
    {
        $identifier = get_object_vars($attachment)['id'] ?? null;

        if (! is_string($identifier)) {
            throw new LogicException('A taxonomy attachment contains an invalid row identifier.');
        }

        return $identifier;
    }

    private function assertAttachmentOwner(object $attachment, mixed $ownerScope): void
    {
        if (! is_string($ownerScope)) {
            return;
        }
        $attributes = get_object_vars($attachment);
        $type = $attributes['termable_type'] ?? null;
        $identifier = $attributes['termable_id'] ?? null;
        $modelClass = is_string($type) ? ($this->owners->all()[$type] ?? null) : null;
        if (! is_string($modelClass) || (! is_string($identifier) && ! is_int($identifier))) {
            throw TaxonomyOwnership::violation('A Taxonomy attachment has an unknown canonical owner.');
        }
        $owner = (new $modelClass)->newQueryWithoutScopes()->whereKey($identifier)->first();
        if (! $owner instanceof Model
            || $this->owners->resolveForDeletion($owner)->getRawOriginal('owner_scope_key') !== $ownerScope) {
            throw TaxonomyOwnership::violation('A Taxonomy attachment belongs to another owner.');
        }
    }

    /** @return Collection<int,Term> */
    private function terms(?string $taxonomy, bool $lock = false): Collection
    {
        if ($taxonomy !== null && $taxonomy !== '') {
            $definitions = [$this->taxonomies->get($taxonomy)];
        } else {
            $definitions = array_values($this->taxonomies->all());
        }

        /** @var Collection<int,Term> $terms */
        $terms = new Collection;

        foreach ($definitions as $definition) {
            $query = $definition->model::query()
                ->where('taxonomy', $definition->taxonomy);

            if ($lock) {
                $query->lockForUpdate();
            }

            $terms->push(...$query
                ->orderBy('parent_key')
                ->orderBy('position')
                ->orderBy('id')
                ->get()
                ->all());
        }

        return $terms;
    }

    private function connectionFor(): ?string
    {
        return TermModelRegistry::newInstance()->getConnectionName();
    }

    /**
     * Free a removed term's sibling slug before a same-slug child takes its place; the row is deleted in this transaction.
     *
     * @param  Collection<int, Term>  $children
     */
    private function releaseSiblingSlug(Term $removed, Collection $children): void
    {
        if ($children->contains('slug', $removed->slug)) {
            $removed->newQuery()->whereKey($removed->getKey())->update(['slug' => $removed->getKey()]);
        }
    }

    /** Persist a moved or reparented term inside a savepoint so sibling-slug races do not poison outer PostgreSQL transactions. */
    private function saveTerm(Term $term): void
    {
        $connection = $term->getConnection();

        try {
            if ($connection->transactionLevel() > 0) {
                $connection->transaction(static fn (): bool => $term->save());
            } else {
                $term->save();
            }
        } catch (UniqueConstraintViolationException) {
            throw DuplicateSiblingSlugException::forSlug($term->taxonomy, $term->slug);
        }
    }
}
