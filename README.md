# TheMusicDev/Seo

All-in-one SEO for CakePHP 5 sites, from one page index (`seo_pages`): the `<head>` tags (title, description,
canonical, robots, Open Graph, Twitter), structured data (JSON-LD), XML sitemaps, a generated `robots.txt`, and
301/410 redirects for pages that moved or were removed. Your domain code (articles, products, jobs…) gets SEO
without knowing this plugin exists; the host app wires them together through config.

Requires PHP 8.2+ and CakePHP 5.2+. Design record: [`docs/seo-plugin-design.md`](docs/seo-plugin-design.md);
build-time decisions and gotchas: [`docs/decisions.md`](docs/decisions.md).

## Install

```bash
composer require themusicdev/seo
bin/cake plugin load TheMusicDev/Seo
bin/cake migrations migrate -p TheMusicDev/Seo
```

Then add the redirects middleware in `Application::middleware()`, after any asset/trailing-slash middleware and
**before routing** (see "Redirects and 410" below), put `$this->Seo->head()` in your layout (see "Head tags"),
register your subjects (below), and run `bin/cake seo rebuild`.

## Configure (host `config/app.php`)

```php
'Seo' => ['subjects' => [
    // subject key (a table alias for table-backed subjects) => host subject class
    'Articles' => \App\Seo\ArticleSubject::class,
]],
```

Host values win over `config/app_default.php`. A **subject** is a host class
that says which rows are public pages and how one row becomes a page (path,
title, description, lastmod). Table-backed subjects extend `TableSubject` and
implement two methods:

```php
final class ArticleSubject extends TableSubject
{
    protected function query(Table $table): SelectQuery { return $table->find('published'); }

    protected function pageFor(EntityInterface $row): PageData
    {
        return new PageData(
            path: Router::url(['_name' => 'articles.view', 'slug' => $row->get('slug')]),
            title: $row->get('title'),
        );
    }
}
```

The class lives in the host because URLs are host knowledge (design doc A3).

The site's non-database pages (home, about…) are a subject too: extend
`StaticPageSubject`, list the pages in `pages()` (`id => PageData`, no `lastmod`),
and register it under any free key:

```php
'Seo' => ['subjects' => ['static' => \App\Seo\StaticPagesSubject::class]],
```

## Use

`bin/cake seo rebuild` rebuilds the `seo_pages` index from the subjects: creates
missing pages, updates changed ones, marks pages that are no longer public
`gone`. Run it on deploy and nightly. Running it twice changes nothing. It exits
non-zero when two pages claim the same path (the first one wins). It streams
subject rows and skips unchanged pages by checksum: about 54 MB and 0.2 s for
50,000 unchanged pages. After a migration that adds columns, run
`bin/cake schema_cache clear` (Cake silently ignores columns its cached schema
does not know).

## Near-live updates: `seo sync`

`bin/cake seo sync <subject> <id>` re-indexes **one row** with the same rules as a
rebuild — a changed path records a redirect, a row that stopped being public goes
`gone` (410), a republished one revives — and touches nothing else. The subject is the
`Seo.subjects` key (`Articles`, `static`), the id its primary
key. It exits non-zero on an unknown subject or when the row's new path is held by a
*live* page of another row (a swap or a clash: only `seo rebuild` can settle that; a path
held by a `gone` page is reused). The nightly rebuild stays the source of truth.

Nothing triggers it for you. To make a publish or edit show up in the index at once,
queue it from wherever the host saves (an admin action, a model event):

```php
$this->fetchTable('Queue.QueuedJobs')->createJob('Queue.Execute', [
    'command' => 'bin/cake',
    'params' => ['seo', 'sync', 'Articles', (string)$article->id],
]);
```

(or `bin/cake queue add Queue.Execute "bin/cake seo sync <subject> <id>"` by hand), with a
worker running (`bin/cake queue run`). **In production** (debug off) `Queue.Execute`
refuses any command that is not in the allow-list, and the job fails with "is not in
Queue.executeAllowedCommands": add the command verbatim to the host's queue config —
`'Queue' => ['executeAllowedCommands' => ['bin/cake']]`. That entry allows every
`bin/cake` command from a queued job, so only code you wrote should be creating
`Queue.Execute` jobs. `SubjectInterface::row($id)` is what a subject supplies for this
(`TableSubject` and `StaticPageSubject` already do).

## Tests

`vendor/bin/phpunit --testsuite seo` (plugin tests live in `tests/`; the host's
test bootstrap migrates the plugin's tables, so add the plugin to its
`Migrator::runMany()` list).

## Head tags

One call in the layout prints the title, description, canonical, robots, Open Graph and
Twitter tags for the page:

```php
<?= $this->Seo->head() ?>
```

Load the helper once in `AppView::initialize()`: `$this->addHelper('TheMusicDev/Seo.Seo');`.
The page's row in `seo_pages` is found by the request path. Each value comes from the
first of: the `seoOverride` view variable → the page row → the `metaTitle` /
`metaDescription` view variables (pages that are not rows) → the site defaults.

```php
// A page that is not a row (page 2 of a list, a filtered list) says what differs:
$this->set('seoOverride', [
    'title' => 'Articles — page 2',
    'canonical' => Router::url(['_name' => 'articles', '?' => ['page' => 2]], true),
    'robots' => 'noindex,follow',          // also: description, ogType, ogImage
]);
```

Site-wide defaults (host `config/app.php`):

```php
'Seo' => ['site' => [
    'name' => 'Acme',                      // appended to titles: "About — Acme"
    'image' => '/images/og-default.webp',  // default share image (path or URL)
    'imageWidth' => 1200, 'imageHeight' => 630, 'imageType' => 'image/webp',
]],
```

**Extra meta tags on every page** (site verification and the like) go in `Seo.site.meta`: a list of tags, each with
exactly one of `name`, `property`, `http-equiv` or `itemprop`, plus `content`:

```php
'Seo' => ['site' => ['meta' => [
    ['name' => 'google-site-verification', 'content' => env('GSC_TOKEN')],
    ['name' => 'msvalidate.01', 'content' => 'BING-TOKEN'],
    ['name' => 'google-adsense-account', 'content' => 'ca-pub-0000000000000000'],
]]],
```

They print after the Open Graph and Twitter tags and before the JSON-LD, in config order, on **every host** (a
verification tag is harmless on staging). A blank `content`, such as an unset `env()`, skips that tag; a malformed
entry **throws**, so a typo is caught in development. The helper already prints the description, robots, `og:*`
and `twitter:*` tags, so do not repeat those here.

Subjects set `ogType` / `ogImage` per page in `PageData`. The canonical is a real
`<link rel="canonical">`. **Titles and descriptions come from the page index, so run
`bin/cake seo rebuild` on deploy, before traffic** — before the first rebuild a page
renders the bare site name and an empty description.

## robots.txt

`/robots.txt` is generated from config; **delete any static `webroot/robots.txt`** — the web
server would serve it first and shadow the route.

```php
'Seo' => ['robots' => [
    'allowHosts' => ['example.com'],   // ONLY these hosts may be crawled; any other host gets Disallow: /
    'rules' => [
        ['userAgent' => '*', 'allow' => ['/'], 'disallow' => ['/admin', '/files']],
    ],
]]
```

**Set `allowHosts` on every real deployment.** A request for any other host (staging, a preview,
`localhost`) is told `Disallow: /` and gets no sitemap line; an empty list means no restriction.
To say "no host may be crawled" (staging, a preview), set `'allowHosts' => false`: never a computed `[]`, which
means the opposite and opens the site to crawlers.
A crawler obeys only its single most specific group, so list a blocked path in every group it
could match. The `Sitemap:` line is built from the sitemap route and the app's base URL
(`APP_FULL_BASE_URL`). `Disallow` stops crawling but does not remove a page from search results
(that takes `noindex`).

## Redirects and 410

When a page's path changes (a slug renamed, a route moved) the rebuild records the old path
as a **301** to the page; a subject can also declare old paths (`PageData::$redirectsFrom`).
A page that stops being public (unpublished, trashed) answers **410 Gone**, and so does every
old URL that pointed at it. A redirect points at the page itself, so nothing ever chains, and
an old path that becomes a live page again simply stops redirecting.

Install the middleware in the host, **after the trailing-slash redirect and before routing**:

```php
->add(SeoRedirectsMiddleware::fromConfig())
```

```php
'Seo' => ['redirects' => ['skip' => ['/admin', '/files', '/health']]],   // never looked up
```

It queries the database for every other path, so list what is never a page — especially a
health probe. If the lookup fails (database down) the request goes through unchanged and the
failure is logged. Only GET and HEAD are handled. It needs `bin/cake seo rebuild` to have run:
redirects and 410s exist only for what the index knows.

## Structured data (JSON-LD)

`$this->Seo->head()` also prints one `<script type="application/ld+json">` with a single
`@graph`: the **site-wide nodes** from `Seo.site.schema` (Organization, WebSite…), then the
page row's own nodes. A subject puts them in `PageData::$schema`; the rebuild stores them.

```php
// host config/app.php — on every page
'Seo' => ['site' => ['schema' => [
    Schema::organization(name: 'Acme', url: 'https://acme.test', id: 'https://acme.test/#organization'),
    Schema::website(name: 'Acme', url: 'https://acme.test', id: 'https://acme.test/#website',
        publisherId: 'https://acme.test/#organization'),
]]]

// a subject's pageFor() — this page only
return new PageData(path: $path, title: $title, schema: [
    Schema::jobPosting(title: $t, description: $html, datePosted: $date, url: $path,
        employmentType: 'FULL_TIME', salaryMin: 45, salaryUnit: 'HOUR', remote: true, applicantCountry: 'US'),
    Schema::breadcrumbs([['name' => 'Home', 'path' => '/'], ['name' => $t]]),
]);
```

`TheMusicDev\Seo\Schema\Schema` builds `organization`, `website`, `breadcrumbs` and
`jobPosting`; any other schema.org type is just a plain array. Builders leave out every empty
part, never guess (pay needs a valid unit and a positive amount; an unknown `employmentType` is
dropped). `url` / `item` values given as paths are made absolute at render. Output is encoded
with the `JSON_HEX_*` flags so no value can close the script block.

### Spatie schema-org

For any other type (Article, Person, Product…) you can use [`spatie/schema-org`](https://github.com/spatie/schema-org)
objects directly instead of writing arrays. Install it in the host:

```bash
composer require spatie/schema-org     # v5 on PHP 8.4+, v4 on PHP 8.2 / 8.3
```

Anywhere this plugin takes JSON-LD nodes (`PageData::$schema` and `Seo.site.schema`) a node may be a
plain array **or any object with a `toArray()` method**, so you can mix both in one list. The plugin does
not depend on Spatie; it only calls `toArray()`. It then drops the node's root `@context` (the one
`@graph` already carries it; this applies to hand-written arrays too) and stores plain arrays, so
`seo_pages.schema` is the same either way and an unchanged page stays unchanged on `seo rebuild`.

```php
use Spatie\SchemaOrg\Schema;

// a subject's pageFor(): Article with its author inline
return new PageData(path: $path, title: $post->title, ogType: 'article', schema: [
    Schema::article()
        ->headline($post->title)
        ->datePublished($post->published)
        ->dateModified($post->modified)
        ->author(Schema::person()->name($post->author->name)->url('/authors/' . $post->author->slug)),
]);

// host config/app.php: on every page
'Seo' => ['site' => ['schema' => [
    Schema::organization()->name('Acme')->url('/')->sameAs(['https://github.com/acme']),
]]]
```

Keep the author **inline** (as above), not an `@id` reference to another node: the `@graph` is rendered
per page, so a referenced Person would not be on the page, and Google expects the author on the Article.
`url` and `item` paths (`/authors/jane`) are made absolute at render, as for the builders.

Never use Spatie's `toScript()` or `toJson()` here. This plugin encodes the graph itself, with the
`JSON_HEX_*` flags; `toScript()` had a script-injection bug before 4.0.2 / 3.23.2.

## URL form

The plugin stores and lists paths **exactly as your subjects return them** and never
normalizes them. So: pick one URL form (we use no trailing slash), **build every
path with the router** (`Router::url(['_name' => 'articles.view', 'slug' => $slug])`,
never typed by hand), and make the host redirect the other form — see
`TheMusicDev/TrailingSlash`. Redirecting is host policy, not this plugin's job. The one
rule that matters here: a page's stored path, its sitemap URL and its canonical tag
must all be the same string. (The host's `AstroUrlMigrationTest` pins that.)

## Sitemap

Served automatically once the plugin is loaded and `bin/cake seo rebuild` has
run: `/sitemap-index.xml` lists one file per subject with
live pages, e.g. `/sitemap-job-postings.xml`. A page that stops being public
leaves the sitemap on the next rebuild. `robots.txt` advertises the index
automatically (see below).

**The index URL is configurable.** It defaults to `/sitemap-index.xml` (the name
Astro published, so existing submissions keep working). To serve the more
guessable `/sitemap.xml` instead, set `Seo.sitemap.indexPath`:

```php
'Seo' => ['sitemap' => ['indexPath' => '/sitemap.xml']],   // host config/app.php, optional
```

- Only the one configured name is served; there is no alias. The `Sitemap:` line
  in `robots.txt` follows it.
- **Switching names loses the old URL.** `/sitemap-index.xml` then answers 404
  (it reads as a subject called `index`). If you submitted the old URL to Search
  Console or Bing, add your own 301 in the host's routes, e.g.
  `$routes->redirect('/sitemap-index.xml', ['_name' => 'seo.sitemap'], ['status' => 301]);`
- **Delete any static `webroot/sitemap.xml`** (or whatever name you chose): the web
  server would serve it first and shadow the route, as with `robots.txt`.
- The value must start with `/`, end with `.xml` and use only letters, digits,
  `-`, `_`, `.` and `/`; anything else **throws** when the routes load. A name
  shaped like a subject file, `/sitemap-<slug>.xml` (other than the default),
  also throws, because the index route would shadow the subject with that slug.

A subject with more than `Seo.sitemap.pageSize` pages (default 10,000; the
protocol allows 50,000) is split: the first file keeps the plain name, the rest
are `/sitemap-job-postings-2.xml`, `-3.xml`…, all listed in the index. Sitemaps
are built from plain rows, so memory stays flat at any size.

```php
'Seo' => ['sitemap' => ['pageSize' => 10000]],   // host config/app.php, optional
```

## Gotchas

Build-time gotchas are in [`docs/decisions.md`](docs/decisions.md). The one that
bites first: plugin tables must be migrated on the dev **and** test databases.
