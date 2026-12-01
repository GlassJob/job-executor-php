<?php
declare(strict_types=1);

namespace JobCenter\Tests;

use JobCenter\RegisterAck;
use PHPUnit\Framework\TestCase;

final class RegisterAckTest extends TestCase
{
    public function testLogsCronFieldsWithoutComputingADiff(): void
    {
        $lines = RegisterAck::logLines([
            'accepted_jobs' => [
                [
                    'job_code' => 'demo.hello',
                    'job_id' => '018f4444-4444-7000-8000-000000000001',
                    'declared_cron' => '0 * * * * *',
                    'effective_cron' => '0 */5 * * * *',
                    'overwritten' => false,
                ],
                [
                    'job_code' => 'demo.other',
                    'job_id' => '018f4444-4444-7000-8000-000000000002',
                ],
            ],
            'warnings' => [
                [
                    'job_code' => 'demo.hello',
                    'code' => 'DEFAULT_CRON_CONFLICT',
                    'message' => 'schedule default cron in db="0 */5 * * * *" reported="0 * * * * *"; not overwritten',
                ],
            ],
        ]);

        self::assertSame([
            'job demo.hello declared_cron="0 * * * * *" effective_cron="0 */5 * * * *" overwritten=false',
            'register warning code=DEFAULT_CRON_CONFLICT job=demo.hello message=schedule default cron in db="0 */5 * * * *" reported="0 * * * * *"; not overwritten',
        ], $lines);
    }

    public function testLogsNullCronAndOverwrittenTrue(): void
    {
        $lines = RegisterAck::logLines([
            'accepted_jobs' => [
                [
                    'job_code' => 'demo.hello',
                    'declared_cron' => '0 * * * * *',
                    'effective_cron' => null,
                    'overwritten' => true,
                ],
            ],
        ]);

        self::assertSame([
            'job demo.hello declared_cron="0 * * * * *" effective_cron=null overwritten=true',
        ], $lines);
    }

    public function testIgnoresJobsWithoutCronFields(): void
    {
        self::assertSame([], RegisterAck::logLines([
            'accepted_jobs' => [['job_code' => 'demo.hello']],
            'warnings' => [],
        ]));
    }
}
