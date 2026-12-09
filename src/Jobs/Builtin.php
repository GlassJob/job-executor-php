<?php
declare(strict_types=1);

namespace JobCenter\Jobs;

use JobCenter\Client;
use JobCenter\Job;

final class Builtin
{
    public static function register(Client $client): void
    {
        foreach (self::jobs() as $job) {
            $client->registerJob($job);
        }
    }

    /** @return list<Job> */
    public static function jobs(): array
    {
        return [
            (new Job('demo.hello', HelloHandler::class))->name('Hello'),
            (new Job('demo.fail', FailHandler::class))->name('Fail'),
            (new Job('demo.sleep', SleepHandler::class))->name('Sleep')->timeout(120)->cancellable(),
            (new Job('demo.timeout', TimeoutHandler::class))->name('Timeout')->timeout(2),
            (new Job('demo.progress', ProgressHandler::class))->name('Progress')->timeout(360)->cancellable(),
            (new Job('demo.counter', CounterHandler::class))->name('Counter')->timeout(30)->incremental()->builtinCompensation(),
            (new Job('demo.logs', LogsHandler::class))->name('Logs')->timeout(30),
        ];
    }

    /** @return array<string,class-string<\JobCenter\JobHandler>> */
    public static function registry(): array
    {
        $out = [];
        foreach (self::jobs() as $job) {
            $out[$job->code] = $job->handler;
        }
        return $out;
    }
}
