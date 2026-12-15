<?php
declare(strict_types=1);
namespace AfazTech\LinOps\Exception;

/** No command, credentials, or remote response is included. */
final class CommandExecutionException extends LinOpsException
{
    public function __construct(
        public readonly string $operation,
        public readonly ?int $exitCode,
        public readonly bool $outputTruncated = false,
    ) {
        parent::__construct($operation . ' failed or returned incomplete output.', $exitCode ?? 0);
    }
}
