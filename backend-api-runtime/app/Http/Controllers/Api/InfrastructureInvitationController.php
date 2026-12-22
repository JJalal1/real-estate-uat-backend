<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\IapSignedIdentity;
use App\Services\InfrastructureInvitations;
use App\Services\WebSessionService;
use Illuminate\Http\Request;

final class InfrastructureInvitationController extends Controller
{
    public function accept(Request $request, WebSessionService $web, IapSignedIdentity $identity, InfrastructureInvitations $invitations)
    {
        abort_unless(config('infrastructure.enabled'),404);
        $web->requireEnabled(); $web->requireTrustedRequest($request,true);
        $data=$request->validate(['id'=>['required','uuid'],'secret'=>['required','regex:/^[a-f0-9]{64}$/D']]);
        $subject=$identity->subject($request->header('X-Goog-IAP-JWT-Assertion'));
        $result=$invitations->consume($data['id'],$data['secret'],$subject,$request);
        if (isset($result['error'])) return response()->json(['code'=>$result['code'],'message'=>'تعذر قبول الدعوة الإدارية.'], $result['error'], ['Cache-Control'=>'private, no-store']);
        // No bearer or secret is returned. The account keeps its real channel
        // verification state; the dedicated token can only read this console.
        $web->retirePreviousCookie($request,$result['token']->id);
        return response()->json(['data'=>['scope'=>'infrastructure.read','expires_at'=>$result['token']->expires_at->toIso8601String()]],200,['Cache-Control'=>'private, no-store','Pragma'=>'no-cache'])
            ->withCookie($web->cookie($result['plain'],$result['token']));
    }
}
