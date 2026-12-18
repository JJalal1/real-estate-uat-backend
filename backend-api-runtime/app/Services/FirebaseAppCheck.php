<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class FirebaseAppCheck
{
    private const JWKS = 'https://firebaseappcheck.googleapis.com/v1/jwks';
    private const CACHE = 'aqer:firebase-app-check:jwks';

    public function assess(?string $jwt): string
    {
        if ($jwt === null || $jwt === '') return 'missing';
        if (strlen($jwt)>8192 || !preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/D',$jwt,$parts)) return 'invalid';

        try {
            $header=json_decode($this->decode($parts[1]),true,8,JSON_THROW_ON_ERROR);
            $claims=json_decode($this->decode($parts[2]),true,8,JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return 'invalid';
        }
        $kid=$header['kid'] ?? null;
        if (($header['alg'] ?? null)!=='RS256' || ($header['typ'] ?? null)!=='JWT'
            || !is_string($kid) || !preg_match('/^[A-Za-z0-9_\-]{1,128}$/D',$kid)
            || !is_array($claims) || !$this->allowedClaims($claims)) return 'invalid';

        try {
            $keys=Cache::remember(self::CACHE,3600,fn ()=>$this->keys());
            $key=collect($keys)->firstWhere('kid',$kid);
            if (!$key && Cache::add(self::CACHE.':rotation',true,120)) {
                $keys=$this->keys();
                Cache::put(self::CACHE,$keys,3600);
                $key=collect($keys)->firstWhere('kid',$kid);
            }
            if (!$key || ($key['kty'] ?? '')!=='RSA' || ($key['alg'] ?? 'RS256')!=='RS256') return 'invalid';
            $pem=$this->pem($this->decode($key['n'] ?? ''),$this->decode($key['e'] ?? ''));
            return $pem && openssl_verify($parts[1].'.'.$parts[2],$this->decode($parts[3]),$pem,OPENSSL_ALGO_SHA256)===1
                ? 'valid' : 'invalid';
        } catch (\Throwable) {
            // The provider or keys may be temporarily unavailable. Never log
            // attestation headers, device identities or verification payloads.
            return 'unavailable';
        }
    }

    private function allowedClaims(array $claims): bool
    {
        $project=(string)config('firebase_app_check.project_number');
        $allowed=array_filter(array_map('trim',explode(',',(string)config('firebase_app_check.app_ids'))));
        $now=now()->timestamp;
        return preg_match('/^[0-9]{6,20}$/D',$project)
            && ($claims['iss'] ?? null)==='https://firebaseappcheck.googleapis.com/'.$project
            && is_array($claims['aud'] ?? null) && in_array('projects/'.$project,$claims['aud'],true)
            && is_string($claims['sub'] ?? null) && in_array($claims['sub'],$allowed,true)
            && is_int($claims['exp'] ?? null) && $claims['exp']>$now
            && is_int($claims['iat'] ?? null) && $claims['iat']<=$now+60 && $claims['iat']<$claims['exp']
            && (!array_key_exists('nbf',$claims) || (is_int($claims['nbf']) && $claims['nbf']<=$now));
    }

    private function keys(): array
    {
        $response=Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(4)->get(self::JWKS);
        $keys=$response->json('keys');
        if (!$response->successful() || !is_array($keys) || $keys===[] || count($keys)>16) {
            throw new \RuntimeException('Firebase App Check keys unavailable.');
        }
        return $keys;
    }

    private function decode(string $value): string
    {
        return base64_decode(strtr($value,'-_','+/'),true) ?: '';
    }

    /** Convert the RSA modulus and exponent in an HTTPS JWK to a public PEM. */
    private function pem(string $modulus, string $exponent): ?string
    {
        if (strlen($modulus)<256 || strlen($modulus)>512 || $exponent==='') return null;
        $integer=fn (string $value)=>$this->der(2,(ord($value[0])&0x80 ? "\0" : '').$value);
        $rsa=$this->der(48,$integer($modulus).$integer($exponent));
        $key=$this->der(48,hex2bin('300d06092a864886f70d0101010500').$this->der(3,"\0".$rsa));
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($key),64,"\n")."-----END PUBLIC KEY-----\n";
    }

    private function der(int $tag,string $value): string
    {
        $length=strlen($value);
        return chr($tag).($length<128 ? chr($length) : "\x82".pack('n',$length)).$value;
    }
}
