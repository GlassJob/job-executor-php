<?php
declare(strict_types=1);

namespace JobCenter;

final class Job
{
    public string $name;
    public string $description = '';
    public string $handlerVersion = '1.0.0';
    public string $defaultCron = '';
    public int $timeoutSeconds = 0;
    public int $maxConcurrency = 0;
    /** @var array<string,mixed>|null */
    public ?array $paramsSchema = null;
    public string $dataScope = '';
    public string $compensation = '';
    public ?bool $cancellable = null;

    /**
     * @param class-string<JobHandler> $handler
     */
    public function __construct(
        public string $code,
        public string $handler,
    ) {
        $this->name = $code;
    }

    public function version(string $version): self
    {
        $this->handlerVersion = $version;
        return $this;
    }

    public function name(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    public function description(string $description): self
    {
        $this->description = $description;
        return $this;
    }

    public function cron(string $expr): self
    {
        $this->defaultCron = $expr;
        return $this;
    }

    public function timeout(int $seconds): self
    {
        $this->timeoutSeconds = $seconds;
        return $this;
    }

    public function maxConcurrency(int $n): self
    {
        $this->maxConcurrency = $n;
        return $this;
    }

    /** @param array<string,mixed>|null $schema */
    public function schema(?array $schema): self
    {
        $this->paramsSchema = $schema;
        return $this;
    }

    public function full(): self
    {
        $this->dataScope = 'full';
        return $this;
    }

    public function incremental(): self
    {
        $this->dataScope = 'incremental';
        return $this;
    }

    public function mixed(): self
    {
        $this->dataScope = 'mixed';
        return $this;
    }

    public function builtinCompensation(): self
    {
        $this->compensation = 'builtin';
        return $this;
    }

    public function noCompensation(): self
    {
        $this->compensation = 'none';
        return $this;
    }

    public function cancellable(): self
    {
        $this->cancellable = true;
        return $this;
    }

    public function notCancellable(): self
    {
        $this->cancellable = false;
        return $this;
    }
}
