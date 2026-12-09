<?php

declare(strict_types=1);

namespace Nvl\Taxonomy\Services;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Nvl\Support\Models\ConfiguredModelResolver;
use Nvl\Support\OwnerRegistry;
use Nvl\Taxonomy\Models\Term;
use ReflectionMethod;

/**
 * Resolves the one configured Term extension through the shared native model identity.
 *
 * @api
 */
final class TermModelRegistry
{
    /** @var class-string<Term>|null */
    private ?string $definition = null;

    private bool $validated = false;

    /** Retain deployment configuration and the shared identity registry. */
    public function __construct(
        private readonly Repository $configuration,
        private readonly OwnerRegistry $identities,
    ) {}

    /**
     * Resolve and freeze the concrete Term class before resource compilation.
     *
     * @internal
     *
     * @return class-string<Term>
     */
    public function prepare(): string
    {
        if ($this->definition !== null) {
            return $this->definition;
        }
        $configured = $this->configuration->get('nvl-taxonomy.models.term', Term::class);
        if (! is_string($configured)) {
            throw new InvalidArgumentException('Term model configuration must name a concrete Term subclass.');
        }
        $class = (new ConfiguredModelResolver)->resolve($configured, Term::class);
        $this->identities->registerReplacement('taxonomy.terms', Term::class, $class);

        return $this->definition = $class;
    }

    /** Validate native capabilities after Laravel installs Eloquent's dispatcher.
     * @return class-string<Term>
     */
    public function termClass(): string
    {
        $class = $this->prepare();
        if (! $this->validated) {
            $model = new $class;
            $base = new Term;
            foreach ($base->getCasts() as $attribute => $cast) {
                if (($model->getCasts()[$attribute] ?? null) !== $cast) {
                    throw new InvalidArgumentException('Configured models must retain required package casts.');
                }
            }
            foreach (['save', 'delete', 'increment', 'decrement', 'incrementQuietly', 'decrementQuietly', 'incrementOrDecrement', 'incrementEach', 'decrementEach', 'incrementEachQuietly', 'decrementEachQuietly', 'incrementOrDecrementEach', 'newQueryForRestoration', 'newQuery', 'newModelQuery', 'registerGlobalScopes', 'newEloquentBuilder', 'newInstance', 'newFromBuilder', 'getConnection'] as $method) {
                if ((new ReflectionMethod($model, $method))->getDeclaringClass()->getName()
                    !== (new ReflectionMethod($base, $method))->getDeclaringClass()->getName()) {
                    throw new InvalidArgumentException('Configured models must retain canonical query and persistence hooks.');
                }
            }
            if ($model->getKeyName() !== $base->getKeyName() || $model->getKeyType() !== 'string' || $model->getIncrementing()) {
                throw new InvalidArgumentException('Configured models must retain native UUID identity.');
            }
            $this->validated = true;
        }

        return $class;
    }

    /**
     * Resolve the immutable model from native framework entry points.
     *
     * @internal
     *
     * @return class-string<Term>
     */
    public static function modelClass(): string
    {
        return Container::getInstance()->make(self::class)->termClass();
    }

    /**
     * Construct the configured root.
     *
     * @internal
     *
     * @param  array<string,mixed>  $attributes
     */
    public static function newInstance(array $attributes = []): Term
    {
        $class = Container::getInstance()->make(self::class)->termClass();

        return new $class($attributes);
    }

    /**
     * Create the exact configured query.
     *
     * @internal
     *
     * @return Builder<Term>
     */
    public static function query(): Builder
    {
        return self::newInstance()->newQuery();
    }
}
