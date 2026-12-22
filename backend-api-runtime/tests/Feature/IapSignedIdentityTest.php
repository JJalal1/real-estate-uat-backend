<?php
namespace Tests\Feature;

use App\Services\IapSignedIdentity;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class IapSignedIdentityTest extends TestCase
{
    private string $key='';
    protected function setUp(): void
    {
        parent::setUp();Http::preventStrayRequests();config(['cache.default'=>'array','infrastructure.iap_audience'=>'/projects/123456789/global/backendServices/987654321']);
        $resource=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);
        openssl_pkey_export($resource,$this->key);$details=openssl_pkey_get_details($resource);
        Cache::put('aqari.infrastructure.iap-jwks',['keys'=>[['kty'=>'EC','crv'=>'P-256','kid'=>'synthetic-iap','alg'=>'ES256',
            'x'=>JWT::urlsafeB64Encode($details['ec']['x']),'y'=>JWT::urlsafeB64Encode($details['ec']['y'])]]],3600);
    }
    private function signed(array $changes=[]): string
    {
        return JWT::encode(array_merge(['iss'=>'https://cloud.google.com/iap','aud'=>'/projects/123456789/global/backendServices/987654321',
            'sub'=>'accounts.google.com:1234567890123','iat'=>time()-1,'exp'=>time()+300],$changes),$this->key,'ES256','synthetic-iap');
    }
    public function test_current_signed_iap_proof_returns_stable_google_subject(): void
    {
        $this->assertSame('accounts.google.com:1234567890123',app(IapSignedIdentity::class)->subject($this->signed()));Http::assertNothingSent();
    }
    public function test_wrong_resource_audience_and_issuer_are_rejected(): void
    {
        foreach([['aud'=>'unrelated-backend'],['iss'=>'https://accounts.google.com']] as $change){
            try{app(IapSignedIdentity::class)->subject($this->signed($change));$this->fail('Wrong claims accepted.');}catch(HttpException $e){$this->assertSame(401,$e->getStatusCode());}
        }
    }
    public function test_expired_and_excessively_long_lived_proofs_are_rejected(): void
    {
        foreach([['iat'=>time()-600,'exp'=>time()-1],['iat'=>time()-1,'exp'=>time()+3600]] as $change){
            try{app(IapSignedIdentity::class)->subject($this->signed($change));$this->fail('Invalid lifetime accepted.');}catch(HttpException $e){$this->assertSame(401,$e->getStatusCode());}
        }
    }
    public function test_disabled_audience_cannot_fall_back_to_unsigned_identity(): void
    {
        config(['infrastructure.iap_audience'=>'']);$this->expectException(HttpException::class);app(IapSignedIdentity::class)->subject($this->signed());
    }
}
