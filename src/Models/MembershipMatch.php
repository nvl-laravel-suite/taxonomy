<?php

declare(strict_types=1);

namespace Nvl\Taxonomy\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Nvl\Support\Config\PackageStorage;
use Nvl\Support\Relations\StringBelongsTo;
use Nvl\Support\Relations\StringMorphTo;
use Nvl\Taxonomy\Definitions\Tables\TaxonomyTables;
use Nvl\Taxonomy\Enums\TaxonomyMembershipMode;
use Nvl\Taxonomy\Support\TaxonomyConfiguration;

/**
 * Stores the latest reviewed provider proposal per owner, taxonomy and source, including shadow decisions.
 *
 * @property string $id
 * @property string $owner_type
 * @property string $owner_id
 * @property string $taxonomy
 * @property string $source
 * @property list<string> $proposal Proposed term ids or slugs; empty when the provider proposes no terms.
 * @property TaxonomyMembershipMode $mode
 * @property CarbonImmutable $matched_at
 * @property-read Model $owner
 *
 * @api
 */
final class MembershipMatch extends Model
{
    use HasUuids;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'proposal' => 'array',
            'mode' => TaxonomyMembershipMode::class,
            'matched_at' => 'immutable_datetime',
        ];
    }

    /**
     * Return the owner whose memberships the provider proposed.
     *
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return StringMorphTo::forModel($this, 'owner_id', 'owner_type', 'owner');
    }

    /**
     * Use StringBelongsTo for varchar owner_id lookups so whereHasMorph('owner', ...) works on PostgreSQL UUID owners.
     *
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param  Builder<TRelatedModel>  $query
     * @param  TDeclaringModel  $child
     * @param  string  $foreignKey
     * @param  string  $ownerKey
     * @param  string  $relation
     * @return BelongsTo<TRelatedModel, TDeclaringModel>
     */
    protected function newBelongsTo(Builder $query, Model $child, $foreignKey, $ownerKey, $relation)
    {
        if ($foreignKey === 'owner_id') {
            return new StringBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
        }

        return parent::newBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
    }

    /**
     * Return the configured membership matches table.
     */
    public function getTable(): string
    {
        return TaxonomyConfiguration::table(TaxonomyTables::MembershipMatches);
    }

    /**
     * Return the configured taxonomy storage connection.
     */
    public function getConnectionName(): ?string
    {
        return PackageStorage::connectionName($this->connection ?? PackageStorage::connection('taxonomy') ?? parent::getConnectionName());
    }
}
