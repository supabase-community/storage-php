<?php

declare(strict_types=1);

namespace Supabase\Storage\Dto;

final readonly class SignedUrl
{
    public function __construct(
        public string $signedUrl,
        public ?string $path = null,
        public ?string $error = null,
    ) {}
}
