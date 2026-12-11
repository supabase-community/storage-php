<?php

declare(strict_types=1);

namespace Supabase\Storage\Tests\Unit;

use Http\Mock\Client as MockClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Supabase\Storage\Dto\FileObject;
use Supabase\Storage\Dto\SignedUploadUrl;
use Supabase\Storage\Dto\SignedUrl;
use Supabase\Storage\Exception\StorageApiException;
use Supabase\Storage\StorageClient;
use Supabase\Storage\StorageFileApi;

final class StorageFileApiTest extends TestCase
{
    private Psr17Factory $factory;

    private MockClient $httpClient;

    private StorageClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = new Psr17Factory;
        $this->httpClient = new MockClient;
        $this->client = new StorageClient(
            'https://example.supabase.co/storage/v1',
            [
                'apikey' => 'test-key',
                'Authorization' => 'Bearer test-token',
            ],
            $this->httpClient,
            $this->factory,
            $this->factory,
        );
    }

    public function test_upload_sends_default_headers_and_returns_result(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            'id' => 'object-id',
            'path' => 'folder/hello world.txt',
            'fullPath' => 'avatars/folder/hello world.txt',
        ]));

        $result = $this->fileApi()->upload('folder/hello world.txt', 'hello');
        $request = $this->lastRequest();

        self::assertSame('POST', $request->getMethod());
        self::assertSame(
            'https://example.supabase.co/storage/v1/object/avatars/folder/hello%20world.txt',
            (string) $request->getUri(),
        );
        self::assertSame('application/octet-stream', $request->getHeaderLine('Content-Type'));
        self::assertSame('3600', $request->getHeaderLine('cache-control'));
        self::assertSame('', $request->getHeaderLine('x-upsert'));
        self::assertSame('hello', $this->bodyOf($request));
        self::assertSame('object-id', $result['id'] ?? null);
        self::assertSame('folder/hello world.txt', $result['path']);
        self::assertSame('avatars/folder/hello world.txt', $result['fullPath'] ?? null);
    }

    public function test_upload_supports_upsert_duplex_and_custom_headers(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(['path' => 'data.csv']));

        $this->fileApi()->upload('data.csv', 'a,b', [
            'contentType' => 'text/csv',
            'cacheControl' => '30',
            'upsert' => true,
            'duplex' => true,
            'headers' => [
                'x-custom' => 'custom-value',
                'cache-control' => '15',
            ],
        ]);

        $request = $this->lastRequest();

        self::assertSame('text/csv', $request->getHeaderLine('Content-Type'));
        self::assertSame('15', $request->getHeaderLine('cache-control'));
        self::assertSame('true', $request->getHeaderLine('x-upsert'));
        self::assertSame('half', $request->getHeaderLine('duplex'));
        self::assertSame('custom-value', $request->getHeaderLine('x-custom'));
    }

    public function test_update_sends_put_and_accepts_stream_body(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(['path' => 'folder/file.txt']));

        $result = $this->fileApi()->update(
            'folder/file.txt',
            $this->factory->createStream('updated contents'),
            ['upsert' => true],
        );

        $request = $this->lastRequest();

        self::assertSame('PUT', $request->getMethod());
        self::assertSame(
            'https://example.supabase.co/storage/v1/object/avatars/folder/file.txt',
            (string) $request->getUri(),
        );
        self::assertSame('true', $request->getHeaderLine('x-upsert'));
        self::assertSame('updated contents', $this->bodyOf($request));
        self::assertSame('folder/file.txt', $result['path']);
    }

    public function test_download_returns_response_stream(): void
    {
        $this->httpClient->addResponse(new Response(200, ['Content-Type' => 'image/png'], 'image-bytes'));

        $stream = $this->fileApi()->download('folder/image.png');
        $request = $this->lastRequest();

        self::assertSame('GET', $request->getMethod());
        self::assertSame(
            'https://example.supabase.co/storage/v1/object/avatars/folder/image.png',
            (string) $request->getUri(),
        );
        self::assertSame('image-bytes', $this->streamContents($stream));
    }

    public function test_download_with_transform_uses_render_endpoint_and_query(): void
    {
        $this->httpClient->addResponse(new Response(200, ['Content-Type' => 'image/webp'], 'transformed'));

        $stream = $this->fileApi()->download('folder/image.png', [
            'transform' => [
                'width' => 200,
                'height' => 100,
                'resize' => 'cover',
                'format' => 'webp',
                'quality' => 80,
            ],
        ]);

        $request = $this->lastRequest();

        self::assertSame(
            'https://example.supabase.co/storage/v1/render/image/authenticated/avatars/folder/image.png'
            .'?width=200&height=100&resize=cover&format=webp&quality=80',
            (string) $request->getUri(),
        );
        self::assertSame('transformed', $this->streamContents($stream));
    }

    public function test_list_sends_search_options_and_returns_file_objects(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            [
                'name' => 'one.txt',
                'id' => 'one-id',
                'bucket_id' => 'avatars',
                'owner' => 'owner-id',
                'created_at' => '2026-01-01T00:00:00Z',
                'updated_at' => '2026-01-02T00:00:00Z',
                'last_accessed_at' => '2026-01-03T00:00:00Z',
                'metadata' => ['size' => 12],
            ],
        ]));

        $files = $this->fileApi()->list('folder', ['limit' => 10, 'search' => 'one']);
        $request = $this->lastRequest();
        $file = $files[0] ?? null;

        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://example.supabase.co/storage/v1/object/list/avatars', (string) $request->getUri());
        self::assertSame([
            'prefix' => 'folder',
            'limit' => 10,
            'offset' => 0,
            'sortBy' => [
                'column' => 'name',
                'order' => 'asc',
            ],
            'search' => 'one',
        ], $this->jsonBody($request));
        self::assertCount(1, $files);
        self::assertInstanceOf(FileObject::class, $file);
        self::assertSame('one.txt', $file->name);
        self::assertSame('one-id', $file->id);
        self::assertSame('avatars', $file->bucketId);
        self::assertSame('owner-id', $file->owner);
        self::assertSame(['size' => 12], $file->metadata);
    }

    public function test_move_sends_destination_bucket_and_returns_message(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(['message' => 'File moved']));

        $message = $this->fileApi()->move('folder/one.txt', 'folder/two.txt', [
            'destinationBucket' => 'other bucket',
        ]);

        $request = $this->lastRequest();

        self::assertSame('File moved', $message);
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://example.supabase.co/storage/v1/object/move', (string) $request->getUri());
        self::assertSame([
            'bucketId' => 'avatars',
            'sourceKey' => 'folder/one.txt',
            'destinationKey' => 'folder/two.txt',
            'destinationBucket' => 'other bucket',
        ], $this->jsonBody($request));
    }

    public function test_copy_sends_request_and_returns_message(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(['message' => 'File copied']));

        $message = $this->fileApi()->copy('folder/one.txt', 'folder/copy.txt');
        $request = $this->lastRequest();

        self::assertSame('File copied', $message);
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://example.supabase.co/storage/v1/object/copy', (string) $request->getUri());
        self::assertSame([
            'bucketId' => 'avatars',
            'sourceKey' => 'folder/one.txt',
            'destinationKey' => 'folder/copy.txt',
        ], $this->jsonBody($request));
    }

    public function test_remove_sends_prefixes_and_returns_file_objects(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            [
                'name' => 'one.txt',
                'bucket_id' => 'avatars',
            ],
        ]));

        $files = $this->fileApi()->remove(['folder/one.txt', 'folder/two.txt']);
        $request = $this->lastRequest();
        $file = $files[0] ?? null;

        self::assertSame('DELETE', $request->getMethod());
        self::assertSame('https://example.supabase.co/storage/v1/object/avatars', (string) $request->getUri());
        self::assertSame([
            'prefixes' => ['folder/one.txt', 'folder/two.txt'],
        ], $this->jsonBody($request));
        self::assertCount(1, $files);
        self::assertInstanceOf(FileObject::class, $file);
        self::assertSame('one.txt', $file->name);
    }

    public function test_create_signed_url_prepends_base_url_and_sends_options(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            'signedURL' => '/object/sign/avatars/folder/image.png?token=signed-token',
        ]));

        $signed = $this->fileApi()->createSignedUrl('folder/image.png', 60, [
            'download' => 'image.png',
            'transform' => ['width' => 100],
        ]);

        $request = $this->lastRequest();

        self::assertInstanceOf(SignedUrl::class, $signed);
        self::assertSame(
            'https://example.supabase.co/storage/v1/object/sign/avatars/folder/image.png?token=signed-token',
            $signed->signedUrl,
        );
        self::assertSame('folder/image.png', $signed->path);
        self::assertNull($signed->error);
        self::assertSame('POST', $request->getMethod());
        self::assertSame(
            'https://example.supabase.co/storage/v1/object/sign/avatars/folder/image.png',
            (string) $request->getUri(),
        );
        self::assertSame([
            'expiresIn' => 60,
            'download' => 'image.png',
            'transform' => ['width' => 100],
        ], $this->jsonBody($request));
    }

    public function test_create_signed_url_keeps_absolute_url(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            'signedURL' => 'https://cdn.example.com/signed/image.png',
            'path' => 'folder/image.png',
        ]));

        $signed = $this->fileApi()->createSignedUrl('folder/image.png', 60);

        self::assertSame('https://cdn.example.com/signed/image.png', $signed->signedUrl);
    }

    public function test_create_signed_urls_returns_list_with_absolute_urls(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            [
                'signedURL' => '/object/sign/avatars/one.txt?token=one',
                'path' => 'one.txt',
            ],
            [
                'signedURL' => '/object/sign/avatars/two.txt?token=two',
                'path' => 'two.txt',
                'error' => null,
            ],
        ]));

        $signedUrls = $this->fileApi()->createSignedUrls(['one.txt', 'two.txt'], 120);
        $request = $this->lastRequest();
        $first = $signedUrls[0] ?? null;
        $second = $signedUrls[1] ?? null;

        self::assertSame([
            'paths' => ['one.txt', 'two.txt'],
            'expiresIn' => 120,
        ], $this->jsonBody($request));
        self::assertCount(2, $signedUrls);
        self::assertInstanceOf(SignedUrl::class, $first);
        self::assertInstanceOf(SignedUrl::class, $second);
        self::assertSame(
            'https://example.supabase.co/storage/v1/object/sign/avatars/one.txt?token=one',
            $first->signedUrl,
        );
        self::assertSame('two.txt', $second->path);
        self::assertNull($second->error);
    }

    public function test_create_signed_upload_url_returns_token_and_upsert_header(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            'url' => '/object/upload/sign/avatars/folder/file.txt?token=upload-token',
            'token' => 'upload-token',
        ]));

        $signed = $this->fileApi()->createSignedUploadUrl('folder/file.txt', ['upsert' => true]);
        $request = $this->lastRequest();

        self::assertInstanceOf(SignedUploadUrl::class, $signed);
        self::assertSame(
            'https://example.supabase.co/storage/v1/object/upload/sign/avatars/folder/file.txt?token=upload-token',
            $signed->signedUrl,
        );
        self::assertSame('upload-token', $signed->token);
        self::assertSame('folder/file.txt', $signed->path);
        self::assertSame('POST', $request->getMethod());
        self::assertSame('true', $request->getHeaderLine('x-upsert'));
    }

    public function test_upload_to_signed_url_sends_token_query_and_body(): void
    {
        $this->httpClient->addResponse($this->jsonResponse([
            'path' => 'folder/file.txt',
        ]));

        $result = $this->fileApi()->uploadToSignedUrl(
            'folder/file.txt',
            'token+/=',
            'signed body',
            ['contentType' => 'text/plain', 'upsert' => true],
        );

        $request = $this->lastRequest();

        self::assertSame('PUT', $request->getMethod());
        self::assertSame(
            'https://example.supabase.co/storage/v1/object/upload/sign/avatars/folder/file.txt'
            .'?token=token%2B%2F%3D',
            (string) $request->getUri(),
        );
        self::assertSame('text/plain', $request->getHeaderLine('Content-Type'));
        self::assertSame('true', $request->getHeaderLine('x-upsert'));
        self::assertSame('signed body', $this->bodyOf($request));
        self::assertSame('folder/file.txt', $result['path']);
    }

    public function test_get_public_url_builds_url_without_network_request(): void
    {
        $url = $this->fileApi()->getPublicUrl('folder/my file.png');

        self::assertSame(
            'https://example.supabase.co/storage/v1/object/public/avatars/folder/my%20file.png',
            $url,
        );
        self::assertCount(0, $this->httpClient->getRequests());
    }

    public function test_get_public_url_with_transform_and_download(): void
    {
        $url = $this->fileApi()->getPublicUrl('image.png', [
            'download' => 'image.png',
            'transform' => [
                'width' => 100,
                'height' => 50,
                'resize' => 'contain',
                'format' => 'png',
                'quality' => 90,
            ],
        ]);

        self::assertSame(
            'https://example.supabase.co/storage/v1/render/image/public/avatars/image.png'
            .'?download=image.png&width=100&height=50&resize=contain&format=png&quality=90',
            $url,
        );
        self::assertCount(0, $this->httpClient->getRequests());
    }

    public function test_get_public_url_download_true(): void
    {
        self::assertSame(
            'https://example.supabase.co/storage/v1/object/public/avatars/file.txt?download=true',
            $this->fileApi()->getPublicUrl('file.txt', ['download' => true]),
        );
    }

    public function test_non_success_response_throws_storage_api_exception(): void
    {
        $response = $this->jsonResponse([
            'statusCode' => '409',
            'error' => 'Duplicate',
            'message' => 'The resource already exists',
        ], 409);
        $this->httpClient->addResponse($response);

        try {
            $this->fileApi()->upload('file.txt', 'body');
            self::fail('Expected StorageApiException to be thrown.');
        } catch (StorageApiException $exception) {
            self::assertSame('The resource already exists', $exception->getMessage());
            self::assertSame(409, $exception->statusCode);
            self::assertSame('Duplicate', $exception->error);
            self::assertSame($response, $exception->response);
            self::assertSame(409, $exception->getCode());
        }
    }

    private function fileApi(): StorageFileApi
    {
        return $this->client->from('avatars');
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

    private function streamContents(StreamInterface $stream): string
    {
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return (string) $stream;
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
