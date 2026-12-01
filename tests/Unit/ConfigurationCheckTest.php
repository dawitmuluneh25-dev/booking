<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Bootstrap\Config;
use App\Bootstrap\ConfigurationCheck;
use PHPUnit\Framework\TestCase;

/**
 * The document-storage guard: would private clinical uploads be served by URL?
 *
 * This is the one storage mistake that turns a file-upload feature into a disclosure, so the check
 * has to answer for the path the filesystem will actually use — not for the string an operator typed.
 *
 * It used to answer for the string. `DOCUMENT_STORAGE_PATH=var/../public/clinical` resolves to
 * `public/clinical`, which is inside the document root, and the comparison `str_starts_with(
 * '<root>/var/../public/clinical', '<root>/public/')` is false, so the guard reported OK on exactly
 * the configuration it exists to reject. The traversal cases below are the regression test for that;
 * the accepted cases are there so the fix cannot be "reject anything containing a dot".
 */
final class ConfigurationCheckTest extends TestCase
{
    private const KEY = 'DOCUMENT_STORAGE_PATH';

    /** @var list<string> */
    private array $touched = [];

    protected function tearDown(): void
    {
        foreach ($this->touched as $key) {
            // Bare putenv() removes the variable, which is what "unset" means to Env::get().
            putenv($key);
        }

        $this->touched = [];
    }

    private function configWith(?string $documentPath): Config
    {
        putenv($documentPath === null ? self::KEY : self::KEY . '=' . $documentPath);

        if ($documentPath !== null) {
            $this->touched[] = self::KEY;
        }

        return new Config(dirname(__DIR__, 2));
    }

    /** @return array{level: string, detail: string} */
    private function storageVerdict(?string $documentPath): array
    {
        foreach (ConfigurationCheck::inspect($this->configWith($documentPath)) as $finding) {
            if ($finding['name'] === self::KEY) {
                return ['level' => $finding['level'], 'detail' => $finding['detail']];
            }
        }

        self::fail('ConfigurationCheck produced no ' . self::KEY . ' finding at all.');
    }

    /**
     * The shipped default, and the shape an operator is most likely to write.
     */
    public function testTheDefaultAndARelativePrivatePathAreAccepted(): void
    {
        self::assertSame(
            ConfigurationCheck::OK,
            $this->storageVerdict(null)['level'],
            'The unset default (var/private-uploads) must be accepted.',
        );

        self::assertSame(
            ConfigurationCheck::OK,
            $this->storageVerdict('var/private-uploads')['level'],
            'A relative path inside the application but outside public/ must be accepted.',
        );
    }

    /**
     * An absolute path somewhere else on the host is the documented way to keep uploads off the
     * web root entirely, and it must not be rejected for being absolute.
     */
    public function testAnAbsolutePathOutsideTheDocumentRootIsAccepted(): void
    {
        $outside = sys_get_temp_dir() . '/booking-private-uploads';

        self::assertSame(
            ConfigurationCheck::OK,
            $this->storageVerdict($outside)['level'],
            'An absolute path outside public/ must be accepted.',
        );
    }

    /**
     * The traversal that used to pass. Every one of these resolves inside the document root.
     */
    public function testAPathThatResolvesInsideTheDocumentRootIsRejected(): void
    {
        $wrong = [
            'public/uploads' => 'a plain relative path into the document root',
            'var/../public/clinical' => 'a traversal into the document root',
            './public/photos' => 'a dot-prefixed path into the document root',
            'public' => 'the document root itself',
        ];

        foreach ($wrong as $value => $why) {
            self::assertSame(
                ConfigurationCheck::ERROR,
                $this->storageVerdict($value)['level'],
                $value . ' (' . $why . ') must be rejected: those files would be fetchable by URL.',
            );
        }
    }

    /**
     * A path that climbs out and comes back is still outside. The normaliser must collapse `..`
     * rather than simply refusing anything that contains one.
     */
    public function testATraversalThatEndsOutsideIsStillAccepted(): void
    {
        self::assertSame(
            ConfigurationCheck::OK,
            $this->storageVerdict('var/../var/private-uploads')['level'],
            'var/../var/private-uploads is var/private-uploads and must be accepted.',
        );
    }
}
