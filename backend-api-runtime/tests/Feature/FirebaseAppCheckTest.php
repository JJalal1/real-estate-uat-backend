<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FirebaseAppCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_rollout_observes_legacy_clients_and_requires_a_valid_bound_jwt_only_at_the_opt_in_probe(): void
    {
        $app='1:123456789012:android:abc123';
        config(['firebase_app_check.mode'=>'observe','firebase_app_check.project_number'=>'123456789012','firebase_app_check.app_ids'=>$app]);
        $key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
        $rsa=openssl_pkey_get_details($key)['rsa'];
        Http::preventStrayRequests();
        Http::fake(['https://firebaseappcheck.googleapis.com/v1/jwks'=>Http::response(['keys'=>[[
            'kid'=>'fixture','alg'=>'RS256','kty'=>'RSA','n'=>$this->encode($rsa['n']),'e'=>$this->encode($rsa['e']),
        ]]])]);
        $user=User::factory()->create(['account_status'=>'active','phone_verified_at'=>now(),'profile_completed_at'=>now()]);
        $raw='fixture-app-check-token';
        $user->apiTokens()->create(['name'=>'test','token_hash'=>hash('sha256',$raw),'token_prefix'=>substr($raw,0,12),'expires_at'=>now()->addHour()]);
        $auth=['Authorization'=>'Bearer '.$raw];
        $path='/api/app-check/verify';
        $this->postJson($path,[],$auth)->assertOk()->assertJsonPath('data.app_check','missing');
        config(['firebase_app_check.mode'=>'require_proof']);
        $this->postJson($path,[],$auth)->assertForbidden();
        $claims=['iss'=>'https://firebaseappcheck.googleapis.com/123456789012','aud'=>['projects/123456789012'],
            'sub'=>$app,'exp'=>now()->addMinutes(10)->timestamp,'iat'=>now()->timestamp];
        $sign=function (array $claims) use ($key): string {
            $signed=$this->encode(json_encode(['alg'=>'RS256','typ'=>'JWT','kid'=>'fixture'])).'.'.$this->encode(json_encode($claims));
            openssl_sign($signed,$signature,$key,OPENSSL_ALGO_SHA256);
            return $signed.'.'.$this->encode($signature);
        };
        $jwt=$sign($claims);
        $this->postJson($path,[],['X-Firebase-AppCheck'=>$jwt])->assertUnauthorized();
        $this->postJson($path,[],$auth+['X-Firebase-AppCheck'=>$jwt])->assertOk()->assertJsonPath('data.app_check','valid');
        foreach (['sub'=>'unknown','aud'=>['projects/wrong'],'exp'=>now()->subMinute()->timestamp] as $k=>$value) {
            $this->postJson($path,[],$auth+['X-Firebase-AppCheck'=>$sign(array_replace($claims,[$k=>$value]))])->assertForbidden();
        }
        $this->getJson('/api/notifications',$auth)->assertOk();
        Http::assertSentCount(1);
    }

    private function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes),'+/','-_'),'=');
    }
}
