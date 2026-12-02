<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleCloudObjectStorage
{
    private const API = 'https://storage.googleapis.com';
    private const METADATA_TOKEN = 'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/token';

    private ?string $accessToken = null;
    private int $expiresAt = 0;

    public function request(): PendingRequest
    {
        return Http::withToken($this->token())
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

    private function bucketPath(): string
    {
        $bucket = (string) config('services.google_cloud_storage.bucket');
        if (! preg_match('/^[a-z0-9][a-z0-9._-]{1,220}[a-z0-9]$/D', $bucket)) {
            throw new RuntimeException('GCS_BUCKET must be a valid Cloud Storage bucket name.');
        }

        return '/b/'.rawurlencode($bucket).'/o';
    }

    private function token(): string
    {
        if ($this->accessToken !== null && $this->expiresAt > time() + 30) {
            return $this->accessToken;
        }

        $response = Http::withHeaders(['Metadata-Flavor' => 'Google'])
            ->withoutRedirecting()
            ->connectTimeout(2)
            ->timeout(4)
            ->get(self::METADATA_TOKEN);

        $token = $response->json('access_token');
        $expiresIn = (int) $response->json('expires_in');
        if (! $response->successful() || ! is_string($token) || trim($token) === '' || $expiresIn <= 0) {
            throw new RuntimeException('Cloud Run service account access token is unavailable.');
        }

        $this->expiresAt = time() + $expiresIn;
        return $this->accessToken = $token;
    }
}
