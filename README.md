# Supabase Storage for PHP

A standalone, PSR-18 compatible PHP client for [Supabase Storage](https://supabase.com/storage).

## Requirements

- PHP 8.3 or newer
- A PSR-18 HTTP client and PSR-17 factories. [`php-http/discovery`](https://packagist.org/packages/php-http/discovery) automatically discovers installed implementations.

## Installation

```bash
composer require supabase/storage-php
```

## Connecting

Use the Storage endpoint of your project and the headers required by your setup.

```php
<?php

declare(strict_types=1);

use Supabase\Storage\StorageClient;

$storage = new StorageClient(
    url: 'https://<project-ref>.supabase.co/storage/v1',
    headers: [
        'apikey' => '<anon-or-service-role-key>',
        'Authorization' => 'Bearer <anon-or-service-role-key>',
    ],
);
```

You can inject a PSR-18 client and PSR-17 factories when you do not want to rely on discovery:

```php
$storage = new StorageClient(
    url: 'https://<project-ref>.supabase.co/storage/v1',
    headers: ['apikey' => '<key>'],
    httpClient: $httpClient,
    requestFactory: $requestFactory,
    streamFactory: $streamFactory,
);
```

## Buckets

```php
$buckets = $storage->listBuckets();
$bucket = $storage->getBucket('avatars');

$name = $storage->createBucket('avatars', [
    'public' => true,
    'file_size_limit' => 5 * 1024 * 1024,
    'allowed_mime_types' => ['image/png', 'image/jpeg'],
]);

$storage->updateBucket('avatars', ['public' => false]);
$storage->emptyBucket('avatars');
$storage->deleteBucket('avatars');
```

Bucket operations return immutable DTOs or response messages.

## Files

Object operations are scoped to a bucket with `from()`.

```php
$files = $storage->from('avatars');

$uploaded = $files->upload('users/avatar.png', $binaryContents, [
    'contentType' => 'image/png',
    'cacheControl' => '3600',
    'upsert' => true,
]);

$updated = $files->update('users/avatar.png', $newBinaryContents, [
    'contentType' => 'image/png',
]);

$stream = $files->download('users/avatar.png');
$entries = $files->list('users');

$files->move('users/avatar.png', 'users/old/avatar.png');
$files->copy('users/avatar.png', 'users/avatar-copy.png');
$files->remove(['users/old/avatar.png']);
```

`upload()` and `update()` accept a `string` or a `StreamInterface`. `download()` returns a `StreamInterface`.

## Signed URLs

```php
$signed = $files->createSignedUrl('users/avatar.png', 3600, [
    'download' => 'avatar.png',
]);

echo $signed->signedUrl;

$signedUrls = $files->createSignedUrls(
    ['users/avatar.png', 'users/avatar-copy.png'],
    3600,
);

$signedUpload = $files->createSignedUploadUrl('users/new-avatar.png');
$files->uploadToSignedUrl(
    'users/new-avatar.png',
    $signedUpload->token,
    $binaryContents,
);
```

## Public URLs

`getPublicUrl()` builds the URL locally and does not make a network request.

```php
$url = $files->getPublicUrl('users/avatar.png');

$transformed = $files->getPublicUrl('users/avatar.png', [
    'download' => 'avatar.png',
    'transform' => [
        'width' => 256,
        'height' => 256,
        'resize' => 'cover',
        'format' => 'webp',
        'quality' => 80,
    ],
]);
```

## Migrating from 0.0.x

The `0.1.0` release is a full rewrite:

- Construct `StorageClient` with the full Storage base URL and headers instead of an API key, project reference, domain and path.
- Use `$client->from($bucketId)` for object operations. The legacy `StorageBucket` and `StorageFile` classes were removed.
- Bucket and file methods now return DTOs, arrays, strings, or `StreamInterface` values instead of raw PSR-7 responses.
- Failures use `StorageApiException`, `StorageUnknownException`, `InvalidOptionsException`, and the shared `StorageException` base class.
