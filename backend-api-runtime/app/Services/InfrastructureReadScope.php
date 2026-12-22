<?php
namespace App\Services;

use App\Models\ApiToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InfrastructureReadScope
{
    public const TOKEN_NAME='web-infrastructure-read';
    public const ATTRIBUTE='aqari_infrastructure_read_only';

    public function enforce(Request $request, ApiToken $token): void
    {
        if ($token->name !== self::TOKEN_NAME) return;
        $session=DB::table('infrastructure_read_sessions')->where('api_token_id',$token->id)->where('expires_at','>',now())->first();
        abort_unless(config('infrastructure.enabled') && $session,401,'انتهت جلسة القراءة الإدارية.');
        $read=in_array($request->method(),['GET','HEAD'],true) &&
            ($request->is('api/admin/infrastructure','api/admin/infrastructure/*') || $request->is('api/auth/me'));
        $logout=$request->isMethod('POST') && $request->is('api/auth/logout');
        abort_unless($read || $logout,403,'هذه الجلسة مخصصة لقراءة الخدمات والتكاليف فقط.');
        $request->attributes->set(self::ATTRIBUTE,true);
    }
}
