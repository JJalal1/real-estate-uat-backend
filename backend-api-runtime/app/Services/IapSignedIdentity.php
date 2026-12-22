<?php
namespace App\Services;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class IapSignedIdentity
{
    private const KEYS='https://www.gstatic.com/iap/verify/public_key-jwk';
    public function subject(?string $assertion): string
    {
        $audience=(string)config('infrastructure.iap_audience');
        abort_unless(preg_match('#^/projects/[0-9]+/global/backendServices/[0-9]+$#D',$audience)===1,503,'إثبات هوية الإدارة غير مهيأ.');
        abort_unless(is_string($assertion) && strlen($assertion)<16384,401);
        try {
            $keys=Cache::remember('aqari.infrastructure.iap-jwks',now()->addHour(),function (): array {
                $response=Http::withoutRedirecting()->connectTimeout(2)->timeout(5)->get(self::KEYS)->throw();
                $data=$response->json();
                if (!is_array($data) || !is_array($data['keys']??null)) throw new \RuntimeException('Invalid public key response.');
                return $data;
            });
            $header=new \stdClass;
            $claims=JWT::decode($assertion,JWK::parseKeySet($keys,'ES256'),$header);
            abort_unless(($header->alg??null)==='ES256' && !empty($header->kid) && ($claims->iss??null)==='https://cloud.google.com/iap'
                && is_string($claims->aud??null) && hash_equals($audience,$claims->aud)
                && is_string($claims->sub??null) && preg_match('/^accounts\.google\.com:[0-9]{5,64}$/D',$claims->sub)
                && is_int($claims->iat??null) && is_int($claims->exp??null)
                && $claims->iat<=time()+30 && $claims->exp>time() && $claims->exp-$claims->iat<=660,401);
            return $claims->sub;
        } catch (\Throwable) {
            // Never log the assertion, unsigned identity headers or key response.
            abort(401,'لم يثبت دخول هوية Google المعتمدة.');
        }
    }
}
