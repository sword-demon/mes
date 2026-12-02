<?php

namespace Tests\Fixtures;

use App\Core\Queue\QueuedJob;

/**
 * 用于验证 worker 超时终止的测试任务。
 */
class SleepingQueueProbe extends QueuedJob
{
    public int $tries = 1;

    public int $timeout = 1;

    public function __construct(public readonly int $seconds = 15)
    {
        parent::__construct();
    }

    public function handle(): void
    {
        sleep($this->seconds);
    }
}
