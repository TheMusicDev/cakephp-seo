<?php
declare(strict_types=1);

namespace TheMusicDev\Seo\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use TestApp\Application;
use TheMusicDev\Seo\Lib\PageIndexer;
use TheMusicDev\Seo\Test\Subject\ArraySubject;

/**
 * `Seo.sitemap.indexPath`: where the sitemap index is served, that robots.txt follows it, and that a malformed
 * value throws when the routes load. Routes are rebuilt on every request in the test app, so setting the config
 * before the request is enough; TestCase::tearDown resets the router.
 */
final class SitemapIndexPathTest extends TestCase
{
    use IntegrationTestTrait;

    private mixed $originalSitemap;

    private mixed $originalRobots;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configApplication(Application::class, [CONFIG]);
        $this->originalSitemap = Configure::read('Seo.sitemap');
        $this->originalRobots = Configure::read('Seo.robots');
        TableRegistry::getTableLocator()->get('TheMusicDev/Seo.SeoPages')->deleteAll([]);
        ArraySubject::reset();
        ArraySubject::$pages = ['s' => ['a' => '/a/']];
        (new PageIndexer())->rebuild(['s' => ArraySubject::class]);
    }

    protected function tearDown(): void
    {
        Configure::write('Seo.sitemap', $this->originalSitemap);
        Configure::write('Seo.robots', $this->originalRobots);
        TableRegistry::getTableLocator()->get('TheMusicDev/Seo.SeoPages')->deleteAll([]);
        ArraySubject::reset();
        parent::tearDown();
    }

    public function testTheDefaultIsStillSitemapIndexXml(): void
    {
        $this->assertSame('/sitemap-index.xml', Configure::read('Seo.sitemap.indexPath'));

        $this->get('/sitemap-index.xml');

        $this->assertResponseOk();
        $this->assertContentType('application/xml');
        $this->assertResponseContains('/sitemap-s.xml');
    }

    public function testAHostThatOverridesOnlyPageSizeKeepsTheDefaultIndexPath(): void
    {
        // The bootstrap merge is shallow per key, so this host block has no indexPath at all.
        Configure::write('Seo.sitemap', ['pageSize' => 5]);

        $this->get('/sitemap-index.xml');

        $this->assertResponseOk();
        $this->assertResponseContains('/sitemap-s.xml');
    }

    public function testACustomIndexPathServesTheIndexAndTheOldPathNoLongerDoes(): void
    {
        Configure::write('Seo.sitemap.indexPath', '/sitemap.xml');

        $this->get('/sitemap.xml');
        $this->assertResponseOk();
        $this->assertContentType('application/xml');
        $this->assertResponseContains('/sitemap-s.xml</loc>');

        // The old name now reads as a subject called "index", which does not exist.
        $this->get('/sitemap-index.xml');
        $this->assertResponseCode(404);

        $this->get('/sitemap-s.xml');
        $this->assertResponseOk();
        $this->assertResponseContains('/a/</loc>');
    }

    public function testRobotsTxtAdvertisesTheConfiguredIndexPath(): void
    {
        Configure::write('Seo.sitemap.indexPath', '/sitemap.xml');
        Configure::write('Seo.robots', ['allowHosts' => []]);

        $this->get('/robots.txt');

        $this->assertResponseOk();
        $this->assertResponseContains("\nSitemap: http://localhost/sitemap.xml\n");
        $this->assertResponseNotContains('sitemap-index.xml');
    }

    public function testNestedAndDottedNamesAreAccepted(): void
    {
        Configure::write('Seo.sitemap.indexPath', '/seo/sitemap_v1.index.xml');

        $this->get('/seo/sitemap_v1.index.xml');

        $this->assertResponseOk();
        $this->assertResponseContains('/sitemap-s.xml</loc>');
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidPaths(): array
    {
        return [
            'no leading slash' => ['sitemap.xml'],
            'not xml' => ['/sitemap.txt'],
            'no extension' => ['/sitemap'],
            'empty' => [''],
            'not a string' => [['/sitemap.xml']],
            'a space' => ['/site map.xml'],
            'a query string' => ['/sitemap.xml?x=1'],
            'a route placeholder' => ['/{name}.xml'],
            'a scheme and host' => ['https://example.com/sitemap.xml'],
            'a doubled slash' => ['//sitemap.xml'],
            'a parent segment' => ['/a/../sitemap.xml'],
            'only the extension' => ['/.xml'],
            'a trailing slash' => ['/sitemap.xml/'],
            'shadows a subject file' => ['/sitemap-all.xml'],
        ];
    }

    #[DataProvider('invalidPaths')]
    public function testAMalformedIndexPathThrowsWhenTheRoutesLoad(mixed $value): void
    {
        Configure::write('Seo.sitemap.indexPath', $value);
        $routes = require ROOT . '/config/routes.php';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Seo.sitemap.indexPath');

        $routes(Router::createRouteBuilder('/'));
    }
}
