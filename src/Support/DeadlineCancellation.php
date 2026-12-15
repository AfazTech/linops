<?php

declare(strict_types=1);

namespace AfazTech\LinOps\Support;

use Amp\Cancellation;
use Amp\DeferredCancellation;
use Amp\TimeoutException;
use Revolt\EventLoop;

/** A referenced deadline: a queue can be the only pending event-loop work. */
final class DeadlineCancellation implements Cancellation
{
    private readonly DeferredCancellation $source;
    private readonly Cancellation $cancellation;
    private readonly string $watcher;

    public function __construct(float $seconds)
    {
        if (!is_finite($seconds) || $seconds <= 0) {
            throw new \InvalidArgumentException('Deadline must be positive and finite.');
        }
        $this->source = $source = new DeferredCancellation();
        $this->cancellation = $source->getCancellation();
        $this->watcher = EventLoop::delay($seconds, static function () use ($source): void {
            $source->cancel(new TimeoutException('Operation deadline exceeded.'));
        });
    }

    public function __destruct()
    {
        EventLoop::cancel($this->watcher);
    }

    public function subscribe(\Closure $callback): string
    {
        return $this->cancellation->subscribe($callback);
    }

    public function unsubscribe(string $id): void
    {
        $this->cancellation->unsubscribe($id);
    }

    public function isRequested(): bool
    {
        return $this->cancellation->isRequested();
    }

    public function throwIfRequested(): void
    {
        $this->cancellation->throwIfRequested();
    }
}
