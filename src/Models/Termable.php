<?php

declare(strict_types=1);

namespace Nvl\Taxonomy\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Nvl\Support\Config\PackageStorage;
use Nvl\Support\Relations\StringBelongsTo;
use Nvl\Support\Relations\StringMorphTo;
use Nvl\Taxonomy\Database\Factories\TermableFactory;
use Nvl\Taxonomy\Definitions\Tables\TaxonomyTables;
use Nvl\Taxonomy\Services\TermModelRegistry;
use Nvl\Taxonomy\Support\TaxonomyConfiguration;

/**
 * Represents one polymorphic attachment row in the configured termables table.
 *
 * @property string $id
 * @property string $term_id
 * @property string $termable_type
 * @property int|string $termable_id
 * @property string $taxonomy
 * @property int $position
 * @property int|null $member_position
 * @property string|null $membership_source
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Term $term
 * @property-read Model $termable
 *
 * @api
 */
final class Termable extends Model
{
    /** @use HasFactory<TermableFactory> */
    use HasFactory;

    use HasUuids;

    /** @var list<string> */
    protected $fillable = [
        'id',
        'term_id',
        'termable_type',
        'termable_id',
        'taxonomy',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'member_position' => 'integer',
        ];
    }

    /**
     * Return the canonical attached taxonomy term.
     *
     * @return BelongsTo<Term, $this>
     */
    public function term(): BelongsTo
    {
        return $this->belongsTo(TermModelRegistry::modelClass(), 'term_id');
    }

    /**
     * Return the polymorphic attachment owner.
     *
     * @return MorphTo<Model, $this>
     */
    public function termable(): MorphTo
    {
        return StringMorphTo::forModel($this, 'termable_id', 'termable_type', 'termable');
    }

    /**
     * Use StringBelongsTo for varchar termable_id lookups so whereHasMorph('termable', ...) works on PostgreSQL UUID owners.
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
        if ($foreignKey === 'termable_id') {
            return new StringBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
        }

        return parent::newBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
    }

    /**
     * Return the configured taxonomy pivot table.
     */
    public function getTable(): string
    {
        return TaxonomyConfiguration::table(TaxonomyTables::Termables);
    }

    /**
     * Return the configured taxonomy storage connection.
     */
    public function getConnectionName(): ?string
    {
        return PackageStorage::connectionName($this->connection ?? PackageStorage::connection('taxonomy') ?? parent::getConnectionName());
    }

    /**
     * Return the package's runtime fixture factory.
     *
     * @internal
     */
    protected static function newFactory(): TermableFactory
    {
        return TermableFactory::new();
    }
}
