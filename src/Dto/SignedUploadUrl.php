<?php

declare(strict_types=1);

namespace Supabase\Storage\Dto;

final readonly class SignedUploadUrl
{
    public function __construct(
        public string $signedUrl,
        public string $token,
        public string $path,
    ) {}
}
