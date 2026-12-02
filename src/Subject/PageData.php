<?php
declare(strict_types=1);

namespace TheMusicDev\Seo\Subject;

use DateTimeInterface;

/**
 * What a subject says about one public page. `path` is the canonical path
 * (no scheme or host, trailing slash exactly as the canonical tag emits it).
 * Fields beyond title and description (robots, schema, og type/image,
 * redirectsFrom) default to null or empty, so a subject sets only what it knows.
 */
final readonly class PageData
{
    /**
     * @param string $path Canonical path, e.g. `/careers/some-role/`.
     * @param string $title Page title.
     * @param string|null $description Meta description.
     * @param \DateTimeInterface|null $lastmod Last change, for the sitemap; null when unknown.
     * @param string|null $robots Robots meta value, e.g. `noindex`.
     * @param list<array<string, mixed>|object>|null $schema JSON-LD nodes for this page's `@graph`: plain arrays,
     *   or objects with a `toArray()` method such as `spatie/schema-org` types. Stored as plain arrays with the
     *   root `@context` dropped (see `Schema::nodes()`).
     * @param string|null $ogType Open Graph type (`article`…); the head helper defaults to `website`.
     * @param string|null $ogImage Open Graph image, a path or URL; the site default image when null.
     * @param list<string> $redirectsFrom Old paths of this page that should 301 to it (a legacy
     *   column, a slug history…). The class can only list URLs it can know; it cannot invent them.
     */
    public function __construct(
        public string $path,
        public string $title,
        public ?string $description = null,
        public ?DateTimeInterface $lastmod = null,
        public ?string $robots = null,
        public ?array $schema = null,
        public ?string $ogType = null,
        public ?string $ogImage = null,
        public array $redirectsFrom = [],
    ) {
    }
}
