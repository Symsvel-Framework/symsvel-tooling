<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

final class WorkspaceOperationException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
