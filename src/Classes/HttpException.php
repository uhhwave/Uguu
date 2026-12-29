<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

/**
 * An expected client or server error with an HTTP status and a safe message.
 *
 * Endpoints catch this at the boundary and serialize it using the format the
 * caller requested, instead of calling exit() deep inside a library class.
 */
class HttpException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $description,
    ) {
        parent::__construct($description, $status);
    }
}
