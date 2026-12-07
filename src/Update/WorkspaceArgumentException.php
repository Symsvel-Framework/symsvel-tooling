<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

final class WorkspaceArgumentException extends \InvalidArgumentException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
