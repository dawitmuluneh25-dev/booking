<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Adds the modification time of a static file to its URL, so a deploy changes the URL.
 *
 * The problem this solves is the one defect no analyser can see: `app.css` is corrected,
 * the release is published, and the person who reported the layout bug still sees the old
 * stylesheet. `deploy/htaccess.production` gives assets a five-minute freshness window
 * precisely because their URLs carry nothing that changes — so the only recovery is to
 * wait, or to ask the user to clear their cache. A `?v=` query makes the URL itself the
 * version, and a changed URL is a cache miss in every cache between the server and the
 * screen, including the service worker's.
 *
 * The root is set once at the composition root (`Application::boot()`), from the same
 * `Config` the rest of the application reads. The fallback exists so a template rendered
 * directly — a unit test constructing `new View(...)` — still resolves correctly, and it
 * is the repository layout, which is the layout of a release directory too.
 *
 * A file that is not there is returned unversioned rather than throwing. A missing
 * stylesheet is a 404 either way; failing to render the page that would have shown it
 * turns a cosmetic fault into an outage.
 */
final class AssetVersions
{
    /** Versioned paths are the ones served from this prefix; routes are left alone. */
    private const PREFIX = '/assets/';

    private static ?string $publicRoot = null;

    /** @var array<string, string> Resolved versions, keyed by URL path. */
    private static array $versions = [];

    /**
     * Point the resolver at a document root.
     *
     * Called from the composition root. The memo is cleared because a test that points it
     * at a fixture directory must not inherit a version computed from the real one.
     */
    public static function useRoot(string $publicRoot): void
    {
        self::$publicRoot = rtrim($publicRoot, '/\\');
        self::$versions = [];

        // There are two caches here, and the second one is PHP's. `filemtime()` answers from
        // the stat cache, so a file rewritten inside one process still reports its old time
        // until that cache is cleared — which is exactly how a test that touches a fixture
        // and expects a new version fails, and how a long-lived console process that renders
        // a page either side of a deploy would keep stamping the old file. A per-request web
        // process never notices; nothing else should have to know that.
        clearstatcache();
    }

    public static function root(): string
    {
        return self::$publicRoot ?? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public';
    }

    /**
     * The URL a template should emit for a static file.
     *
     * Anything that is not an `/assets/` path is returned unchanged: those are routes, and
     * a version query on a route is a different request, not a fresher one.
     */
    public static function url(string $path): string
    {
        if (self::$versions[$path] ?? null) {
            return self::$versions[$path];
        }

        if (!str_starts_with($path, self::PREFIX) || str_contains($path, '..')) {
            return $path;
        }

        $file = self::root() . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, substr($path, 1));

        $modified = is_file($file) ? filemtime($file) : false;

        // is_file() is a check-then-use, so filemtime() can still fail if the file goes
        // away between the two calls. Unversioned is the honest answer in that case.
        $url = $modified === false ? $path : $path . '?v=' . dechex($modified);

        self::$versions[$path] = $url;

        return $url;
    }
}
