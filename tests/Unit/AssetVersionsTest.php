<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\AssetVersions;
use PHPUnit\Framework\TestCase;

/**
 * The helper exists to make a deploy change a URL, so the assertions are about the URL.
 *
 * The failure mode it prevents is invisible to every analyser in this repository: the
 * stylesheet is corrected, the release is published, and the person who reported the bug
 * still sees the old one because their browser, or the service worker, answered from disk.
 * A test that only asserted "a query string is present" would pass on a stamp that never
 * changes, so these compare against the file's actual modification time.
 */
final class AssetVersionsTest extends TestCase
{
    private string $originalRoot = '';
    private string $fixture = '';

    protected function setUp(): void
    {
        // `AssetVersions` holds the root statically, because templates reach it through a
        // global `asset()` function. Every test that moves it puts it back in tearDown(),
        // or the layout rendered by a later test resolves against a fixture directory.
        $this->originalRoot = AssetVersions::root();
    }

    protected function tearDown(): void
    {
        AssetVersions::useRoot($this->originalRoot);

        if ($this->fixture !== '' && is_dir($this->fixture)) {
            foreach ((array) glob($this->fixture . '/*') as $file) {
                if (is_string($file) && is_file($file)) {
                    unlink($file);
                }
            }

            foreach ((array) glob($this->fixture . '/assets/*') as $file) {
                if (is_string($file) && is_file($file)) {
                    unlink($file);
                }
            }

            rmdir($this->fixture . '/assets');
            rmdir($this->fixture);
        }
    }

    public function testAnAssetCarriesItsModificationTime(): void
    {
        $file = dirname(__DIR__, 2) . '/public/assets/css/app.css';
        self::assertFileExists($file);

        $url = AssetVersions::url('/assets/css/app.css');

        self::assertSame(
            '/assets/css/app.css?v=' . dechex((int) filemtime($file)),
            $url,
            'The version must be derived from the file on disk, not from a constant.',
        );
    }

    public function testTheVersionFollowsTheFileWhenItChanges(): void
    {
        // The fixture mirrors the real layout — `<root>/assets/site.css` — because the helper
        // resolves the URL path against the document root. A file at `<root>/site.css` is a
        // file the helper would never ask for, and it correctly returns it unversioned.
        $this->fixture = sys_get_temp_dir() . '/asset-versions-' . bin2hex(random_bytes(6));
        mkdir($this->fixture . '/assets', 0o700, true);
        $path = $this->fixture . '/assets/site.css';
        file_put_contents($path, 'a{}');
        touch($path, 1_700_000_000);

        AssetVersions::useRoot($this->fixture);
        $first = AssetVersions::url('/assets/site.css');

        // A re-deploy rewrites the file. The URL has to change with it, which is the whole
        // point: a changed URL is a cache miss everywhere, and an unchanged one is not.
        touch($path, 1_700_000_600);
        AssetVersions::useRoot($this->fixture);
        $second = AssetVersions::url('/assets/site.css');

        self::assertNotSame($first, $second, 'A changed file must produce a changed URL.');
        self::assertSame('/assets/site.css?v=' . dechex(1_700_000_600), $second);
    }

    public function testARouteIsNotVersioned(): void
    {
        // A query on a route is a different request, not a fresher one — and several routes
        // read their query string. Adding `?v=` to `/login` would be a bug, not a cache fix.
        foreach (['/login', '/my-referrals', '/manifest.webmanifest', '/'] as $path) {
            self::assertSame($path, AssetVersions::url($path));
        }
    }

    public function testAMissingFileIsReturnedUnversioned(): void
    {
        // A missing stylesheet is a 404 either way. Throwing here would turn it into a
        // failed render, so a cosmetic fault would take the page down with it.
        self::assertSame(
            '/assets/css/not-here.css',
            AssetVersions::url('/assets/css/not-here.css'),
        );
    }

    public function testAPathThatClimbsOutOfTheDocumentRootIsNotVersioned(): void
    {
        // `is_file()` on an unescaped path would happily stat outside `public/`. The version
        // itself leaks nothing, but reading a path the caller supplied is how a helper like
        // this becomes a file-existence oracle, so it is refused rather than stat'ed.
        self::assertSame('/assets/../.env', AssetVersions::url('/assets/../.env'));
    }
}
