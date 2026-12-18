<?php

namespace Tests\Feature;

use App\Services\CloudAssetStorageService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class GoogleCloudStorageProtocolTest extends TestCase
{
    private const TOKEN = 'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/token';
    private const OBJECT = 'https://storage.googleapis.com/storage/v1/b/aqer-test/o/private%2Flisting-originals%2Fa%20b.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.uat_storage_provider', 'gcs');
        config()->set('services.supabase_storage.enabled', true);
        config()->set('services.google_cloud_storage.bucket', 'aqer-test');
        Http::preventStrayRequests();
    }

    public function test_writes_and_removes_private_objects_using_the_attached_runtime_identity(): void
    {
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'synthetic-token', 'expires_in' => 600]),
            'https://storage.googleapis.com/upload/storage/v1/b/aqer-test/o?*' => function (Request $request) {
                $this->assertSame(
                    str_contains($request->url(), 'ifGenerationMatch') ? 'stream-test' : 'replacement',
                    $request->body(),
                );
                return Http::response([], 200);
            },
            self::OBJECT => Http::response('', 404),
        ]);
        $storage = app(CloudAssetStorageService::class);
        $path = 'listing-originals/a b.jpg';
        $source = tempnam(sys_get_temp_dir(), 'aqer-gcs-');
        try {
            file_put_contents($source, 'stream-test');
            $storage->writePrivateFromFile($path, $source, 'image/jpeg');
            $storage->writePrivate($path, 'replacement', 'image/jpeg');
            $storage->deletePrivate($path);
        } finally {
            unlink($source);
        }
        Http::assertSent(fn (Request $request) => $request->url() === self::TOKEN &&
            $request->hasHeader('Metadata-Flavor', 'Google'));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' &&
            str_ends_with($request->url(), 'ifGenerationMatch=0') &&
            $request->hasHeader('Authorization', 'Bearer synthetic-token'));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' &&
            ! str_contains($request->url(), 'ifGenerationMatch'));
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && $request->url() === self::OBJECT);
        Http::assertSentCount(4);
    }

    public function test_range_reads_validated_bytes_and_checks_existence_using_metadata(): void
    {
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'synthetic-token', 'expires_in' => 600]),
            'https://storage.googleapis.com/*' => fn (Request $request) => $request->hasHeader('Range', 'bytes=2-3')
                ? Http::response('23', 206, ['Content-Range' => 'bytes 2-3/16'])
                : Http::response(['size' => '16']),
        ]);
        $storage = app(CloudAssetStorageService::class);
        $this->assertTrue($storage->existsPrivate('listing-originals/a b.jpg'));
        $this->assertSame('23', $storage->readPrivateRange('listing-originals/a b.jpg', 2, 3));
        Http::assertSent(fn (Request $request) => $request->url() === self::OBJECT &&
            ! $request->hasHeader('Range'));
        Http::assertSent(fn (Request $request) => $request->url() === self::OBJECT.'?alt=media' &&
            $request->hasHeader('Range', 'bytes=2-3'));
    }

    public static function derivativeWriteResponses(): array
    {
        return ['accepted' => [200], 'provider refusal' => [403], 'provider unavailable' => [503]];
    }

    #[DataProvider('derivativeWriteResponses')]
    public function test_streamed_derivative_preserves_provider_result_when_the_http_body_closes(int $status): void
    {
        $source = tempnam(sys_get_temp_dir(), 'aqer-gcs-derivative-');
        $this->assertNotFalse($source);
        $consumed = false;
        try {
            file_put_contents($source, 'synthetic-video-derivative');
            Http::fake([
                self::TOKEN => Http::response(['access_token' => 'synthetic-token', 'expires_in' => 600]),
                'https://storage.googleapis.com/upload/storage/v1/b/aqer-test/o?*' => function (Request $request) use ($source, $status, &$consumed) {
                    $body = $request->toPsrRequest()->getBody();
                    $this->assertSame($source, $body->getMetadata('uri'));
                    $this->assertSame('synthetic', $body->read(9));
                    $this->assertTrue($request->hasHeader('Content-Type', 'video/mp4'));
                    $this->assertStringEndsWith('ifGenerationMatch=0', $request->url());
                    $body->close();
                    $consumed = true;

                    return Http::response([], $status);
                },
            ]);

            if ($status !== 200) {
                $this->expectException(RuntimeException::class);
                $this->expectExceptionMessage('Private media upload failed. HTTP '.$status.'.');
            }
            app(CloudAssetStorageService::class)->writePrivateFromFile(
                'listing-video-display/9/economy.mp4', $source, 'video/mp4',
            );
        } finally {
            unlink($source);
            $this->assertTrue($consumed);
        }
    }

    public function test_invalid_permission_is_distinguished_from_an_absent_object(): void
    {
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'synthetic-token', 'expires_in' => 600]),
            'https://storage.googleapis.com/*' => Http::response('', 403),
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 403');
        app(CloudAssetStorageService::class)->responsePrivateIfExists('listing-originals/a b.jpg');
    }
}
