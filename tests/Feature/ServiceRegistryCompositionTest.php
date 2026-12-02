<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Bootstrap\Application;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * Every service the composition root offers, asked for once.
 *
 * `ServiceRegistry` builds its ~100 services lazily, so each `??=` line runs only the first time its
 * service is wanted. An accessor with one caller, or with none, is therefore a line no test has ever
 * executed — which made the file that decides how everything is wired the least-exercised file in
 * the project, at 25.89% of its statements. The wiring was verified by reading it.
 *
 * This does not assert what any of those services do; each has its own tests. It asserts only that
 * the registry can build all of them from configuration alone, which is the property that a lazy
 * factory can lose without any other test noticing — a typo in an accessor that constructs the wrong
 * collaborator is invisible until the one screen that uses it is opened.
 */
final class ServiceRegistryCompositionTest extends TestCase
{
    /**
     * The methods that cannot be asked for with no arguments, and must not be.
     *
     * `handle` needs a request; `sweep` and the four `*Retention` builders need a period to sweep to.
     * `boot` is the static entry point. Listing them exactly means a new method that unexpectedly
     * requires input fails this test rather than quietly leaving the covered set.
     *
     * @var list<string>
     */
    private const NEEDS_INPUT = [
        'boot',
        'clinicalDocumentRetention',
        'dispatchRunRetention',
        'handle',
        'notificationRetention',
        'procedureConsentRetention',
        'securityAuditRetention',
        'sweep',
    ];

    public function testEveryServiceCanBeBuiltFromConfigurationAlone(): void
    {
        $app = Application::boot(dirname(__DIR__, 2));

        /** @var list<string> $built */
        $built = [];
        /** @var list<string> $refused */
        $refused = [];
        /** @var list<string> $unasked */
        $unasked = [];

        foreach ((new ReflectionClass($app))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
                $unasked[] = $method->getName();

                continue;
            }

            try {
                $method->invoke($app);
                $built[] = $method->getName();
            } catch (Throwable $exception) {
                $refused[] = $method->getName() . ': ' . $exception->getMessage();
            }
        }

        sort($unasked);

        self::assertSame(
            [],
            $refused,
            'The registry could not build: ' . implode('; ', $refused),
        );

        self::assertSame(
            self::NEEDS_INPUT,
            $unasked,
            'The set of accessors that need an argument changed. If a service now needs input it did '
            . 'not before, it is no longer a singleton the registry can build from configuration — '
            . 'decide deliberately whether that is intended, then update this list.',
        );

        self::assertGreaterThanOrEqual(
            100,
            count($built),
            'Far fewer services were built than the registry offers; the accessors are no longer '
            . 'reachable this way and this test has stopped covering them.',
        );
    }
}
