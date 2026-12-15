<?php

declare(strict_types=1);

namespace AfazTech\LinOps\Transport;

use AfazTech\LinOps\Exception\CommandFailedException;
use AfazTech\LinOps\Exception\WorkerException;
use AfazTech\LinOps\Result\CommandResult;
use AfazTech\LinOps\Result\SftpTransferResult;
use AfazTech\LinOps\ServerConfig;
use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\CancelledException;
use AfazTech\LinOps\Support\DeadlineCancellation;
use Amp\Process\Process;
use AfazTech\LinOps\Support\CancellableSemaphore;
use Amp\Sync\Semaphore;

/**
 * Asynchronous transport that delegates blocking phpseclib work to isolated
 * worker processes. At most $maxWorkers worker processes exist at any time.
 *
 * Supports both SSH exec commands and SFTP file operations. Per-server
 * mutexes serialise requests to the same worker.
 */
final class WorkerPoolTransport
{
    /** @var array<string, WorkerHandle> */
    private array $workers = [];

    /** @var array<string, true> */
    private array $active = [];

    /** @var array<string, CancellableSemaphore> */
    private array $mutexes = [];

    /** @var list<string> */
    private array $lru = [];

    private readonly CancellableSemaphore $capacity;

    /** Serializes registry mutation across yielding process starts and closes. */
    private readonly CancellableSemaphore $registryMutex;

    public function __construct(
        private readonly int $maxWorkers = 10,
        private readonly string $phpBinary = PHP_BINARY,
        private readonly ?string $workerScript = null,
        private readonly Semaphore $semaphore = new CancellableSemaphore(10),
        private readonly ?float $queueTimeout = null,
        private readonly ?float $sftpTimeout = null,
    ) {
        if ($maxWorkers < 1 || ($queueTimeout !== null && (!is_finite($queueTimeout) || $queueTimeout <= 0))
            || ($sftpTimeout !== null && (!is_finite($sftpTimeout) || $sftpTimeout <= 0))) {
            throw new \InvalidArgumentException('Invalid worker pool capacity or timeout.');
        }
        $this->capacity = new CancellableSemaphore($maxWorkers);
        $this->registryMutex = new CancellableSemaphore(1);
    }

    /**
     * @param list<string> $commands
     * @return list<CommandResult>
     */
    public function execute(
        ServerConfig $config,
        array $commands,
        ?float $timeout = null,
        ?Cancellation $cancellation = null,
    ): array {
        $decoded = $this->sendRequest($config, [
            'type' => 'execute',
            'commands' => $commands,
            'timeout' => $timeout,
        ], $cancellation);

        return array_map(
            static fn (array $row): CommandResult => CommandResult::fromArray($row),
            (array) ($decoded['results'] ?? []),
        );
    }

    public function upload(ServerConfig $config, string $localPath, string $remotePath): SftpTransferResult
    {
        try {
            $decoded = $this->sendRequest($config, [
                'type' => 'sftp_upload',
                'localPath' => $localPath,
                'remotePath' => $remotePath,
            ]);

            return SftpTransferResult::success(
                $localPath,
                $remotePath,
                (int) ($decoded['bytes'] ?? 0),
            );
        } catch (\Throwable $e) {
            return SftpTransferResult::failure($localPath, $remotePath, $e->getMessage());
        }
    }

    public function download(ServerConfig $config, string $remotePath, string $localPath): SftpTransferResult
    {
        try {
            $decoded = $this->sendRequest($config, [
                'type' => 'sftp_download',
                'remotePath' => $remotePath,
                'localPath' => $localPath,
            ]);

            return SftpTransferResult::success(
                $remotePath,
                $localPath,
                (int) ($decoded['bytes'] ?? 0),
            );
        } catch (\Throwable $e) {
            return SftpTransferResult::failure($remotePath, $localPath, $e->getMessage());
        }
    }

    public function readFile(ServerConfig $config, string $remotePath, int $maxBytes): string
    {
        $decoded = $this->sendRequest($config, [
            'type' => 'sftp_read',
            'remotePath' => $remotePath,
            'maxBytes' => $maxBytes,
        ]);

        $data = base64_decode((string) ($decoded['data'] ?? ''), true);
        if ($data === false) {
            throw new CommandFailedException('Worker returned invalid base64 data.');
        }

        return $data;
    }

    public function listDirectory(ServerConfig $config,string $path):array
    {
        $decoded=$this->sendRequest($config,['type'=>'sftp_list','remotePath'=>$path]);
        if(!is_array($decoded['entries']??null))throw new WorkerException('Invalid SFTP listing response');
        return $decoded['entries'];
    }

    /**
     * Send a single request to the worker pool and return the decoded
     * JSON response. Serialises requests per connection key, bounds total
     * concurrency via the semaphore, and invalidates the worker on any
     * transport-level error.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sendRequest(
        ServerConfig $config,
        array $payload,
        ?Cancellation $cancellation = null,
    ): array {
        $queuedAt = hrtime(true);
        $key = $config->getConnectionKey();
        $mutex = $this->mutexes[$key] ??= new CancellableSemaphore(1);
        $queueTimer = $this->queueTimeout === null ? null : new DeadlineCancellation($this->queueTimeout);
        $queueCancellation = self::combine($cancellation, $queueTimer);
        $mutexLock = $capacityLock = $semLock = $registryLock = null;
        $handle = null;
        $startedAt = null;
        $queueMs = null;

        try {
            // Waiters on the same connection must not reserve global worker slots.
            $mutexLock = $mutex->acquire($queueCancellation);
            $capacityLock = $this->capacity->acquire($queueCancellation);
            $semLock = CancellableSemaphore::acquireFrom($this->semaphore, $queueCancellation);
            $registryLock = $this->registryMutex->acquire($queueCancellation);
            $queueCancellation?->throwIfRequested();
            $queueMs = (int) ((hrtime(true) - $queuedAt) / 1000000);
            $startedAt = hrtime(true);
            $queueCancellation = $queueTimer = null;
            $this->active[$key] = true;

            // Start the execution watchdog only after obtaining all locks.
            // Each command has its own existing remote timeout. Include connect,
            // SU/handshake overhead and a margin for the worker IPC response.
            $executionTimer = null;
            if (($payload['type'] ?? null) === 'execute') {
                $timeout = (float) ($payload['timeout'] ?? $config->commandTimeout);
                if (is_finite($timeout) && $timeout > 0) {
                    $executionTimer = new DeadlineCancellation(
                        2 * $config->connectionTimeout + max(1, count($payload['commands'] ?? [])) * ($timeout + 10) + 10
                    );
                }
            } elseif ($this->sftpTimeout !== null) {
                $executionTimer = new DeadlineCancellation($this->sftpTimeout);
            } elseif (in_array($payload['type'] ?? null, ['sftp_list', 'sftp_read'], true)) {
                // Metadata must not hold a worker indefinitely. Transfers retain
                // their existing semantics unless an explicit SFTP deadline is set.
                $executionTimer = new DeadlineCancellation(
                    2 * $config->connectionTimeout + $config->commandTimeout + 10
                );
            }
            $executionCancellation = self::combine($cancellation, $executionTimer);
            $handle = $this->acquireWorker($config, $executionCancellation);
            $registryLock->release();
            $registryLock = null;

            $request = json_encode(
                $payload + ['config' => $config->toArray()],
                JSON_THROW_ON_ERROR,
            ) . "\n";

            // WritableStream::write has no cancellation argument. Closing stdin
            // and killing the process also interrupts a backpressured write.
            $executionCancellation?->throwIfRequested();
            $subscription = $executionCancellation?->subscribe(static function () use ($handle): void {
                $handle->invalidate();
            });
            try {
                $handle->process->getStdin()->write($request);
                $line = $handle->readLine($executionCancellation);
                $executionCancellation?->throwIfRequested();
            } catch (\Throwable $e) {
                $executionCancellation?->throwIfRequested();
                throw $e;
            } finally {
                if ($subscription !== null) {
                    $executionCancellation->unsubscribe($subscription);
                }
            }
            $decoded = json_decode($line, true);
            $executionMs = (int) ((hrtime(true) - $startedAt) / 1000000);

            if (!is_array($decoded)) {
                throw new WorkerException('Worker returned invalid JSON.', phase: 'execution', failure: 'invalid_response', queueMs: $queueMs, executionMs: $executionMs);
            }

            if (($decoded['ok'] ?? false) !== true) {
                $remoteType = $decoded['errorType'] ?? null;
                if (!is_string($remoteType) || !preg_match('/\A[A-Za-z_][A-Za-z0-9_\\\\]{0,179}\z/D', $remoteType)) {
                    $remoteType = null;
                }
                throw new WorkerException((string) ($decoded['error'] ?? 'Worker error'), phase: 'execution',
                    failure: 'worker_response', remoteType: $remoteType, queueMs: $queueMs, executionMs: $executionMs);
            }

            $this->touch($key);
            return $decoded;
        } catch (\Throwable $e) {
            // Never reuse a process after an interrupted or malformed request.
            // In particular a late reply must not be consumed by the next caller.
            if ($handle !== null) {
                $handle->invalidate();
                unset($this->workers[$key]);
                $this->lru = array_values(array_filter($this->lru, static fn (string $k) => $k !== $key));
            }
            if ($e instanceof CancelledException) {
                if ($cancellation?->isRequested()) {
                    throw $e;
                }
                if ($startedAt === null && $queueTimer?->isRequested()) {
                    throw new WorkerException('Worker queue timeout.', previous: $e, phase: 'queue', failure: 'queue_timeout',
                        queueMs: (int) ((hrtime(true) - $queuedAt) / 1000000));
                }
                if ($startedAt !== null && isset($executionTimer) && $executionTimer->isRequested()) {
                    throw new WorkerException('Worker execution watchdog timeout.', previous: $e, phase: 'execution', failure: 'execution_timeout',
                        queueMs: $queueMs, executionMs: (int) ((hrtime(true) - $startedAt) / 1000000));
                }
                throw $e;
            }
            if ($e instanceof WorkerException && $e->phase !== null) {
                throw $e;
            }
            if ($startedAt === null) {
                throw $e;
            }
            throw new WorkerException($e->getMessage(), previous: $e, phase: 'execution', failure: 'transport_failure',
                remoteType: $e::class, queueMs: $queueMs, executionMs: (int) ((hrtime(true) - $startedAt) / 1000000));
        } finally {
            if ($startedAt !== null) {
                unset($this->active[$key]);
            }
            $registryLock?->release();
            $semLock?->release();
            $capacityLock?->release();
            $mutexLock?->release();
        }
    }

    private static function combine(?Cancellation $a, ?Cancellation $b): ?Cancellation
    {
        return $a === null ? $b : ($b === null ? $a : new CompositeCancellation($a, $b));
    }

    private function acquireWorker(ServerConfig $config, ?Cancellation $cancellation): WorkerHandle
    {
        $key = $config->getConnectionKey();

        if (isset($this->workers[$key]) && $this->workers[$key]->isAlive()) {
            $this->touch($key);
            return $this->workers[$key];
        }

        if (isset($this->workers[$key])) {
            $old = $this->workers[$key];
            unset($this->workers[$key]);
            $old->invalidate();
        }
        if (count($this->workers) >= $this->maxWorkers) {
            $this->evictLeastRecentlyUsed();
        }
        if (count($this->workers) >= $this->maxWorkers) {
            throw new WorkerException('Worker capacity exhausted.');
        }

        $cancellation?->throwIfRequested();
        $handle = $this->spawnWorker($cancellation);
        $this->workers[$key] = $handle;
        $this->touch($key);

        return $handle;
    }

    private function spawnWorker(?Cancellation $cancellation): WorkerHandle
    {
        $script = $this->workerScript
            ?? dirname(__DIR__, 2) . '/src/Transport/Worker/worker.php';

        $process = Process::start([$this->phpBinary, $script], cancellation: $cancellation);
        $process->getStdin()->reference();

        return new WorkerHandle($process);
    }

    private function touch(string $key): void
    {
        $this->lru = array_values(array_filter($this->lru, static fn (string $k) => $k !== $key));
        $this->lru[] = $key;
    }

    private function evictLeastRecentlyUsed(): void
    {
        foreach ($this->lru as $key) {
            if (isset($this->active[$key])) {
                continue;
            }
            if (!isset($this->workers[$key])) {
                continue;
            }

            $worker = $this->workers[$key];
            unset($this->workers[$key]);
            $this->lru = array_values(array_filter(
                $this->lru,
                static fn (string $k): bool => $k !== $key,
            ));
            // Remove from the pool before close can yield to another fiber.
            $worker->close();
            return;
        }
    }

    public function closeAll(): void
    {
        foreach ($this->workers as $worker) {
            $worker->close();
        }

        $this->workers = [];
        $this->lru = [];
        $this->active = [];
        $this->mutexes = [];
    }

    public function __destruct()
    {
        $this->closeAll();
    }
}
