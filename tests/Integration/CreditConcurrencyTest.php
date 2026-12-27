<?php

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;

use PHPUnit\Framework\TestCase;

/**
 * Credit operations under real concurrency.
 *
 * Each operation runs in its own PHP process, so each has its own database connection. Inside
 * one process a sequential test cannot show a race; separate connections can.
 * Covers: balance lock in CreditBalance (SELECT ... FOR UPDATE) and nested transactions
 * (savepoints in Database), which transfers rely on.
 */
#[CoversNothing]
class CreditConcurrencyTest extends TestCase
{
    private TestHelper $helper;

    protected function setUp(): void
    {
        $this->helper = new TestHelper();
    }

    public function testParallelDeductionsCannotOverspend(): void
    {
        $userId = $this->createUser();

        $this->assertTrue($this->credit("echo json_encode(\$cb->addCredit('$userId', 100, 'USD', 'race setup')['success']);"));

        // Ten processes each try to take 60 from a balance of 100: only one may succeed.
        $results = $this->runParallel(array_fill(0, 10, "echo json_encode(\$cb->deductCredit('$userId', 60, 'USD', 'race')['success']);"));
        $successes = count(array_filter($results, fn ($r) => $r === true));

        $this->assertSame(1, $successes, 'Exactly one deduction of 60 may succeed from a balance of 100');

        $balance = $this->runOne("echo json_encode((float) \$cb->getBalance('$userId')['available_amount']);");
        $this->assertEqualsWithDelta(40.0, (float) $balance, 0.001, 'Final balance must be 100 - 60');
    }

    public function testTransferMovesCreditBetweenUsers(): void
    {
        $from = $this->createUser();
        $to = $this->createUser();

        $this->assertTrue($this->credit("echo json_encode(\$cb->addCredit('$from', 50, 'USD', 'transfer setup')['success']);"));

        // transferCredit nests deductCredit and addCredit inside one transaction (savepoints).
        $this->assertTrue($this->credit("echo json_encode(\$cb->transferCredit('$from', '$to', 20, 'USD', 'test')['success']);"),
            'Transfer must succeed; nested transactions used to fail here');

        $fromBalance = (float) $this->runOne("echo json_encode((float) \$cb->getBalance('$from')['available_amount']);");
        $toBalance = (float) $this->runOne("echo json_encode((float) \$cb->getBalance('$to')['available_amount']);");

        $this->assertEqualsWithDelta(30.0, $fromBalance, 0.001);
        $this->assertEqualsWithDelta(20.0, $toBalance, 0.001);
    }

    private function createUser(): string
    {
        $user = $this->helper->createTestUser();
        return $user['user']['id'];
    }

    /** Runs one credit operation in a child process; the snippet must echo a JSON value */
    private function credit(string $snippet): bool
    {
        return (bool) $this->runOne($snippet);
    }

    private function runOne(string $snippet)
    {
        $results = $this->runParallel([$snippet]);
        return $results[0];
    }

    /**
     * Start one child process per snippet, then collect their JSON output.
     * Each child loads the app's config and autoloader and gets its own database connection.
     */
    private function runParallel(array $snippets): array
    {
        $backend = dirname(__DIR__, 2) . '/backend';
        if (!is_dir($backend)) {
            $this->markTestSkipped('backend/ not found; run from the repository root or in the app container');
        }

        $procs = [];
        foreach ($snippets as $i => $snippet) {
            $code = "require '{$backend}/config/config.php'; require '{$backend}/src/autoload.php';"
                . " \$cb = new \\TPT\\Core\\Payment\\CreditBalance(); {$snippet}";
            $cmd = [PHP_BINARY, '-d', 'display_errors=0', '-r', $code];
            $pipes = [];
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($proc, 'Could not start a child PHP process');
            $procs[$i] = [$proc, $pipes];
        }

        $results = [];
        foreach ($procs as $i => [$proc, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            $results[$i] = json_decode(trim((string) $out), true);
        }
        ksort($results);
        return array_values($results);
    }
}
