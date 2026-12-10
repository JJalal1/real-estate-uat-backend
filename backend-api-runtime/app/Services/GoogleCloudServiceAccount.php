<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleCloudServiceAccount
{
    private const TOKEN_URL = 'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/token';

    private ?string $token = null;
    private int $expiresAt = 0;

    public function token(): string
    {
        if ($this->token !== null && $this->expiresAt > time() + 30) return $this->token;
        try {
            $response = Http::withHeaders(['Metadata-Flavor'=>'Google'])->withoutRedirecting()
                ->connectTimeout(2)->timeout(4)->get(self::TOKEN_URL);
        } catch (\Throwable) {
            throw new RuntimeException('Cloud Run service account access token is unavailable.');
        }
        $token = $response->json('access_token');
        $ttl = (int) $response->json('expires_in');
        if (!$response->successful() || !is_string($token) || trim($token)==='' || $ttl <= 0) {
            throw new RuntimeException('Cloud Run service account access token is unavailable.');
        }
        $this->expiresAt = time() + $ttl;
        return $this->token = $token;
    }
}
