<?php
namespace Tests\Feature;

use App\Http\Middleware\PublicWebsiteEntry;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PublicWebsiteEntryTest extends TestCase
{
    public function test_public_entry_preserves_ordinary_auth_and_public_routes(): void
    {
        config(['web_session.public_entry'=>true]);
        foreach (['/','/api/properties','/api/auth/me','/api/auth/email/start','/api/auth/web-session','/api/admin/infrastructure','/legal/privacy','/l/properties/7'] as $path) {
            $response=(new PublicWebsiteEntry)->handle(Request::create($path),fn()=>response('downstream authorization'));
            $this->assertSame('downstream authorization',$response->getContent());
        }
    }
    public function test_task_receivers_and_beta_password_are_not_public(): void
    {
        config(['web_session.public_entry'=>true]);
        foreach (['/api/internal/cloud-events','/api/internal','/api/auth/beta-password','/api/auth/beta-password/anything'] as $path) {
            try {(new PublicWebsiteEntry)->handle(Request::create($path),fn()=>response('must not reach'));$this->fail('Private route accepted');}
            catch (HttpException $e) {$this->assertSame(404,$e->getStatusCode());}
        }
    }
    public function test_private_and_worker_profiles_are_unchanged_by_default(): void
    {
        config(['web_session.public_entry'=>false]);
        $this->assertSame(200,(new PublicWebsiteEntry)->handle(Request::create('/api/internal/cloud-events'),fn()=>response('worker'))->getStatusCode());
    }
}
