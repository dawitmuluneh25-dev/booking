<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Domain\ContentRepository;
use App\Domain\PublishedContent;
use App\Http\Request;
use App\Http\Response;

/**
 * `/sitemap.xml` — the public URL set, generated from what is actually servable.
 *
 * The prototype had a static sitemap and this release had none, so for four days the only crawling
 * signal on the host was its absence: `/login`, `/admin` and `/my-referrals` were reachable URLs with
 * no `robots.txt` telling a crawler otherwise (TD-SEO-01).
 *
 * Generated rather than static, and that is the only important decision in the file. A static list is
 * a second copy of the route table maintained by whoever remembers, and the failure mode is quiet: it
 * keeps naming a page after that page is withdrawn. Asking `ContentRepository::servable()` means the
 * sitemap cannot advertise a page the site would answer 404 for, because it is the same question
 * `ServiceController::index` asks a few lines away from here.
 *
 * The inverse mistake — a servable page that is missing from the sitemap — is the one a test has to
 * catch, because no runtime check can see the URL nobody wrote down. `SitemapTest` holds this file to
 * the published set for that reason.
 */
final class SitemapController
{
    private const SERVICE_PREFIX = 'service.';

    /**
     * Public policy routes, keyed by content key: mirrors `routes/web.php`.
     *
     * Not derivable from the key. `/privacy` is `policy.privacy` but `/booking-policy` is
     * `policy.booking`, and inventing a rule that turns one into the other would be a guess the router
     * does not make either — its routes name their keys explicitly for the same reason.
     */
    private const POLICY_PATHS = [
        'policy.privacy' => '/privacy',
        'policy.booking' => '/booking-policy',
    ];

    public function __construct(
        private readonly ContentRepository $content,
        private readonly string $baseUrl,
        private readonly ?string $today = null,
    ) {
    }

    public function index(Request $request): Response
    {
        $paths = ['/', '/services'];

        foreach ($this->content->servable($this->today()) as $page) {
            $path = $this->pathFor($page);

            if ($path !== null) {
                $paths[] = $path;
            }
        }

        return Response::xml($this->document(array_values(array_unique($paths))));
    }

    /**
     * Where a servable page is published, or null when it is not published anywhere public.
     *
     * A page with no sections is excluded for the same reason `ServiceController` renders nothing for
     * it: there is no page to land on. A key in neither namespace is left out rather than guessed at.
     */
    private function pathFor(PublishedContent $page): ?string
    {
        if (!$page->hasBody()) {
            return null;
        }

        if ($page->isPolicy()) {
            return self::POLICY_PATHS[$page->contentKey] ?? null;
        }

        if (str_starts_with($page->contentKey, self::SERVICE_PREFIX)) {
            return '/services/' . $page->slug();
        }

        return null;
    }

    /** @param list<string> $paths */
    private function document(array $paths): string
    {
        $base = rtrim($this->baseUrl, '/');

        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
        ];

        foreach ($paths as $path) {
            // Escaped with ENT_XML1, not htmlspecialchars' default HTML table: this document has no
            // doctype and no browser to forgive it. Slugs are `[a-z0-9_]` today, but the escape is what
            // keeps that true rather than trusting it.
            $lines[] = '  <url><loc>'
                . htmlspecialchars($base . $path, ENT_QUOTES | ENT_XML1, 'UTF-8')
                . '</loc></url>';
        }

        $lines[] = '</urlset>';

        return implode("\n", $lines) . "\n";
    }

    private function today(): string
    {
        return $this->today ?? gmdate('Y-m-d');
    }
}
