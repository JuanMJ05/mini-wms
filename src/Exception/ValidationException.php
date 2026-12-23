<?php

declare(strict_types=1);

namespace MiniWms\Exception;

use RuntimeException;

final class ValidationException extends RuntimeException
{
    /** @param array<string, string> $errors field => message */
    public function __construct(private readonly array $errors)
    {
        parent::__construct('The input is not valid.');
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
