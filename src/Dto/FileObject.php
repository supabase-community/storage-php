<?php

declare(strict_types=1);

namespace Supabase\Storage\Dto;

final readonly class FileObject
{
    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function __construct(
        public string $name,
        public ?string $id,
        public ?string $bucketId,
        public ?string $owner,
        public ?string $createdAt,
        public ?string $updatedAt,
        public ?string $lastAccessedAt,
        public ?array $metadata,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $metadata = $data['metadata'] ?? null;

        return new self(
            name: self::stringValue($data['name'] ?? null) ?? '',
            id: self::stringValue($data['id'] ?? null),
            bucketId: self::stringValue($data['bucket_id'] ?? $data['bucketId'] ?? null),
            owner: self::stringValue($data['owner'] ?? null),
            createdAt: self::stringValue($data['created_at'] ?? $data['createdAt'] ?? null),
            updatedAt: self::stringValue($data['updated_at'] ?? $data['updatedAt'] ?? null),
            lastAccessedAt: self::stringValue($data['last_accessed_at'] ?? $data['lastAccessedAt'] ?? null),
            metadata: self::metadataValue($metadata),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function metadataValue(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $result = [];

        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $result[$key] = $item;
            }
        }

        return $result;
    }

    private static function stringValue(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
