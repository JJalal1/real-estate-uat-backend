<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleCloudObjectStorage
{
    private const API = 'https://storage.googleapis.com';
    public function __construct(private readonly GoogleCloudServiceAccount $account) {}

    public function request(): PendingRequest
    {
        return Http::withToken($this->account->token())
            ->withoutRedirecting()
            ->connectTimeout((int) config('services.supabase_storage.connect_timeout', 15))
            ->timeout((int) config('services.supabase_storage.timeout', 90));
    }

    public function objectUrl(string $path, bool $download = false): string
    {
        return self::API.'/storage/v1'.$this->bucketPath().'/'.rawurlencode($path)
            .($download ? '?alt=media' : '');
    }

    public function uploadUrl(string $path, bool $replace): string
    {
        $query = ['uploadType' => 'media', 'name' => $path];
        if (! $replace) {
            $query['ifGenerationMatch'] = 0;
        }

        return self::API.'/upload/storage/v1'.$this->bucketPath().'?'
            .http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    public function beginResumable(string $path, int $size, string $mime, ?string $origin): string
    {
        $headers=['X-Upload-Content-Type'=>$mime,'X-Upload-Content-Length'=>(string) $size];
        if ($origin) $headers['Origin']=$origin;
        $query=http_build_query(['uploadType'=>'resumable','ifGenerationMatch'=>0]);
        try {
            $response=$this->request()->withHeaders($headers)->timeout(8)
                ->post(self::API.'/upload/storage/v1'.$this->bucketPath().'?'.$query,
                    ['name'=>$path,'contentType'=>$mime,'cacheControl'=>'private, no-store']);
            $session=$response->header('Location');
            if ($response->successful() && $this->validSession($session)) return $session;
        } catch (\Throwable) {
            // Never include the provider's request or Location header in an exception.
        }
        throw new RuntimeException('The resumable upload session is unavailable.');
    }

    private function validSession(?string $uri): bool
    {
        return is_string($uri) && strlen($uri) <= 2048
            && str_starts_with($uri,self::API.'/upload/storage/v1'.$this->bucketPath().'?')
            && preg_match('/(?:\?|&)upload_id=[A-Za-z0-9_-]+(?:&|$)/D',$uri)
            && !preg_match('/[\s#]/',$uri);
    }

    public function resumableOffset(string $session, int $size): int
    {
        if (!$this->validSession($session)) throw new RuntimeException('Invalid resumable upload session.');
        try {
            $response=Http::withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->withHeaders(['Content-Range'=>'bytes */'.$size])
                ->withBody('', 'application/octet-stream')->put($session);
            if ($response->successful()) return $size;
            if (in_array($response->status(),[404,410],true)) return $size; // Reconcile using object metadata.
            if ($response->status() === 308) {
                $range=$response->header('Range');
                if (!$range) return 0;
                if (preg_match('/^bytes=0-([0-9]{1,12})$/D',$range,$matches) && (int)$matches[1] < $size) {
                    return (int)$matches[1]+1;
                }
            }
        } catch (\Throwable) {
            // Session URI carries write access and must not reach Laravel logs.
        }
        throw new RuntimeException('Resumable offset could not be confirmed.');
    }

    public function abortResumable(string $session): void
    {
        if (!$this->validSession($session)) throw new RuntimeException('Invalid resumable upload session.');
        try {
            $response=Http::withoutRedirecting()->connectTimeout(2)->timeout(5)->delete($session);
            if ($response->successful() || in_array($response->status(),[404,410,499],true)) return;
        } catch (\Throwable) {
            // A session URL can authorize uploads. Keep it out of exception reports.
        }
        throw new RuntimeException('Resumable upload cancellation could not be confirmed.');
    }

    public function stagingMetadata(string $path): ?array
    {
        try {
            $response=$this->request()->timeout(8)->get($this->objectUrl($path),[
                'fields'=>'name,generation,size,contentType',
            ]);
            if ($response->status() === 404) return null;
            if ($response->successful() && $response->json('name') === $path
                && preg_match('/^[1-9][0-9]{0,30}$/D',(string)$response->json('generation'))
                && preg_match('/^[0-9]{1,12}$/D',(string)$response->json('size'))) {
                return ['generation'=>(string)$response->json('generation'),'size'=>(int)$response->json('size'),
                    'mime'=>(string)$response->json('contentType')];
            }
        } catch (\Throwable) {
        }
        throw new RuntimeException('Temporary image metadata is unavailable.');
    }

    public function stagingBytes(string $path, string $generation, int $size): string
    {
        try {
            $response=$this->request()->timeout(15)->get($this->objectUrl($path),[
                'alt'=>'media','ifGenerationMatch'=>$generation,
            ]);
            if ($response->successful() && strlen($response->body()) === $size) return $response->body();
        } catch (\Throwable) {
        }
        throw new RuntimeException('Temporary image data is unavailable.');
    }

    public function downloadStaging(string $path, string $generation, int $size, string $target): void
    {
        try {
            $response = $this->request()->timeout(100)->withOptions([
                'sink'=>$target,
                'on_headers'=>static function (\Psr\Http\Message\ResponseInterface $response) use ($size): void {
                    if ($response->getStatusCode() !== 200 || (string) $size !== $response->getHeaderLine('Content-Length')) {
                        throw new RuntimeException('Invalid private media response.');
                    }
                },
            ])->get($this->objectUrl($path), ['alt'=>'media', 'ifGenerationMatch'=>$generation]);
            clearstatcache(true, $target);
            if ($response->successful() && is_file($target) && filesize($target) === $size) return;
        } catch (\Throwable) {
        }
        throw new RuntimeException('Temporary video download could not be verified.');
    }

    public function deleteStaging(string $path, string $generation): void
    {
        try {
            $response=$this->request()->timeout(8)->delete($this->objectUrl($path).'?ifGenerationMatch='.rawurlencode($generation));
            if ($response->successful() || $response->status() === 404) return;
        } catch (\Throwable) {
        }
        throw new RuntimeException('Temporary image cleanup could not be confirmed.');
    }

    private function bucketPath(): string
    {
        $bucket = (string) config('services.google_cloud_storage.bucket');
        if (! preg_match('/^[a-z0-9][a-z0-9._-]{1,220}[a-z0-9]$/D', $bucket)) {
            throw new RuntimeException('GCS_BUCKET must be a valid Cloud Storage bucket name.');
        }

        return '/b/'.rawurlencode($bucket).'/o';
    }

}
