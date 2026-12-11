# Changelog

## 0.1.0

- Complete rewrite of the Supabase Storage client for PHP 8.3+.
- Standalone package with PSR-18/PSR-17 support through `php-http/discovery`.
- Bucket operations: `listBuckets`, `getBucket`, `createBucket`, `updateBucket`, `emptyBucket`, and `deleteBucket`.
- Object operations through `from()`: `upload`, `update`, `download`, `list`, `move`, `copy`, and `remove`.
- Signed URL operations: `createSignedUrl`, `createSignedUrls`, `createSignedUploadUrl`, and `uploadToSignedUrl`.
- Local public URL generation with image transform and download options.
- Immutable `Bucket`, `FileObject`, `SignedUrl`, and `SignedUploadUrl` DTOs.
- Typed HTTP and transport exceptions.
- PHPStan level `max`, Laravel Pint, and PHPUnit 11.5 tooling.
