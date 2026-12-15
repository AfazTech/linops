<?php

declare(strict_types=1);

namespace AfazTech\LinOps\Exception;

final class WorkerException extends LinOpsException
{
    /** Safe diagnostic metadata; the raw worker message remains available to
     * existing callers but must not be written to credential-bearing logs. */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?string $phase = null,
        public readonly ?string $failure = null,
        public readonly ?string $remoteType = null,
        public readonly ?int $queueMs = null,
        public readonly ?int $executionMs = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
