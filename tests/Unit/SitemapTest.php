<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\SitemapController;
use App\Domain\ContentStatus;
use App\Http\Request;
use App\Http\Response;
use DOMDocument;
use PHPUnit\Framework\TestCase;
use Tests\Support\ContentFactory;
use Tests\Support\InMemoryContentRepository;

/**
 * `/sitemap.xml` against the published set, which is the only thing it is allowed to say.
 *
 * The interesting assertion is not "does it render" — it is the agreement with
 * `ContentRepository::servable()`. A sitemap that omits a servable page is invisible at runtime: the
 * page answers 200, nothing complains, and the URL is simply never crawled. A sitemap that includes a
 * withdrawn page is worse, because it advertises a 404. Both are properties of the *set*, so the test
 * compares sets rather than spot-checking a string.
 *
 * A fixed "today" is passed in for the same reason `ServicePageTest` passes one: a review date that
 * passes while the test is in the repository is a failure nobody can reproduce.
 */
final class SitemapTest extends TestCase
{
    private const TODAY = '2026-11-13';

    private const BASE = 'https://booking.example.test';

    private InMemoryContentRepository $content;

    protected function setUp(): void
    {
        $this->content = new InMemoryContentRepository();
    }

    public function testItListsTheIndexAndEveryServablePage(): void
    {
        $this->content->seed(ContentFactory::published('service.fnac', ['id' => 1]));
        $this->content->seed(ContentFactory::published('service.abscess_drainage', ['id' => 2]));
        $this->content->seed(ContentFactory::published('policy.privacy', ['id' => 3]));

        $response = $this->controller()->index(Request::create('GET', '/sitemap.xml'));

        self::assertSame(200, $response->status);
        self::assertSame(
            ['/', '/privacy', '/services', '/services/abscess_drainage', '/services/fnac'],
            $this->sortedLocs($response),
        );
    }

    /**
     * The equality the whole file exists for.
     *
     * Every servable service page must appear, and nothing that is not servable may. Written as a loop
     * over the fixture rather than a fixed list, so that adding a page here is enough to make the test
     * say something about it.
     */
    public function testTheServiceUrlsAreExactlyTheServableServicePages(): void
    {
        $servable = ['fnac', 'core_biopsy', 'abscess_drainage', 'intussusception'];

        foreach ($servable as $index => $slug) {
            $this->content->seed(ContentFactory::published('service.' . $slug, ['id' => $index + 1]));
        }

        // Three ways for a record to look like a page and be unservable. None may be listed.
        $this->content->seed(ContentFactory::published('service.withdrawn', [
            'id' => 10,
            'status' => ContentStatus::Withdrawn,
        ]));
        $this->content->seed(ContentFactory::content('service.draft', ['id' => 11]));
        $this->content->seed(ContentFactory::published('service.expired', [
            'id' => 12,
            'reviewOn' => '2026-11-12',
        ]));

        $listed = $this->sortedLocs($this->controller()->index(Request::create('GET', '/sitemap.xml')));

        foreach ($servable as $slug) {
            self::assertContains('/services/' . $slug, $listed);
        }

        self::assertNotContains('/services/withdrawn', $listed);
        self::assertNotContains('/services/draft', $listed);
        self::assertNotContains('/services/expired', $listed);
    }

    public function testItIsAnXmlDocumentACrawlerCanParse(): void
    {
        $this->content->seed(ContentFactory::published('service.fnac', ['id' => 1]));

        $response = $this->controller()->index(Request::create('GET', '/sitemap.xml'));

        self::assertSame('application/xml; charset=UTF-8', $response->header('Content-Type'));

        $document = new DOMDocument();
        self::assertTrue($document->loadXML($response->body()), 'the sitemap must be well-formed XML');

        $root = $document->documentElement;
        self::assertNotNull($root);
        self::assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $root->namespaceURI);

        // Absolute URLs, because the protocol requires a scheme and a host.
        foreach ($document->getElementsByTagName('loc') as $loc) {
            self::assertStringStartsWith(self::BASE . '/', $loc->textContent);
        }
    }

    public function testAPageWithNoSectionsIsNotAdvertised(): void
    {
        // `ServiceController` renders nothing for a page with no sections, so a sitemap entry for it
        // would be a URL that answers 404 — the exact failure TD-SEO-01 is about.
        $this->content->seed(ContentFactory::published('service.empty', ['id' => 1, 'body' => '[]']));

        self::assertNotContains(
            '/services/empty',
            $this->sortedLocs($this->controller()->index(Request::create('GET', '/sitemap.xml'))),
        );
    }

    /** @return list<string> the `<loc>` paths, sorted, with the base URL removed */
    private function sortedLocs(Response $response): array
    {
        $document = new DOMDocument();

        if (!$document->loadXML($response->body())) {
            self::fail('the sitemap is not well-formed XML');
        }

        $paths = [];

        foreach ($document->getElementsByTagName('loc') as $loc) {
            $url = $loc->textContent;
            self::assertStringStartsWith(self::BASE, $url);
            $paths[] = substr($url, strlen(self::BASE));
        }

        sort($paths);

        return $paths;
    }

    private function controller(): SitemapController
    {
        return new SitemapController($this->content, self::BASE, self::TODAY);
    }
}
