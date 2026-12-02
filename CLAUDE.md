# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

`themusicdev/seo`: a CakePHP 5.2+ / PHP 8.2+ plugin (namespace `TheMusicDev\Seo`). One page index table (`seo_pages`) drives head meta tags, JSON-LD, XML sitemaps, a generated `robots.txt`, and 301/410 redirects. `README.md` is the user-facing reference for config and behavior. `docs/seo-plugin-design.md` is the design of record (decisions labelled A1…, G4, D3…). `docs/decisions.md` logs build-time decisions and gotchas per feature (F7, F8…). Check both before changing behavior.

## Commands

Tests need MariaDB (never sqlite). Start the test DB first (port 3308, db `seo_test`; override with `DATABASE_TEST_URL`):

```bash
docker compose up -d --wait dbtest
composer test                                   # phpunit (suite "seo", tests/TestCase/)
vendor/bin/phpunit tests/TestCase/Lib/PageIndexerTest.php
vendor/bin/phpunit --filter testName
composer cs-check / composer cs-fix             # phpcs / phpcbf, CakePHP standard over src, tests, config
composer stan                                   # phpstan level 8 over src/ only
composer check                                  # test + cs-check + stan
```

CI runs PHP 8.2–8.5 plus a `--prefer-lowest` run on 8.2. The captainhook pre-commit hook runs phpcs, phpstan and phpunit, so commits fail unless `vendor/` is installed and the `dbtest` container is up. Commit messages must be Conventional Commits (`commit-msg` hook).

## Architecture

**Subjects feed the index; everything else reads it.**

- **Subjects** (`src/Subject/`): host-owned classes, registered in `Seo.subjects` (`key => class`; the key is a table alias for table-backed ones). `SubjectInterface` says which rows are public (`rows()`, `row($id)`) and how a row becomes a `PageData`. Hosts extend `TableSubject` (implement `query()` and `pageFor()`) or `StaticPageSubject` (list pages in `pages()`). Subjects live in the host, not here, because URLs are host knowledge.
- **`Lib\PageIndexer`**: the one writer of `seo_pages` and `seo_redirects`.
  - `rebuild` (`SeoRebuildCommand`, `bin/cake seo rebuild`) is the source of truth. It streams rows and skips unchanged pages by checksum. A path may belong to only one page, so the first claim wins and a clash is reported (non-zero exit). A page whose path is still held by an unprocessed stored page is deferred to the end of the run. Pages that are no longer public become `gone`.
  - `sync($key, $id)` (`SeoSyncCommand`) re-indexes one row through the same `store()` path. It refuses when a *live* page of another row holds the new path. It never touches other rows.
  - A path change records a 301 to the page row. `PageData::$redirectsFrom` declares more. Redirects point at the page row, so they never chain, and a path that becomes live again stops redirecting.
- **Readers**:
  - `SeoHelper::head()` prints all head tags and one JSON-LD `@graph`. It finds the page row by request path. Value precedence is `seoOverride` view var → page row → `metaTitle`/`metaDescription` view vars → `Seo.site` defaults.
  - `Lib\Sitemap` plus `SitemapController` serve `/sitemap-index.xml` and one file per subject, split at `Seo.sitemap.pageSize`.
  - `Lib\Robots` plus `RobotsController` serve `/robots.txt` from `Seo.robots`. `allowHosts` is the safety switch: when non-empty, any unlisted host gets `Disallow: /`. Empty (the default) restricts nothing, so a computed "no host may be crawled" as `[]` opens the site to crawlers (issue #5).
  - `Middleware\SeoRedirectsMiddleware` answers 301/410 for GET and HEAD from the DB. It must sit after the trailing-slash redirect and before routing. If the DB lookup fails, it logs and lets the request through.
- `Schema\Schema` has the JSON-LD builders (`organization`, `website`, `breadcrumbs`, `jobPosting`). They omit empty parts rather than guess.
- **Config**: `config/bootstrap.php` merges `config/app_default.php` *under* the host's `Seo` block with a shallow per-key `+`, so host values win. Routes come from `config/routes.php` (`SeoPlugin::$routesEnabled`). Migrations are in `config/Migrations/`.

## Invariants and gotchas

- The plugin never normalizes paths. The stored path, the sitemap URL and the canonical must be the same string, so paths come from the router and the host picks one trailing-slash form.
- Adding a column means a new migration. Hosts must then run `bin/cake schema_cache clear`, because Cake silently ignores columns its cached schema does not know.
- Test classes can't define `status()` or `run()` methods (final in PHPUnit).
- Tests use `tests/test_app` (a minimal host app) and `tests/Subject/*` fixture subjects. `tests/bootstrap.php` runs the plugin's migrations against the test DB. `tests/environment.php` is the DB-free setup that phpstan also loads.
- phpstan only analyses `src/`.
