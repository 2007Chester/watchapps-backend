<?php

namespace App\Mcp;

final class Problem extends \RuntimeException
{
    public static function check(bool $valid, string $message): void
    {
        if (! $valid) {
            throw new self($message);
        }
    }
}
