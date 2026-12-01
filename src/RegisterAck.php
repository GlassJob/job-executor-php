<?php
declare(strict_types=1);

namespace JobCenter;

/**
 * Formats service.register_ack cron fields and warnings for the executor log.
 * Values come from the center; this does not compute declared vs effective diffs.
 */
final class RegisterAck
{
    /**
     * @param array<string, mixed> $ack
     * @return list<string>
     */
    public static function logLines(array $ack): array
    {
        $lines = [];
        foreach ($ack['accepted_jobs'] ?? [] as $job) {
            if (!is_array($job) || !self::hasCronFields($job)) {
                continue;
            }
            $parts = ['job ' . (string) ($job['job_code'] ?? '')];
            if (array_key_exists('declared_cron', $job)) {
                $parts[] = 'declared_cron=' . self::cronValue($job['declared_cron']);
            }
            if (array_key_exists('effective_cron', $job)) {
                $parts[] = 'effective_cron=' . self::cronValue($job['effective_cron']);
            }
            if (array_key_exists('overwritten', $job)) {
                $parts[] = 'overwritten=' . self::boolValue($job['overwritten']);
            }
            $lines[] = implode(' ', $parts);
        }
        foreach ($ack['warnings'] ?? [] as $warning) {
            if (!is_array($warning)) {
                continue;
            }
            $code = (string) ($warning['code'] ?? '');
            if ($code === '') {
                continue;
            }
            $line = 'register warning code=' . $code;
            $jobCode = (string) ($warning['job_code'] ?? '');
            if ($jobCode !== '') {
                $line .= ' job=' . $jobCode;
            }
            $message = (string) ($warning['message'] ?? '');
            if ($message !== '') {
                $line .= ' message=' . $message;
            }
            $lines[] = $line;
        }
        return $lines;
    }

    /** @param array<string, mixed> $job */
    private static function hasCronFields(array $job): bool
    {
        return array_key_exists('declared_cron', $job)
            || array_key_exists('effective_cron', $job)
            || array_key_exists('overwritten', $job);
    }

    private static function cronValue(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        return json_encode((string) $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function boolValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        return $value ? 'true' : 'false';
    }
}
