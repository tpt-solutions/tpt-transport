<?php

namespace Tests\Load;

/**
 * Prints load-test result summaries.
 *
 * phpunit.xml sets beStrictAboutOutputDuringTests and failOnRisky, so anything a
 * test writes to stdout marks it risky and the run exits non-zero. Results go to
 * STDERR instead: they still appear in the CI log, but they are not treated as
 * unexpected test output.
 */
trait WritesReport
{
    protected function report(string $text): void
    {
        fwrite(STDERR, $text . PHP_EOL);
    }
}
