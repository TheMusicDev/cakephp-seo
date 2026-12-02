<?php
declare(strict_types=1);

namespace TheMusicDev\Seo\Test\TestCase;

use Cake\Core\Configure;
use Cake\Http\ServerRequest;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use Cake\View\View;
use DateTimeImmutable;
use Spatie\SchemaOrg\Schema as Spatie;
use TheMusicDev\Seo\Lib\PageIndexer;
use TheMusicDev\Seo\Model\Table\SeoPagesTable;
use TheMusicDev\Seo\Model\Table\SeoRedirectsTable;
use TheMusicDev\Seo\Test\Subject\ArraySubject;
use TheMusicDev\Seo\View\Helper\SeoHelper;

/**
 * Real `spatie/schema-org` objects as JSON-LD nodes, end to end: subject, index
 * (stored as plain arrays), head helper. The plugin never references Spatie in
 * src/, so this is the one place the package is exercised.
 */
final class SpatieSchemaOrgTest extends TestCase
{
    private SeoPagesTable $pages;

    private SeoRedirectsTable $redirects;

    private mixed $originalSite;

    protected function setUp(): void
    {
        parent::setUp();
        /** @var \TheMusicDev\Seo\Model\Table\SeoPagesTable $pages */
        $pages = TableRegistry::getTableLocator()->get('TheMusicDev/Seo.SeoPages');
        $this->pages = $pages;
        /** @var \TheMusicDev\Seo\Model\Table\SeoRedirectsTable $redirects */
        $redirects = TableRegistry::getTableLocator()->get('TheMusicDev/Seo.SeoRedirects');
        $this->redirects = $redirects;
        $this->redirects->deleteAll([]);
        $this->pages->deleteAll([]);
        ArraySubject::reset();
        $this->originalSite = Configure::read('Seo.site');
        Configure::write('Seo.site', ['name' => 'Acme']);
    }

    protected function tearDown(): void
    {
        $this->redirects->deleteAll([]);
        $this->pages->deleteAll([]);
        ArraySubject::reset();
        Configure::write('Seo.site', $this->originalSite);
        parent::tearDown();
    }

    /**
     * @return array{subjects: array<string, array{created: int, updated: int, unchanged: int, gone: int}>, conflicts: list<string>, redirects: int}
     */
    private function rebuild(): array
    {
        return (new PageIndexer())->rebuild(['s' => ArraySubject::class]);
    }

    private function head(string $url): string
    {
        $view = new View(new ServerRequest(['url' => $url]));
        /** @var \TheMusicDev\Seo\View\Helper\SeoHelper $seo */
        $seo = $view->loadHelper('Seo', ['className' => SeoHelper::class]);

        return $seo->head();
    }

    /**
     * @return array{'@context': string, '@graph': list<array<string, mixed>>}
     */
    private function graph(string $head): array
    {
        $this->assertSame(1, preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $head, $m));

        return json_decode($m[1][0], true, 512, JSON_THROW_ON_ERROR);
    }

    public function testASubjectsSpatieNodesAreStoredAsPlainArraysAndRenderedInOneGraph(): void
    {
        ArraySubject::$pages = ['s' => ['a' => '/blog/hello']];
        ArraySubject::$schema = [
            Spatie::article()
                ->headline('Hello')
                ->datePublished(new DateTimeImmutable('2026-01-02 03:04:05+00:00'))
                ->author(Spatie::person()->name('Jane')->url('/authors/jane')),
        ];

        $this->assertSame(1, $this->rebuild()['subjects']['s']['created']);

        $expected = [[
            '@type' => 'Article',
            'headline' => 'Hello',
            'datePublished' => '2026-01-02T03:04:05+00:00',
            'author' => ['@type' => 'Person', 'name' => 'Jane', 'url' => '/authors/jane'],
        ]];
        $row = $this->pages->find()->where(['path' => '/blog/hello'])->firstOrFail();
        $this->assertSame($expected, $row->get('schema'), 'stored as plain arrays, no @context');

        // Nothing about the page changed, so a second rebuild writes nothing.
        $this->assertSame(1, $this->rebuild()['subjects']['s']['unchanged']);

        $document = $this->graph($this->head('/blog/hello'));
        $this->assertSame('https://schema.org', $document['@context']);
        $this->assertCount(1, $document['@graph']);
        $article = $document['@graph'][0];
        $this->assertSame('Article', $article['@type']);
        $this->assertSame('Person', $article['author']['@type'], 'the author stays inline');
        $this->assertSame('http://localhost/authors/jane', $article['author']['url']);
        $this->assertArrayNotHasKey('@context', $article);
    }

    public function testAChangedSpatieNodeIsDetected(): void
    {
        ArraySubject::$pages = ['s' => ['a' => '/blog/hello']];
        ArraySubject::$schema = [Spatie::article()->headline('One')];
        $this->rebuild();

        ArraySubject::$schema = [Spatie::article()->headline('Two')];

        $this->assertSame(1, $this->rebuild()['subjects']['s']['updated']);
        $this->assertSame(1, $this->rebuild()['subjects']['s']['unchanged']);
    }

    public function testTheSameNodeAsAnObjectOrAsItsArrayFingerprintsTheSame(): void
    {
        ArraySubject::$pages = ['s' => ['a' => '/blog/hello']];
        $article = Spatie::article()->headline('Hello');
        ArraySubject::$schema = [$article];
        $this->rebuild();

        ArraySubject::$schema = [['@type' => 'Article', 'headline' => 'Hello']];

        $this->assertSame(1, $this->rebuild()['subjects']['s']['unchanged']);
    }

    public function testASiteWideSpatieNodeComesBeforeThePageNodes(): void
    {
        Configure::write('Seo.site.schema', [
            Spatie::organization()->name('Acme')->url('/')->sameAs(['https://github.com/acme']),
        ]);
        ArraySubject::$pages = ['s' => ['a' => '/blog/hello']];
        ArraySubject::$schema = [Spatie::article()->headline('Hello')];
        $this->rebuild();

        $graph = $this->graph($this->head('/blog/hello'))['@graph'];

        $this->assertSame(['Organization', 'Article'], array_column($graph, '@type'));
        $this->assertSame('Acme', $graph[0]['name']);
        $this->assertSame('http://localhost/', $graph[0]['url']);
        $this->assertArrayNotHasKey('@context', $graph[0]);
    }
}
