<?php

declare(strict_types=1);

namespace Nvl\Taxonomy\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Nvl\Support\Contracts\LocaleCatalog;

/**
 * Generates and validates stable canonical taxonomy slugs independent of the request locale.
 */
class SlugGenerator
{
    /**
     * Create the slug generator over the installation's content locale catalogue.
     */
    public function __construct(
        private readonly LocaleCatalog $locales,
    ) {}

    /**
     * Generate a stable canonical slug from display input.
     *
     * Transliteration uses `nvl-taxonomy.slugs.locale`, or the installation's default content
     * locale when it is null, so the same input yields the same slug for every request locale.
     */
    public function generate(string $source): string
    {
        $configuredLocale = config('nvl-taxonomy.slugs.locale');
        $locale = is_string($configuredLocale) && $configuredLocale !== ''
            ? $configuredLocale
            : $this->locales->default();

        $slug = Str::slug($source, '-', $locale);

        if (empty($slug)) {
            $slug = Str::slug(Str::ascii($source, $locale), '-');

            if (empty($slug)) {
                $slug = 'term-'.substr(md5($source), 0, 8);
            }
        }

        return $slug;
    }

    /**
     * Require a lowercase ASCII slug in canonical kebab-case.
     */
    public function assertCanonical(string $slug): void
    {
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) !== 1
            || Str::isUuid($slug)) {
            throw new InvalidArgumentException(
                "Taxonomy slug [{$slug}] must use canonical lowercase kebab-case and cannot be a UUID.",
            );
        }
    }
}
