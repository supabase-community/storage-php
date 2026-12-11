<?php

declare(strict_types=1);

namespace Supabase\Storage;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Supabase\Storage\Dto\FileObject;
use Supabase\Storage\Dto\SignedUploadUrl;
use Supabase\Storage\Dto\SignedUrl;
use Supabase\Storage\Exception\StorageApiException;
use Supabase\Storage\Exception\StorageException;
use Supabase\Storage\Exception\StorageUnknownException;

final readonly class StorageFileApi
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        private string $url,
        private array $headers,
        private string $bucketId,
        private ClientInterface $httpClient,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array{id?: string, path: string, fullPath?: string}
     */
    public function upload(string $path, string|StreamInterface $body, array $options = []): array
    {
        $response = $this->request(
            'POST',
            '/object/'.$this->encodedBucketId().'/'.$this->encodePath($path),
            $this->uploadHeaders($options),
            body: $body,
        );

        return $this->uploadResult($response, $path);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{id?: string, path: string, fullPath?: string}
     */
    public function update(string $path, string|StreamInterface $body, array $options = []): array
    {
        $response = $this->request(
            'PUT',
            '/object/'.$this->encodedBucketId().'/'.$this->encodePath($path),
            $this->uploadHeaders($options),
            body: $body,
        );

        return $this->uploadResult($response, $path);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function download(string $path, array $options = []): StreamInterface
    {
        $transform = $options['transform'] ?? null;
        $hasTransform = is_array($transform);
        $endpoint = $hasTransform ? 'render/image/authenticated' : 'object';
        $query = [];

        if ($hasTransform) {
            $query = array_merge($query, self::transformQuery($transform));
        }

        if (array_key_exists('download', $options)) {
            $query = array_merge($query, self::downloadQuery($options['download']));
        }

        $path = '/'.$endpoint.'/'.$this->encodedBucketId().'/'.$this->encodePath($path);
        $response = $this->request('GET', $path, $this->headers, query: $query);

        return $response->getBody();
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<FileObject>
     */
    public function list(?string $path = null, array $options = []): array
    {
        $body = array_merge([
            'prefix' => $path ?? '',
            'limit' => 100,
            'offset' => 0,
            'sortBy' => [
                'column' => 'name',
                'order' => 'asc',
            ],
        ], $options);

        $response = $this->request(
            'POST',
            '/object/list/'.$this->encodedBucketId(),
            $this->headers,
            $body,
        );

        $decoded = $this->decodeJson($this->responseText($response));

        if (! is_array($decoded)) {
            throw new StorageException('Expected a JSON array while listing files');
        }

        $files = [];

        foreach ($decoded as $item) {
            if (is_array($item)) {
                $files[] = FileObject::fromArray(self::assocArray($item));
            }
        }

        return $files;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function move(string $fromPath, string $toPath, array $options = []): string
    {
        $body = [
            'bucketId' => $this->bucketId,
            'sourceKey' => $fromPath,
            'destinationKey' => $toPath,
        ];

        $this->copyOption($body, $options, 'destinationBucket', 'destination_bucket');

        $response = $this->request('POST', '/object/move', $this->headers, $body);

        return $this->messageFromResponse($response);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function copy(string $fromPath, string $toPath, array $options = []): string
    {
        $body = [
            'bucketId' => $this->bucketId,
            'sourceKey' => $fromPath,
            'destinationKey' => $toPath,
        ];

        $this->copyOption($body, $options, 'destinationBucket', 'destination_bucket');

        $response = $this->request('POST', '/object/copy', $this->headers, $body);

        return $this->messageFromResponse($response);
    }

    /**
     * @param  list<string>  $paths
     * @return list<FileObject>
     */
    public function remove(array $paths): array
    {
        $response = $this->request(
            'DELETE',
            '/object/'.$this->encodedBucketId(),
            $this->headers,
            ['prefixes' => $paths],
        );

        $decoded = $this->decodeJson($this->responseText($response));

        if (! is_array($decoded)) {
            throw new StorageException('Expected a JSON array while removing files');
        }

        $files = [];

        foreach ($decoded as $item) {
            if (is_array($item)) {
                $files[] = FileObject::fromArray(self::assocArray($item));
            }
        }

        return $files;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function createSignedUrl(string $path, int $expiresIn, array $options = []): SignedUrl
    {
        $body = ['expiresIn' => $expiresIn];

        if (array_key_exists('download', $options)) {
            $body['download'] = $options['download'];
        }

        if (array_key_exists('transform', $options)) {
            $body['transform'] = $options['transform'];
        }

        $response = $this->request(
            'POST',
            '/object/sign/'.$this->encodedBucketId().'/'.$this->encodePath($path),
            $this->headers,
            $body,
        );

        $data = self::assocArray($this->decodeJson($this->responseText($response)));
        $signedUrl = self::stringValue($data['signedURL'] ?? $data['signedUrl'] ?? null);

        if ($signedUrl === null) {
            throw new StorageException('Storage response did not include a signed URL');
        }

        return new SignedUrl(
            signedUrl: $this->absoluteUrl($signedUrl),
            path: self::stringValue($data['path'] ?? null) ?? $path,
            error: self::stringValue($data['error'] ?? null),
        );
    }

    /**
     * @param  list<string>  $paths
     * @param  array<string, mixed>  $options
     * @return list<SignedUrl>
     */
    public function createSignedUrls(array $paths, int $expiresIn, array $options = []): array
    {
        $body = [
            'paths' => $paths,
            'expiresIn' => $expiresIn,
        ];

        if (array_key_exists('download', $options)) {
            $body['download'] = $options['download'];
        }

        if (array_key_exists('transform', $options)) {
            $body['transform'] = $options['transform'];
        }

        $response = $this->request(
            'POST',
            '/object/sign/'.$this->encodedBucketId(),
            $this->headers,
            $body,
        );

        $decoded = $this->decodeJson($this->responseText($response));

        if (! is_array($decoded)) {
            throw new StorageException('Expected a JSON array while creating signed URLs');
        }

        $signedUrls = [];
        $index = 0;

        foreach ($decoded as $item) {
            if (! is_array($item)) {
                $index++;

                continue;
            }

            $data = self::assocArray($item);
            $signedUrl = self::stringValue($data['signedURL'] ?? $data['signedUrl'] ?? null) ?? '';

            $signedUrls[] = new SignedUrl(
                signedUrl: $signedUrl === '' ? '' : $this->absoluteUrl($signedUrl),
                path: self::stringValue($data['path'] ?? null) ?? ($paths[$index] ?? null),
                error: self::stringValue($data['error'] ?? null),
            );

            $index++;
        }

        return $signedUrls;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function createSignedUploadUrl(string $path, array $options = []): SignedUploadUrl
    {
        $headers = $this->headers;

        if (($options['upsert'] ?? false) === true) {
            $headers = self::withHeader($headers, 'x-upsert', 'true');
        }

        $response = $this->request(
            'POST',
            '/object/upload/sign/'.$this->encodedBucketId().'/'.$this->encodePath($path),
            $headers,
        );

        $data = self::assocArray($this->decodeJson($this->responseText($response)));
        $signedUrl = self::stringValue($data['url'] ?? $data['signedURL'] ?? $data['signedUrl'] ?? null);
        $token = self::stringValue($data['token'] ?? null);

        if ($signedUrl === null || $token === null) {
            throw new StorageException('Storage response did not include a signed upload URL and token');
        }

        return new SignedUploadUrl(
            signedUrl: $this->absoluteUrl($signedUrl),
            token: $token,
            path: self::stringValue($data['path'] ?? null) ?? $path,
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{id?: string, path: string, fullPath?: string}
     */
    public function uploadToSignedUrl(
        string $path,
        string $token,
        string|StreamInterface $body,
        array $options = [],
    ): array {
        $response = $this->request(
            'PUT',
            '/object/upload/sign/'.$this->encodedBucketId().'/'.$this->encodePath($path),
            $this->uploadHeaders($options),
            body: $body,
            query: ['token' => $token],
        );

        return $this->uploadResult($response, $path);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function getPublicUrl(string $path, array $options = []): string
    {
        $transform = $options['transform'] ?? null;
        $hasTransform = is_array($transform);
        $endpoint = $hasTransform ? 'render/image/public' : 'object/public';
        $query = [];

        if (array_key_exists('download', $options)) {
            $query = array_merge($query, self::downloadQuery($options['download']));
        }

        if ($hasTransform) {
            $query = array_merge($query, self::transformQuery($transform));
        }

        return $this->url.'/'.$endpoint.'/'.$this->encodedBucketId().'/'.$this->encodePath($path)
            .self::queryString($query);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $json
     * @param  array<string, string>  $query
     */
    private function request(
        string $method,
        string $path,
        array $headers,
        ?array $json = null,
        string|StreamInterface|null $body = null,
        array $query = [],
    ): ResponseInterface {
        if ($json !== null) {
            try {
                $payload = json_encode($json, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new StorageException('Failed to encode request body as JSON: '.$e->getMessage(), 0, $e);
            }

            $body = $this->streamFactory->createStream($payload);
            $headers = self::withHeader($headers, 'Content-Type', 'application/json');
        }

        $bodyStream = is_string($body) ? $this->streamFactory->createStream($body) : $body;

        $request = $this->requestFactory->createRequest(
            $method,
            $this->url.$path.self::queryString($query),
        );

        foreach ($headers as $name => $value) {
            $request = $request->withAddedHeader($name, $value);
        }

        if ($bodyStream !== null) {
            $request = $request->withBody($bodyStream);
        }

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            throw new StorageUnknownException('Failed to send Storage request: '.$e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            throw new StorageUnknownException('Unexpected Storage transport failure: '.$e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();

        if ($status < 200 || $status >= 300) {
            $rawBody = $this->responseText($response);
            $data = $this->decodeJsonOrNull($rawBody);
            $error = is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : null;
            $message = is_array($data) && is_string($data['message'] ?? null)
                ? $data['message']
                : ($error ?? ($rawBody !== '' ? $rawBody : "Storage request failed with status {$status}"));

            throw new StorageApiException($message, $status, $error, $response);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, string>
     */
    private function uploadHeaders(array $options): array
    {
        $headers = $this->headers;
        $contentType = self::optionString($options, 'contentType') ?? 'application/octet-stream';
        $cacheControl = self::optionString($options, 'cacheControl') ?? '3600';

        $headers = self::withHeader($headers, 'Content-Type', $contentType);
        $headers = self::withHeader($headers, 'cache-control', $cacheControl);

        if (($options['upsert'] ?? false) === true) {
            $headers = self::withHeader($headers, 'x-upsert', 'true');
        }

        $duplex = $options['duplex'] ?? null;

        if ($duplex === true) {
            $headers = self::withHeader($headers, 'duplex', 'half');
        } elseif (is_string($duplex) && $duplex !== '') {
            $headers = self::withHeader($headers, 'duplex', $duplex);
        }

        $customHeaders = $options['headers'] ?? null;

        if (is_array($customHeaders)) {
            foreach ($customHeaders as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $headers = self::withHeader($headers, $name, $value);
                }
            }
        }

        return $headers;
    }

    /**
     * @return array{id?: string, path: string, fullPath?: string}
     */
    private function uploadResult(ResponseInterface $response, string $requestedPath): array
    {
        $data = self::assocArray($this->decodeJson($this->responseText($response)));
        $fullPath = self::stringValue($data['fullPath'] ?? $data['full_path'] ?? $data['Key'] ?? null);
        $path = self::stringValue($data['path'] ?? null) ?? $fullPath ?? $requestedPath;
        $id = self::stringValue($data['id'] ?? $data['Id'] ?? null);

        $result = ['path' => $path];

        if ($id !== null) {
            $result['id'] = $id;
        }

        if ($fullPath !== null) {
            $result['fullPath'] = $fullPath;
        }

        return $result;
    }

    private function messageFromResponse(ResponseInterface $response): string
    {
        $rawBody = $this->responseText($response);
        $data = self::assocArray($this->decodeJsonOrNull($rawBody));

        return self::stringValue($data['message'] ?? null)
            ?? self::stringValue($data['error'] ?? null)
            ?? $rawBody;
    }

    private function responseText(ResponseInterface $response): string
    {
        $body = $response->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $text = (string) $body;

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $text;
    }

    private function decodeJson(string $rawBody): mixed
    {
        if ($rawBody === '') {
            return null;
        }

        try {
            return json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new StorageException('Failed to decode Storage response as JSON: '.$e->getMessage(), 0, $e);
        }
    }

    private function decodeJsonOrNull(string $rawBody): mixed
    {
        try {
            return $this->decodeJson($rawBody);
        } catch (StorageException) {
            return null;
        }
    }

    private function absoluteUrl(string $url): string
    {
        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        return $this->url.'/'.ltrim($url, '/');
    }

    private function encodedBucketId(): string
    {
        return rawurlencode($this->bucketId);
    }

    private function encodePath(string $path): string
    {
        $path = trim($path, '/');

        if ($path === '') {
            return '';
        }

        return implode('/', array_map(
            static fn (string $segment): string => rawurlencode($segment),
            explode('/', $path),
        ));
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $options
     */
    private function copyOption(array &$body, array $options, string $key, string $alias): void
    {
        if (array_key_exists($key, $options)) {
            $body[$key] = $options[$key];

            return;
        }

        if (array_key_exists($alias, $options)) {
            $body[$key] = $options[$alias];
        }
    }

    /**
     * @param  array<mixed>  $transform
     * @return array<string, string>
     */
    private static function transformQuery(array $transform): array
    {
        $query = [];

        foreach (['width', 'height', 'resize', 'format', 'quality'] as $key) {
            $value = $transform[$key] ?? null;

            if (is_string($value) || is_int($value) || is_float($value)) {
                $query[$key] = (string) $value;
            }
        }

        return $query;
    }

    /**
     * @return array<string, string>
     */
    private static function downloadQuery(mixed $download): array
    {
        if ($download === true) {
            return ['download' => 'true'];
        }

        if (is_string($download) && $download !== '') {
            return ['download' => $download];
        }

        if (is_int($download) || is_float($download)) {
            return ['download' => (string) $download];
        }

        return [];
    }

    /**
     * @param  array<string, string>  $query
     */
    private static function queryString(array $query): string
    {
        if ($query === []) {
            return '';
        }

        return '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private static function optionString(array $options, string $key): ?string
    {
        $value = $options[$key] ?? null;

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private static function withHeader(array $headers, string $name, string $value): array
    {
        $normalized = strtolower($name);
        $result = [];

        foreach ($headers as $headerName => $headerValue) {
            if (strtolower($headerName) !== $normalized) {
                $result[$headerName] = $headerValue;
            }
        }

        $result[$name] = $value;

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function assocArray(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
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
