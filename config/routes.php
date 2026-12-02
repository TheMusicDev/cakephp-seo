<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Routing\RouteBuilder;

return static function (RouteBuilder $builder): void {
    // Sitemap: the index lives at `Seo.sitemap.indexPath` (default /sitemap-index.xml, the name
    // Astro published, so existing submissions keep working; set '/sitemap.xml' for the
    // guessable name). It is what robots.txt advertises, and each subject with live pages gets
    // /sitemap-{subject-slug}.xml. Only the one configured name is served, with no alias, so a
    // host that changes it loses the old URL and adds its own redirect if it submitted that.
    // The index route comes first so `index` is never read as a subject slug.
    $indexPath = Configure::read('Seo.sitemap.indexPath', '/sitemap-index.xml');
    // A malformed value throws here, at route load, rather than quietly serving a wrong URL.
    // A name shaped like a subject file would shadow that subject (the index route wins), so
    // only the default /sitemap-index.xml may have that shape.
    if (
        !is_string($indexPath)
        || !preg_match('#^(/[A-Za-z0-9_.-]+)+\.xml$#', $indexPath)
        || str_contains($indexPath, '..')
    ) {
        throw new InvalidArgumentException(
            'Seo.sitemap.indexPath must start with "/", end with ".xml" and use only letters, digits, '
            . '"-", "_", "." and "/" (for example "/sitemap.xml"); got ' . var_export($indexPath, true) . '.',
        );
    }
    if ($indexPath !== '/sitemap-index.xml' && preg_match('#^/sitemap-[a-z0-9-]+\.xml$#', $indexPath)) {
        throw new InvalidArgumentException(
            "Seo.sitemap.indexPath \"{$indexPath}\" looks like a subject sitemap (/sitemap-{name}.xml) and would "
            . 'hide the subject with that slug; pick another name such as "/sitemap.xml".',
        );
    }

    $builder->plugin('TheMusicDev/Seo', ['path' => '/'], static function (RouteBuilder $routes) use ($indexPath): void {
        // Named so the robots.txt sitemap line is built from the route, not typed.
        $routes->get($indexPath, ['controller' => 'Sitemap', 'action' => 'index'], 'seo.sitemap');
        $routes->get('/sitemap-{name}.xml', ['controller' => 'Sitemap', 'action' => 'view'])
            ->setPatterns(['name' => '[a-z0-9-]+'])
            ->setPass(['name']);

        // robots.txt, generated from Seo.robots (a static webroot/robots.txt would shadow it).
        $routes->get('/robots.txt', ['controller' => 'Robots', 'action' => 'index'], 'seo.robots');
    });
};
