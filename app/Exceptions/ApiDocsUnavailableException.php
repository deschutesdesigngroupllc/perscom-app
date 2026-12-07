<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;
use Throwable;

use function sprintf;

class ApiDocsUnavailableException extends Exception
{
    public static function spec(?Throwable $previous = null): self
    {
        return new self(
            'The PERSCOM API reference could not be loaded right now. Try again in a few minutes, '
            .'or read https://docs.perscom.io/api-reference/introduction.',
            previous: $previous,
        );
    }

    public static function emptySpec(): self
    {
        return new self('The published OpenAPI spec documents no paths.');
    }

    public static function docs(string $url, ?Throwable $previous = null): self
    {
        return new self(
            sprintf('The PERSCOM documentation at %s could not be loaded right now. Try again in a few minutes.', $url),
            previous: $previous,
        );
    }
}
