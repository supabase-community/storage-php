<?php

declare(strict_types=1);

namespace Supabase\Storage\Dto;

final readonly class Bucket
{
    /**
     * @param  list<string>|null  $allowedMimeTypes
     */
    public function __construct(
        public string $id,
        public string $name,
        public bool $public,
        public ?string $owner,
        public ?int $fileSizeLimit,
        public ?array $allowedMimeTypes,
        public ?string $createdAt,
        public ?string $updatedAt,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $allowedMimeTypes = $data['allowed_mime_types'] ?? $data['allowedMimeTypes'] ?? null;
        $fileSizeLimit = $data['file_size_limit'] ?? $data['fileSizeLimit'] ?? null;

        return new self(
            id: self::stringValue($data['id'] ?? null) ?? '',
            name: self::stringValue($data['name'] ?? null) ?? '',
            public: (bool) ($data['public'] ?? false),
            owner: self::stringValue($data['owner'] ?? null),
            fileSizeLimit: self::intValue($fileSizeLimit),
            allowedMimeTypes: self::stringList($allowedMimeTypes),
            createdAt: self::stringValue($data['created_at'] ?? $data['createdAt'] ?? null),
            updatedAt: self::stringValue($data['updated_at'] ?? $data['updatedAt'] ?? null),
        );
    }

    private static function stringValue(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function intValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @return list<string>|null
     */
    private static function stringList(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $result = [];

        foreach ($value as $item) {
            if (is_string($item)) {
                $result[] = $item;
            }
        }

        return $result;
    }
}
