<?php
declare(strict_types=1);

namespace JobCenter\Tests;

use JobCenter\CancelledException;
use JobCenter\CommandHandler;
use JobCenter\DeadlineExceededException;
use JobCenter\JobContext;
use JobCenter\NonRetryableException;
use PHPUnit\Framework\TestCase;

final class CommandHandlerTest extends TestCase
{
    private string $stub;

    /** @var list<array<string,mixed>> */
    private array $logs = [];

    protected function setUp(): void
    {
        CommandHandler::reset();
        $this->logs = [];
        $this->stub = dirname(__DIR__) . '/tests/Support/command-stub.php';
    }

    protected function tearDown(): void
    {
        CommandHandler::reset();
    }

    public function testRunsCommandAndLogsStdout(): void
    {
        CommandHandler::define('demo.cmd', [
            'command' => [PHP_BINARY, $this->stub],
            'cwd' => dirname($this->stub),
        ]);
        $job = $this->context('demo.cmd', ['name' => 'e2e']);
        (new CommandHandler())->handle($job);

        self::assertSame(['command' => 'command-stub.php', 'exit_code' => 0], $job->result());
        $messages = array_column($this->logs, 'message');
        self::assertContains('hello e2e', $messages);
        self::assertSame('INFO', $this->logLevel('hello e2e'));
    }

    public function testRejectsNewlinesInParams(): void
    {
        CommandHandler::define('demo.cmd', [
            'command' => [PHP_BINARY, $this->stub],
        ]);
        $job = $this->context('demo.cmd', ['name' => "bad\nvalue"]);
        $this->expectException(NonRetryableException::class);
        $this->expectExceptionMessage('without newlines');
        (new CommandHandler())->handle($job);
    }

    public function testNonZeroExitIsNonRetryable(): void
    {
        CommandHandler::define('demo.cmd', [
            'command' => [PHP_BINARY, $this->stub, '--exit=7'],
        ]);
        $job = $this->context('demo.cmd', []);
        try {
            (new CommandHandler())->handle($job);
            self::fail('expected failure');
        } catch (NonRetryableException $e) {
            self::assertSame('COMMAND_FAILED', $e->errorCode);
        }
    }

    public function testUnknownJob(): void
    {
        $job = $this->context('missing.job', []);
        $this->expectException(NonRetryableException::class);
        (new CommandHandler())->handle($job);
    }

    public function testCancelStopsProcess(): void
    {
        $pidFile = tempnam(sys_get_temp_dir(), 'jc-cmd-pid-');
        CommandHandler::define('demo.cmd', [
            'command' => [PHP_BINARY, $this->stub, '--sleep=8', '--pid-file=' . $pidFile],
        ]);
        $n = 0;
        $job = $this->context('demo.cmd', []);
        $job->setCancelPoll(static function () use ($job, &$n): void {
            $n++;
            if ($n >= 3) {
                $job->markCancelled();
            }
        });
        $t0 = microtime(true);
        try {
            (new CommandHandler())->handle($job);
            self::fail('expected cancel');
        } catch (CancelledException) {
        }
        self::assertLessThan(4.0, microtime(true) - $t0);
        $this->assertPidGone($pidFile);
    }

    public function testDeadlineStopsProcess(): void
    {
        $pidFile = tempnam(sys_get_temp_dir(), 'jc-cmd-pid-');
        CommandHandler::define('demo.cmd', [
            'command' => [PHP_BINARY, $this->stub, '--sleep=8', '--pid-file=' . $pidFile],
        ]);
        $job = $this->context(
            'demo.cmd',
            [],
            (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+200 milliseconds'),
        );
        $t0 = microtime(true);
        try {
            (new CommandHandler())->handle($job);
            self::fail('expected timeout');
        } catch (DeadlineExceededException) {
        }
        self::assertLessThan(3.0, microtime(true) - $t0);
        $this->assertPidGone($pidFile);
    }

    public function testCancelKillsSpawnedChild(): void
    {
        $pidFile = tempnam(sys_get_temp_dir(), 'jc-cmd-pid-');
        $childFile = tempnam(sys_get_temp_dir(), 'jc-cmd-child-');
        @unlink($childFile);
        CommandHandler::define('demo.cmd', [
            'command' => [PHP_BINARY, $this->stub, '--sleep=8', '--spawn=8', '--pid-file=' . $pidFile, '--child-file=' . $childFile],
        ]);
        $n = 0;
        $job = $this->context('demo.cmd', []);
        $job->setCancelPoll(function () use ($job, &$n, $childFile): void {
            if (!is_file($childFile) || trim((string) file_get_contents($childFile)) === '') {
                return;
            }
            $n++;
            if ($n >= 2) {
                $job->markCancelled();
            }
        });
        try {
            (new CommandHandler())->handle($job);
            self::fail('expected cancel');
        } catch (CancelledException) {
        }
        $this->assertPidGone($pidFile);
        $deadline = microtime(true) + 2;
        $gone = false;
        while (microtime(true) < $deadline) {
            if ($this->pidGone($childFile)) {
                $gone = true;
                break;
            }
            usleep(50_000);
        }
        self::assertTrue($gone, 'spawned child was still running');
    }

    /**
     * @param array<string,mixed> $params
     */
    private function context(string $code, array $params, ?\DateTimeImmutable $deadline = null): JobContext
    {
        $this->logs = [];
        $logs = &$this->logs;
        return new JobContext(
            executionId: 'ex_1',
            attemptId: 'att_1',
            jobCode: $code,
            attemptNumber: 1,
            triggerType: 'MANUAL',
            deadline: $deadline,
            params: $params,
            state: [],
            stateVersion: 0,
            emit: static function (array $frame) use (&$logs): void {
                if (($frame['type'] ?? '') === 'log') {
                    $logs[] = $frame;
                }
            },
        );
    }

    private function logLevel(string $message): ?string
    {
        foreach ($this->logs as $frame) {
            if (($frame['message'] ?? '') === $message) {
                return (string) ($frame['level'] ?? null);
            }
        }
        return null;
    }

    private function assertPidGone(string $pidFile): void
    {
        $deadline = microtime(true) + 2;
        while (microtime(true) < $deadline) {
            if ($this->pidGone($pidFile)) {
                return;
            }
            usleep(50_000);
        }
        self::fail('process still running: ' . @file_get_contents($pidFile));
    }

    private function pidGone(string $pidFile): bool
    {
        if (!is_file($pidFile)) {
            return true;
        }
        $raw = trim((string) file_get_contents($pidFile));
        if ($raw === '' || !ctype_digit($raw)) {
            return false;
        }
        $pid = (int) $raw;
        if (PHP_OS_FAMILY === 'Windows') {
            exec('tasklist /FI "PID eq ' . $pid . '" /NH', $out);
            $joined = implode("\n", $out);
            return !str_contains($joined, (string) $pid);
        }
        return !posix_kill($pid, 0);
    }
}
