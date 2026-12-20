<?php

declare(strict_types=1);

namespace Supabase\Storage\Exception;

use Psr\Http\Message\ResponseInterface;

final class StorageApiException extends StorageException
{
    public function __construct(
        string $message,
        public readonly int $statusCode,
        public readonly ?string $error = null,
        public readonly ?ResponseInterface $response = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}
