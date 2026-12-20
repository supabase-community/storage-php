<?php

declare(strict_types=1);

namespace Supabase\Storage;

use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Supabase\Storage\Dto\Bucket;
use Supabase\Storage\Exception\InvalidOptionsException;
use Supabase\Storage\Exception\StorageApiException;
use Supabase\Storage\Exception\StorageException;
use Supabase\Storage\Exception\StorageUnknownException;

final readonly class StorageClient
{
    private string $url;

    /**
     * @var array<string, string>
     */
    private array $headers;

    private ClientInterface $httpClient;

    private RequestFactoryInterface $requestFactory;

    private StreamFactoryInterface $streamFactory;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        string $url,
        array $headers = [],
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
    ) {
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidOptionsException("Invalid Storage URL: {$url}");
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (! is_string($scheme) || ! in_array(strtolower($scheme), ['http', 'https'], true)) {
            throw new InvalidOptionsException('Storage URL must use the http or https scheme');
        }

        $this->url = rtrim($url, '/');
        $this->headers = $headers;
        $this->httpClient = $httpClient ?? Psr18ClientDiscovery::find();
        $this->requestFactory = $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory();
        $this->streamFactory = $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory();
    }

    /**
     * @return list<Bucket>
     */
    public function listBuckets(): array
    {
        $response = $this->request('GET', '/bucket');
        $decoded = $this->decodeJson($this->responseText($response));

        if (! is_array($decoded)) {
            throw new StorageException('Expected a JSON array while listing buckets');
        }

        $buckets = [];

        foreach ($decoded as $item) {
            if (is_array($item)) {
                $buckets[] = Bucket::fromArray(self::assocArray($item));
            }
        }

        return $buckets;
    }

    public function getBucket(string $id): Bucket
    {
        $response = $this->request('GET', '/bucket/'.rawurlencode($id));
        $decoded = $this->decodeJson($this->responseText($response));

        if (! is_array($decoded)) {
            throw new StorageException('Expected a JSON object while fetching a bucket');
        }

        return Bucket::fromArray(self::assocArray($decoded));
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function createBucket(string $id, array $options = []): string
    {
        $body = [
            'id' => $id,
            'name' => $id,
            'public' => (bool) ($options['public'] ?? false),
        ];

        $this->copyOption($body, $options, 'file_size_limit', 'fileSizeLimit');
        $this->copyOption($body, $options, 'allowed_mime_types', 'allowedMimeTypes');

        $response = $this->request('POST', '/bucket', $body);
        $data = self::assocArray($this->decodeJson($this->responseText($response)));

        return self::stringValue($data['name'] ?? null) ?? $id;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function updateBucket(string $id, array $options): string
    {
        $body = [
            'id' => $id,
            'name' => $id,
            'public' => (bool) ($options['public'] ?? false),
        ];

        $this->copyOption($body, $options, 'file_size_limit', 'fileSizeLimit');
        $this->copyOption($body, $options, 'allowed_mime_types', 'allowedMimeTypes');

        $response = $this->request('PUT', '/bucket/'.rawurlencode($id), $body);

        return $this->messageFromResponse($response);
    }

    public function emptyBucket(string $id): string
    {
        $response = $this->request('POST', '/bucket/'.rawurlencode($id).'/empty');

        return $this->messageFromResponse($response);
    }

    public function deleteBucket(string $id): string
    {
        $response = $this->request('DELETE', '/bucket/'.rawurlencode($id));

        return $this->messageFromResponse($response);
    }

    public function from(string $bucketId): StorageFileApi
    {
        return new StorageFileApi(
            url: $this->url,
            headers: $this->headers,
            bucketId: $bucketId,
            httpClient: $this->httpClient,
            requestFactory: $this->requestFactory,
            streamFactory: $this->streamFactory,
        );
    }

    /**
     * @param  array<string, mixed>|null  $json
     */
    private function request(string $method, string $path, ?array $json = null): ResponseInterface
    {
        $headers = $this->headers;
        $body = null;

        if ($json !== null) {
            try {
                $payload = json_encode($json, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new StorageException('Failed to encode request body as JSON: '.$e->getMessage(), 0, $e);
            }

            $body = $this->streamFactory->createStream($payload);
            $headers = self::withHeader($headers, 'Content-Type', 'application/json');
        }

        $request = $this->requestFactory->createRequest($method, $this->url.$path);

        foreach ($headers as $name => $value) {
            $request = $request->withAddedHeader($name, $value);
        }

        if ($body !== null) {
            $request = $request->withBody($body);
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
