<?php

use App\Core\Queue\AiQueuedJob;
use App\Core\Queue\Jobs\QueueProbe;
use App\Core\Queue\QueuedJob;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use Tests\Fixtures\SleepingQueueProbe;

class FailingQueueProbe extends QueuedJob
{
    public int $tries = 1;

    public function handle(): void
    {
        throw new RuntimeException('queue probe failed');
    }
}

it('defines the redis queue with a retry window longer than the longest timeout', function () {
    $redis = config('queue.connections.redis');

    expect($redis['driver'])->toBe('redis')
        ->and($redis['retry_after'])->toBeGreaterThanOrEqual(240)
        ->and($redis['after_commit'])->toBeTrue()
        ->and($redis['block_for'])->toBe(5);
});

it('keeps fallback queue reservation windows longer than the ai timeout', function () {
    foreach (['database', 'beanstalkd'] as $connection) {
        $config = config("queue.connections.{$connection}");

        expect($config['retry_after'])->toBeGreaterThan(180)
            ->and($config['after_commit'])->toBeTrue();
    }
});

it('ships a base job with retry, timeout, backoff and after-commit defaults', function () {
    $job = new QueueProbe('test');

    expect($job)->toBeInstanceOf(QueuedJob::class)
        ->and($job->tries)->toBe(3)
        ->and($job->timeout)->toBe(60)
        ->and($job->backoff)->toBe([10, 60, 300])
        ->and($job->failOnTimeout)->toBeTrue()
        ->and($job->queue)->toBe('default')
        ->and($job->afterCommit)->toBeTrue();
});

it('dispatches the probe to the default queue', function () {
    Queue::fake();

    QueueProbe::dispatch('probe');

    Queue::assertPushedOn('default', QueueProbe::class);
});

it('runs the probe and writes a log entry', function () {
    Log::spy();

    (new QueueProbe('probe'))->handle();

    Log::shouldHaveReceived('info')->with('queue.probe', ['label' => 'probe'])->once();
});

it('ships an AI job base with a longer timeout on the ai queue', function () {
    $job = new class extends AiQueuedJob
    {
        public function handle(): void {}
    };

    expect($job->tries)->toBe(2)
        ->and($job->timeout)->toBe(180)
        ->and($job->queue)->toBe('ai')
        ->and($job->afterCommit)->toBeTrue();
});

it('runs a dispatched probe through a real queue worker', function () {
    config(['queue.default' => 'database']);
    Log::spy();

    QueueProbe::dispatch('worker-probe');

    expect(DB::table('jobs')->count())->toBe(1);

    Artisan::call('queue:work', ['--once' => true, '--tries' => 1]);

    Log::shouldHaveReceived('info')->with('queue.probe', ['label' => 'worker-probe'])->once();
    expect(DB::table('jobs')->count())->toBe(0);
});

it('moves a job that exhausts its attempts to the failed queue', function () {
    config(['queue.default' => 'database']);

    FailingQueueProbe::dispatch();

    Artisan::call('queue:work', ['--once' => true]);

    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('terminates a timed out job and records it as failed', function () {
    if (! extension_loaded('pcntl')) {
        $this->markTestSkipped('队列超时终止依赖 pcntl 扩展');
    }

    $databasePath = tempnam(sys_get_temp_dir(), 'mes-queue-timeout-');

    config([
        'database.connections.queue_timeout_db' => [
            'driver' => 'sqlite',
            'database' => $databasePath,
            'prefix' => '',
            'foreign_key_constraints' => false,
        ],
        'queue.connections.queue_timeout' => [
            'driver' => 'database',
            'connection' => 'queue_timeout_db',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
            'after_commit' => false,
        ],
    ]);

    $schema = Schema::connection('queue_timeout_db');

    $schema->create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedSmallInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    $schema->create('failed_jobs', function (Blueprint $table) {
        $table->id();
        $table->string('uuid')->unique();
        $table->string('connection');
        $table->string('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();

        $table->index(['connection', 'queue', 'failed_at']);
    });

    $connection = DB::connection('queue_timeout_db');

    try {
        SleepingQueueProbe::dispatch(15)->onConnection('queue_timeout');

        expect($connection->table('jobs')->count())->toBe(1);

        $process = new Process(
            [PHP_BINARY, 'artisan', 'queue:work', '--queue=default', '--stop-when-empty', '--tries=1'],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $databasePath,
                'DB_URL' => '',
                'QUEUE_CONNECTION' => 'database',
                'CACHE_STORE' => 'array',
                'SESSION_DRIVER' => 'array',
                'MAIL_MAILER' => 'array',
                'BCRYPT_ROUNDS' => '4',
            ],
        );
        $process->setTimeout(30);

        $startedAt = microtime(true);

        $terminationSignal = null;

        try {
            $process->run();
        } catch (ProcessSignaledException $exception) {
            $terminationSignal = $exception->getSignal();
        }

        $elapsed = microtime(true) - $startedAt;

        $failedJobs = $connection->table('failed_jobs')->get();

        // --once 不注册超时处理器，这里必须走 daemon 模式；任务睡 15 秒，1 秒超时应提前终止 worker。
        expect($elapsed)->toBeLessThan(10.0)
            ->and($terminationSignal)->toBe(SIGKILL)
            ->and($failedJobs)->toHaveCount(1)
            ->and($connection->table('jobs')->count())->toBe(0);

        $payload = json_decode($failedJobs->first()->payload, true);

        expect($payload['displayName'])->toBe(SleepingQueueProbe::class)
            ->and($failedJobs->first()->exception)->toContain('TimeoutExceededException');
    } finally {
        DB::purge('queue_timeout_db');
        @unlink($databasePath);
    }
});
