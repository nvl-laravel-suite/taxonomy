<?php

declare(strict_types=1);

namespace Nvl\Taxonomy\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Nvl\Taxonomy\Models\Term;
use Nvl\Taxonomy\Services\TermModelRegistry;

/**
 * Builds Term fixture rows and their declared package parents.
 *
 * @extends Factory<Term>
 *
 * @api
 */
final class TermFactory extends Factory
{
    protected $model = Term::class;

    /** Resolve the configured structural root for native factory construction. */
    public function modelName(): string
    {
        return TermModelRegistry::modelClass();
    }

    /**
     * Define the fixture's persisted attributes.
     *
     * @return array<model-property<Term>, mixed>
     */
    public function definition(): array
    {
        return [
            'taxonomy' => 'category',
            'slug' => $this->faker->unique()->slug(3),
            'position' => 0,
            'revision' => 1,
        ];
    }

    /** Build the built-in category vocabulary fixture.
     *
     * @api
     */
    public function category(): static
    {
        return $this->state(['taxonomy' => 'category']);
    }

    /** Build the built-in tag vocabulary fixture.
     *
     * @api
     */
    public function tag(): static
    {
        return $this->state(['taxonomy' => 'tag']);
    }
}
