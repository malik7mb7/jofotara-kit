<?php

declare(strict_types=1);

namespace Jofotara;

/** Thrown when an input cannot be turned into a safe invoice or request. */
final class JofotaraError extends \InvalidArgumentException
{
    /** @param string $field Which input is wrong, for example "lines[0].quantity". */
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct("{$field}: {$message}");
    }
}
