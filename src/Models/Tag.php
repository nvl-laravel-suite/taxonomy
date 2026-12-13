<?php

declare(strict_types=1);

namespace Nvl\Taxonomy\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Nvl\Taxonomy\Concerns\BelongsToTaxonomy;
use Nvl\Taxonomy\Database\Factories\TermFactory;

/**
 * Convenience flat term model for the built-in tag vocabulary.
 */
class Tag extends Term
{
    use BelongsToTaxonomy;

    protected static string $taxonomy = 'tag';

    /**
     * Return a Term fixture in the specialized native vocabulary.
     *
     * @internal
     *
     * @return TermFactory
     */
    protected static function newFactory(): Factory
    {
        return TermFactory::new()->tag();
    }
}
