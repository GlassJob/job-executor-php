#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Test stub CLI for CommandHandler.
 * Options: --name= --sleep= --exit= --spawn= --pid-file= --child-file=
 */
$opts = [
    'name' => '',
    'sleep' => '0',
    'exit' => '0',
    'spawn' => '',
    'pid-file' => '',
    'child-file' => '',
];
foreach (array_slice($argv, 1) as $arg) {
    if (!str_starts_with($arg, '--') || !str_contains($arg, '=')) {
        fwrite(STDERR, "bad arg $arg\n");
        exit(2);
    }
    [$k, $v] = explode('=', substr($arg, 2), 2);
    if (!array_key_exists($k, $opts)) {
        fwrite(STDERR, "unknown $k\n");
        exit(2);
    }
    $opts[$k] = $v;
}

if ($opts['pid-file'] !== '') {
    file_put_contents($opts['pid-file'], (string) getmypid());
}

echo "hello " . ($opts['name'] !== '' ? $opts['name'] : 'world') . "\n";
fflush(STDOUT);

$child = null;
if ($opts['spawn'] !== '') {
    $child = proc_open(
        [PHP_BINARY, __FILE__, '--sleep=' . $opts['spawn'], '--name=child', '--pid-file=' . $opts['child-file'], '--exit=0'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        null,
        PHP_OS_FAMILY === 'Windows' ? ['create_process_group' => true] : [],
    );
    if (is_resource($child)) {
        fclose($pipes[0]);
    }
}

$until = microtime(true) + (float) $opts['sleep'];
while (microtime(true) < $until) {
    usleep(50_000);
}

if (is_resource($child)) {
    proc_terminate($child);
    proc_close($child);
}

exit((int) $opts['exit']);
