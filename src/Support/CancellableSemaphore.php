<?php

declare(strict_types=1);

namespace AfazTech\LinOps\Support;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Amp\Sync\Lock;
use Amp\Sync\Semaphore;
use function Amp\async;

/** FIFO, fiber-local semaphore with real cancellation of queued acquisition. */
final class CancellableSemaphore implements Semaphore
{
    private int $locks = 0;
    private int $nextId = 0;

    /** @var array<int, object{future: DeferredFuture, granted: ?Lock}> */
    private array $waiting = [];

    public function __construct(private readonly int $capacity)
    {
        if ($capacity < 1) {
            throw new \InvalidArgumentException('Semaphore capacity must be positive.');
        }
    }

    public function acquire(?Cancellation $cancellation = null): Lock
    {
        $cancellation?->throwIfRequested();
        if ($this->locks < $this->capacity) {
            ++$this->locks;
            return $this->createLock();
        }

        $id = $this->nextId++;
        $waiter = (object) ['future' => new DeferredFuture(), 'granted' => null];
        $this->waiting[$id] = $waiter;
        try {
            $lock = $waiter->future->getFuture()->await($cancellation);
            $cancellation?->throwIfRequested();
            return $lock;
        } catch (\Throwable $e) {
            // Cancellation can race with a granted permit. Return it explicitly.
            unset($this->waiting[$id]);
            $waiter->granted?->release();
            throw $e;
        } finally {
            unset($this->waiting[$id]);
        }
    }

    private function createLock(): Lock
    {
        return new Lock(function (): void {
            if ($this->waiting === []) {
                --$this->locks;
                return;
            }

            $id = array_key_first($this->waiting);
            $waiter = $this->waiting[$id];
            unset($this->waiting[$id]);
            $waiter->granted = $this->createLock();
            $waiter->future->complete($waiter->granted);
        });
    }

    /** Preserve support for injected Amp semaphores whose acquire() cannot cancel.
     * An abandoned underlying waiter releases any eventual grant without using it.
     */
    public static function acquireFrom(Semaphore $semaphore, ?Cancellation $cancellation): Lock
    {
        if ($semaphore instanceof self) {
            return $semaphore->acquire($cancellation);
        }
        if ($cancellation === null) {
            return $semaphore->acquire();
        }

        $cancellation->throwIfRequested();
        $state = (object) ['abandoned' => false, 'lock' => null];
        $future = async(static function () use ($semaphore, $state): ?Lock {
            $lock = $semaphore->acquire();
            if ($state->abandoned) {
                $lock->release();
                return null;
            }
            return $state->lock = $lock;
        });
        try {
            $lock = $future->await($cancellation);
            $cancellation->throwIfRequested();
            return $lock;
        } catch (\Throwable $e) {
            $state->abandoned = true;
            $state->lock?->release();
            $future->ignore();
            throw $e;
        }
    }
}
