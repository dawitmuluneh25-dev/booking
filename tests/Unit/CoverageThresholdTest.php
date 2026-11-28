<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CoverageThreshold;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CoverageThresholdTest extends TestCase
{
    /** @var list<string> */
    private array $written = [];

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $this->written = [];
    }

    public function testItReadsTheProjectPercentageFromACloverReport(): void
    {
        $report = $this->report(<<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <coverage generated="1764374400">
              <project timestamp="1764374400">
                <metrics files="212" loc="31044" ncloc="12210" classes="198" methods="1104"
                         coveredmethods="812" conditionals="0" coveredconditionals="0"
                         statements="4820" coveredstatements="2949" elements="5924"
                         coveredelements="3761"/>
              </project>
            </coverage>
            XML);

        // 2949 / 4820 = 61.1804…
        self::assertSame(61.18, CoverageThreshold::readClover($report));
    }

    public function testItRefusesAMissingReportInsteadOfReportingZero(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not exist');

        CoverageThreshold::readClover(sys_get_temp_dir() . '/never-written-coverage.xml');
    }

    /**
     * A report with no statements is a misconfiguration, not 0%.
     *
     * PHPUnit writes this shape when `<source>` in phpunit.xml matches nothing — for example
     * after `src/` is renamed. Reporting "0.00% against a floor of 61.20" would send the next
     * person looking at the test suite instead of the report configuration.
     */
    public function testItRefusesAReportThatCoversNothing(): void
    {
        $report = $this->report(<<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <coverage><project><metrics statements="0" coveredstatements="0"/></project></coverage>
            XML);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('covers no statements');

        CoverageThreshold::readClover($report);
    }

    public function testItRefusesAReportWithoutProjectMetrics(): void
    {
        $report = $this->report('<?xml version="1.0" encoding="UTF-8"?><coverage><project/></coverage>');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no project metrics');

        CoverageThreshold::readClover($report);
    }

    public function testItRefusesAnUnreadableReport(): void
    {
        $report = $this->report('<coverage><project><metrics');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not readable XML');

        CoverageThreshold::readClover($report);
    }

    /**
     * A floor that cannot be read is an error, not a pass.
     *
     * The dangerous failure mode for a coverage gate is the one that quietly stops gating: a
     * renamed file or a stray character in it would otherwise either pass everything or be
     * interpreted as 0 and pass everything.
     */
    public function testItRefusesAMissingFloor(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('has not been recorded');

        CoverageThreshold::readFloor(sys_get_temp_dir() . '/never-written-floor.txt');
    }

    public function testItRefusesAFloorThatIsNotANumber(): void
    {
        $floor = $this->report("61.2 %\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is not a number');

        CoverageThreshold::readFloor($floor);
    }

    public function testItReadsTheRecordedFloor(): void
    {
        $floor = $this->report("61.2\n");

        self::assertSame(61.2, CoverageThreshold::readFloor($floor));
    }

    public function testTheFloorIsARatchetNotATarget(): void
    {
        self::assertTrue(CoverageThreshold::meets(61.2, 61.2), 'Meeting the floor exactly must pass.');
        self::assertTrue(CoverageThreshold::meets(78.4, 61.2), 'Rising above the floor must pass.');
        self::assertFalse(CoverageThreshold::meets(61.19, 61.2), 'Falling below the floor must fail.');
    }

    /**
     * The same number written with different rounding is the same number.
     *
     * The floor is hand-edited and the measured value is computed, so one may carry trailing
     * zeros the other does not. Comparing the floats directly would make a floor of `61.2`
     * fail against a measurement of `61.20` on some platforms.
     */
    public function testTrailingZerosDoNotCountAsARegression(): void
    {
        self::assertTrue(CoverageThreshold::meets(61.2, 61.20));
        self::assertTrue(CoverageThreshold::meets(61.20, 61.2));
    }

    private function report(string $contents): string
    {
        $path = sys_get_temp_dir() . '/coverage-threshold-' . bin2hex(random_bytes(8)) . '.xml';
        file_put_contents($path, $contents);
        $this->written[] = $path;

        return $path;
    }
}
