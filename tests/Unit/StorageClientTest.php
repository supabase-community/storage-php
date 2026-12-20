<?php

declare(strict_types=1);

namespace Supabase\Storage\Tests\Unit;

use Http\Mock\Client as MockClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Supabase\Storage\Dto\Bucket;
use Supabase\Storage\Exception\InvalidOptionsException;
use Supabase\Storage\Exception\StorageApiException;
use Supabase\Storage\Exception\StorageUnknownException;
use Supabase\Storage\StorageClient;
use Supabase\Storage\StorageFileApi;

final class StorageClientTest extends TestCase
{
    private Psr17Factory $factory;

    private MockClient $httpClient;

    private StorageClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = new Psr17Factory;
        $this->httpClient = new MockClient;
        $this->client = $this->createClient();
    }

    public function test_empty_url_throws_invalid_options_exception(): void
    {
        $this->expectException(InvalidOptionsException::class);

        new StorageClient(
            '',
            [],
            $this->httpClient,
            $this->factory,
            $this->factory,
        );
    }

    public function test_non_http_url_throws_invalid_options_exception(): void
    {
        $this->expectException(InvalidOptionsException::class);

        new StorageClient(
            'ftp://example.supabase.co/storage/v1',
            [],
            $this->httpClient,
            $this->factory,
            $this->factory,
        );
    }

    public function test_list_buckets_sends_get_and_returns_buckets(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            [
                'id' => 'avatars',
                'name' => 'avatars',
                'public' => true,
                'owner' => 'owner-id',
                'file_size_limit' => 1024,
                'allowed_mime_types' => ['image/png', 'image/jpeg'],
                'created_at' => '2026-01-01T00:00:00Z',
                'updated_at' => '2026-01-02T00:00:00Z',
            ],
        ]));

        $buckets = $this->client->listBuckets();
        $request = $this->lastRequest();
        $bucket = $buckets[0] ?? null;

        self::assertCount(1, $buckets);
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://example.supabase.co/storage/v1/bucket', (string) $request->getUri());
        self::assertSame('test-key', $request->getHeaderLine('apikey'));
        self::assertSame('Bearer test-token', $request->getHeaderLine('Authorization'));
        self::assertInstanceOf(Bucket::class, $bucket);
        self::assertSame('avatars', $bucket->id);
        self::assertSame('avatars', $bucket->name);
        self::assertTrue($bucket->public);
        self::assertSame('owner-id', $bucket->owner);
        self::assertSame(1024, $bucket->fileSizeLimit);
        self::assertSame(['image/png', 'image/jpeg'], $bucket->allowedMimeTypes);
        self::assertSame('2026-01-01T00:00:00Z', $bucket->createdAt);
        self::assertSame('2026-01-02T00:00:00Z', $bucket->updatedAt);
    }

    public function test_get_bucket_encodes_id_and_returns_bucket(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            'id' => 'my bucket',
            'name' => 'my bucket',
            'public' => false,
        ]));

        $bucket = $this->client->getBucket('my bucket');
        $request = $this->lastRequest();

        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://example.supabase.co/storage/v1/bucket/my%20bucket', (string) $request->getUri());
        self::assertSame('my bucket', $bucket->id);
        self::assertFalse($bucket->public);
        self::assertNull($bucket->owner);
        self::assertNull($bucket->fileSizeLimit);
        self::assertNull($bucket->allowedMimeTypes);
    }

    public function test_create_bucket_sends_options_and_returns_name(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(['name' => 'avatars']));

        $name = $this->client->createBucket('avatars', [
            'public' => true,
            'file_size_limit' => 2048,
            'allowed_mime_types' => ['image/png'],
        ]);

        $request = $this->lastRequest();

        self::assertSame('avatars', $name);
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://example.supabase.co/storage/v1/bucket', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame([
            'id' => 'avatars',
            'name' => 'avatars',
            'public' => true,
            'file_size_limit' => 2048,
            'allowed_mime_types' => ['image/png'],
        ], $this->jsonBody($request));
    }

    public function test_create_bucket_defaults_to_private(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(['name' => 'private-bucket']));

        $this->client->createBucket('private-bucket');

        self::assertFalse($this->jsonBody($this->lastRequest())['public']);
    }

    public function test_update_bucket_sends_put_and_returns_message(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(['message' => 'Bucket updated']));

        $message = $this->client->updateBucket('avatars', ['public' => true]);
        $request = $this->lastRequest();

        self::assertSame('Bucket updated', $message);
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('https://example.supabase.co/storage/v1/bucket/avatars', (string) $request->getUri());
        self::assertSame([
            'id' => 'avatars',
            'name' => 'avatars',
            'public' => true,
        ], $this->jsonBody($request));
    }

    public function test_empty_bucket_sends_post_and_returns_message(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(['message' => 'Bucket emptied']));

        $message = $this->client->emptyBucket('avatars');
        $request = $this->lastRequest();

        self::assertSame('Bucket emptied', $message);
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://example.supabase.co/storage/v1/bucket/avatars/empty', (string) $request->getUri());
        self::assertSame('', $this->bodyOf($request));
    }

    public function test_delete_bucket_sends_delete_and_returns_message(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(['message' => 'Bucket deleted']));

        $message = $this->client->deleteBucket('avatars');
        $request = $this->lastRequest();

        self::assertSame('Bucket deleted', $message);
        self::assertSame('DELETE', $request->getMethod());
        self::assertSame('https://example.supabase.co/storage/v1/bucket/avatars', (string) $request->getUri());
    }

    public function test_from_returns_file_api_for_bucket(): void
    {
        $fileApi = $this->client->from('avatars');

        self::assertInstanceOf(StorageFileApi::class, $fileApi);
        self::assertSame(
            'https://example.supabase.co/storage/v1/object/public/avatars/folder/file.png',
            $fileApi->getPublicUrl('folder/file.png'),
        );
    }

    public function test_non_success_response_throws_storage_api_exception(): void
    {
        $response = $this->jsonResponse([
            'statusCode' => '404',
            'error' => 'not_found',
            'message' => 'Bucket not found',
        ], 404);
        $this->httpClient->addResponse($response);

        try {
            $this->client->getBucket('missing');
            self::fail('Expected StorageApiException to be thrown.');
        } catch (StorageApiException $exception) {
            self::assertSame('Bucket not found', $exception->getMessage());
            self::assertSame(404, $exception->statusCode);
            self::assertSame('not_found', $exception->error);
            self::assertSame($response, $exception->response);
            self::assertSame(404, $exception->getCode());
            self::assertNull($exception->getPrevious());
        }
    }

    public function test_non_json_error_response_uses_raw_body(): void
    {
        $this->httpClient->addResponse(new Response(500, ['Content-Type' => 'text/plain'], 'server exploded'));

        try {
            $this->client->listBuckets();
            self::fail('Expected StorageApiException to be thrown.');
        } catch (StorageApiException $exception) {
            self::assertSame('server exploded', $exception->getMessage());
            self::assertSame(500, $exception->statusCode);
            self::assertNull($exception->error);
        }
    }

    public function test_client_exception_is_wrapped_in_storage_unknown_exception(): void
    {
        $clientException = new class('network down') extends \RuntimeException implements ClientExceptionInterface {};

        $failingClient = new class($clientException) implements ClientInterface
        {
            public function __construct(private readonly ClientExceptionInterface $exception) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw $this->exception;
            }
        };

        $client = new StorageClient(
            'https://example.supabase.co/storage/v1',
            [],
            $failingClient,
            $this->factory,
            $this->factory,
        );

        try {
            $client->listBuckets();
            self::fail('Expected StorageUnknownException to be thrown.');
        } catch (StorageUnknownException $exception) {
            self::assertStringContainsString('network down', $exception->getMessage());
            self::assertSame($clientException, $exception->getPrevious());
        }
    }

    public function test_unexpected_transport_exception_is_wrapped_in_storage_unknown_exception(): void
    {
        $transportException = new \RuntimeException('socket closed');

        $failingClient = new class($transportException) implements ClientInterface
        {
            public function __construct(private readonly \RuntimeException $exception) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw $this->exception;
            }
        };

        $client = new StorageClient(
            'https://example.supabase.co/storage/v1',
            [],
            $failingClient,
            $this->factory,
            $this->factory,
        );

        try {
            $client->listBuckets();
            self::fail('Expected StorageUnknownException to be thrown.');
        } catch (StorageUnknownException $exception) {
            self::assertStringContainsString('socket closed', $exception->getMessage());
            self::assertSame($transportException, $exception->getPrevious());
        }
    }

    private function createClient(): StorageClient
    {
        return new StorageClient(
            'https://example.supabase.co/storage/v1/',
            [
                'apikey' => 'test-key',
                'Authorization' => 'Bearer test-token',
            ],
            $this->httpClient,
            $this->factory,
            $this->factory,
        );
    }

    /**
     * @param  array<mixed>  $data
     */
    private function jsonResponse(array $data, int $status = 200): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json'],
            json_encode($data, JSON_THROW_ON_ERROR),
        );
    }

    private function lastRequest(): RequestInterface
    {
        $request = $this->httpClient->getLastRequest();

        if (! $request instanceof RequestInterface) {
            throw new \RuntimeException('No request was sent.');
        }

        return $request;
    }

    private function bodyOf(RequestInterface $request): string
    {
        $body = $request->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return (string) $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(RequestInterface $request): array
    {
        $decoded = json_decode($this->bodyOf($request), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new \RuntimeException('Expected a JSON object body.');
        }

        $result = [];

        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
