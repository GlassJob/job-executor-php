<?php
declare(strict_types=1);

namespace JobCenter;

use Symfony\Component\Process\Process;

/**
 * Generic CLI job handler. The official Runner instantiates handlers with
 * `new $class()`, so command specs must be registered statically in the same
 * registry file the child process requires:
 *
 *   CommandHandler::define('erp:material-pull', [
 *       'command' => [PHP_BINARY, $root . '/think', 'erp:material-pull'],
 *       'cwd' => $root,
 *   ]);
 *   return ['erp:material-pull' => CommandHandler::class];
 *
 * Scalar job params become `--name=value`. Non-scalars or values containing
 * newlines are rejected. stdout is logged as INFO, stderr as ERROR, line by line.
 * Cancel and deadline stop the whole process tree (Windows taskkill /T, otherwise
 * the process group plus descendants).
 */
final class CommandHandler implements JobHandler
{
    /** @var array<string, array{command: list<string>, cwd: string, params: list<string>|null}> */
    private static array $specs = [];

    /**
     * @param array{command: list<string>|string, cwd?: string, params?: list<string>} $spec
     */
    public static function define(string $jobCode, array $spec): void
    {
        if ($jobCode === '') {
            throw new \InvalidArgumentException('job code is required');
        }
        $command = $spec['command'] ?? null;
        if (is_string($command) && $command !== '') {
            $command = [$command];
        }
        if (!is_array($command) || $command === [] || !array_is_list($command)) {
            throw new \InvalidArgumentException('command must be a non-empty argv list');
        }
        $argv = [];
        foreach ($command as $part) {
            if (!is_string($part) || $part === '') {
                throw new \InvalidArgumentException('command argv must be non-empty strings');
            }
            $argv[] = $part;
        }
        $cwd = isset($spec['cwd']) ? (string) $spec['cwd'] : '';
        if ($cwd === '') {
            $cwd = getcwd() ?: '.';
        }
        $params = $spec['params'] ?? null;
        if ($params !== null) {
            if (!is_array($params) || !array_is_list($params)) {
                throw new \InvalidArgumentException('params must be a list of option names');
            }
            foreach ($params as $name) {
                if (!is_string($name) || $name === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/', $name)) {
                    throw new \InvalidArgumentException('invalid param name');
                }
            }
        }
        self::$specs[$jobCode] = [
            'command' => $argv,
            'cwd' => $cwd,
            'params' => $params,
        ];
    }

    public static function reset(): void
    {
        self::$specs = [];
    }

    public function handle(JobContext $job): void
    {
        $spec = self::$specs[$job->jobCode] ?? null;
        if ($spec === null) {
            throw new NonRetryableException('no command defined for job ' . $job->jobCode, 'UNKNOWN_JOB');
        }

        $argv = $spec['command'];
        $paramNames = $spec['params'] ?? array_keys($job->params());
        foreach ($paramNames as $name) {
            $name = (string) $name;
            if (!array_key_exists($name, $job->params())) {
                continue;
            }
            $value = $job->params()[$name];
            if ($value === true) {
                $argv[] = '--' . $name;
                continue;
            }
            if ($value === false || $value === null) {
                continue;
            }
            if (!is_scalar($value)) {
                throw new NonRetryableException($name . ' must be a scalar', 'BAD_PARAMS');
            }
            $text = trim((string) $value);
            if ($text === '' || preg_match('/[\r\n]/', (string) $value) === 1) {
                throw new NonRetryableException($name . ' must be a non-empty string without newlines', 'BAD_PARAMS');
            }
            $argv[] = '--' . $name . '=' . $text;
        }

        $raw = $spec['command'][count($spec['command']) - 1] ?? 'command';
        $display = basename($raw);
        $job->log()->info('starting command', ['command' => $display]);

        $process = new Process($argv, $spec['cwd']);
        $process->setTimeout(null);
        if (PHP_OS_FAMILY === 'Windows') {
            $process->setOptions(['create_process_group' => true]);
        }
        $process->start();
        $pid = $process->getPid();
        if (PHP_OS_FAMILY !== 'Windows' && is_int($pid) && $pid > 0 && function_exists('posix_setpgid')) {
            @posix_setpgid($pid, $pid);
        }

        $stdout = '';
        $stderr = '';
        $lastInfo = '';
        $lastError = '';

        try {
            while ($process->isRunning()) {
                $this->drain($job, $process, $stdout, $stderr, $lastInfo, $lastError);
                try {
                    $job->throwIfCancelled();
                } catch (CancelledException|DeadlineExceededException $e) {
                    $this->killTree($process, $e instanceof DeadlineExceededException);
                    try {
                        $this->drain($job, $process, $stdout, $stderr, $lastInfo, $lastError);
                        $process->wait();
                    } catch (\Throwable) {
                    }
                    throw $e;
                }
                usleep(50_000);
            }
            $this->drain($job, $process, $stdout, $stderr, $lastInfo, $lastError);
            $this->flushLine($job, $stdout, false, $lastInfo, $lastError);
            $this->flushLine($job, $stderr, true, $lastInfo, $lastError);
        } catch (CancelledException|DeadlineExceededException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->killTree($process, true);
            throw $e;
        }

        $exit = $process->getExitCode();
        if ($exit !== 0) {
            $message = $lastError !== '' ? $lastError : ($lastInfo !== '' ? $lastInfo : 'command exit ' . $exit);
            throw new NonRetryableException($message, 'COMMAND_FAILED');
        }

        $job->setResult([
            'command' => $display,
            'exit_code' => 0,
        ]);
    }

    private function drain(
        JobContext $job,
        Process $process,
        string &$stdout,
        string &$stderr,
        string &$lastInfo,
        string &$lastError,
    ): void {
        $stdout .= $process->getIncrementalOutput();
        $stderr .= $process->getIncrementalErrorOutput();
        $this->emitLines($job, $stdout, false, $lastInfo, $lastError);
        $this->emitLines($job, $stderr, true, $lastInfo, $lastError);
    }

    private function emitLines(
        JobContext $job,
        string &$buffer,
        bool $isError,
        string &$lastInfo,
        string &$lastError,
    ): void {
        while (($pos = strpos($buffer, "\n")) !== false) {
            $line = rtrim(substr($buffer, 0, $pos), "\r");
            $buffer = substr($buffer, $pos + 1);
            if ($line !== '') {
                $this->writeLog($job, $line, $isError, $lastInfo, $lastError);
            }
        }
    }

    private function flushLine(
        JobContext $job,
        string &$buffer,
        bool $isError,
        string &$lastInfo,
        string &$lastError,
    ): void {
        $line = trim($buffer);
        $buffer = '';
        if ($line !== '') {
            $this->writeLog($job, $line, $isError, $lastInfo, $lastError);
        }
    }

    private function writeLog(
        JobContext $job,
        string $line,
        bool $isError,
        string &$lastInfo,
        string &$lastError,
    ): void {
        if (strlen($line) > 2000) {
            $line = substr($line, 0, 2000);
        }
        if ($isError) {
            $lastError = $line;
            $job->log()->error($line);
            return;
        }
        $lastInfo = $line;
        $job->log()->info($line);
    }

    private function killTree(Process $process, bool $force): void
    {
        $pid = $process->getPid();
        if (is_int($pid) && $pid > 0) {
            if (PHP_OS_FAMILY === 'Windows') {
                $flags = $force ? ['/F', '/T'] : ['/T'];
                try {
                    $kill = new Process(array_merge(['taskkill'], $flags, ['/PID', (string) $pid]));
                    $kill->setTimeout(5);
                    $kill->run();
                } catch (\Throwable) {
                }
            } elseif (function_exists('posix_kill')) {
                $signal = $force ? \SIGKILL : \SIGTERM;
                $descendants = self::descendantPids($pid);
                @posix_kill(-$pid, $signal);
                @posix_kill($pid, $signal);
                foreach ($descendants as $child) {
                    @posix_kill($child, $signal);
                }
            }
        }
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                $process->stop(0.2);
            } else {
                $process->stop($force ? 0.2 : 2.0, $force ? \SIGKILL : \SIGTERM);
            }
        } catch (\Throwable) {
        }
    }

    /** @return list<int> */
    private static function descendantPids(int $pid): array
    {
        $found = [];
        $queue = [$pid];
        $seen = [$pid => true];
        while ($queue !== []) {
            $current = array_shift($queue);
            $children = [];
            if (is_dir('/proc')) {
                foreach (glob('/proc/[0-9]*/stat') ?: [] as $stat) {
                    $raw = @file_get_contents($stat);
                    if (!is_string($raw)) {
                        continue;
                    }
                    $rparen = strrpos($raw, ')');
                    if ($rparen === false) {
                        continue;
                    }
                    $rest = explode(' ', trim(substr($raw, $rparen + 1)));
                    // fields after comm: state ppid ...
                    $ppid = (int) ($rest[1] ?? 0);
                    $childPid = (int) basename(dirname($stat));
                    if ($ppid === $current && $childPid > 0 && !isset($seen[$childPid])) {
                        $children[] = $childPid;
                    }
                }
            }
            foreach ($children as $child) {
                $seen[$child] = true;
                $found[] = $child;
                $queue[] = $child;
            }
        }
        return $found;
    }
}
