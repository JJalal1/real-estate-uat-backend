<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\UserPushDevice;
use App\Services\FcmPushSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PushDeviceController extends Controller
{
    public function config(Request $request): JsonResponse
    {
        $web=app(FcmPushSender::class)->webConfiguration($request->header('Origin') ?: $request->getSchemeAndHttpHost());
        return response()->json(['data'=>['web'=>$web]])->header('Cache-Control','private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless((bool) config('background.registration', false), 409, 'Push notifications are not enabled.');

        $v=$request->validate([
            'platform'=>['required','string','in:android,ios,web'],
            'token'=>['required','string','min:20','max:4096'],
            'installation_id'=>['required','string','min:16','max:200'],
            'protocol_version'=>['sometimes','integer','in:1,2'],
            'app_build'=>['nullable','integer','min:1','max:2147483647'],
        ]);
        abort_if($v['platform'] === 'ios' && ! app(FcmPushSender::class)->supportsIos(), 409, 'iOS push notifications are not enabled.');

        $sessionId=$request->attributes->get('stage6_api_token_id');
        if ($v['platform']==='web') {
            $origin=$request->header('Origin') ?: $request->getSchemeAndHttpHost();
            abort_unless($sessionId && (int)($v['protocol_version'] ?? 1) === 2
                && app(FcmPushSender::class)->webConfiguration($origin),409,'Web push is not enabled for this origin.');
        }
        $user=$request->user();
        $token=trim((string)$v['token']);
        $tokenHash=hash('sha256',$token);
        $installationHash=hash('sha256',trim((string)$v['installation_id']));

        $device=DB::transaction(function () use ($user,$v,$token,$tokenHash,$installationHash,$sessionId) {
            if ($sessionId) {
                // Lock the authenticated session until the FK binding is saved.
                abort_unless(ApiToken::query()->whereKey($sessionId)->where('user_id',$user->id)
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at','>',now()))
                    ->sharedLock()->first(),401);
            }
            if (DB::getDriverName()==='pgsql') {
                $keys=['installation:'.$v['platform'].':'.$installationHash,'token:'.$tokenHash];
                sort($keys);
                foreach ($keys as $key) DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['aqer:push:'.$key]);
            }
            UserPushDevice::query()->where(function ($query) use ($v,$tokenHash,$installationHash): void {
                $query->where('token_hash',$tokenHash)
                    ->orWhere(fn ($same) => $same->where('platform',$v['platform'])->where('installation_hash',$installationHash));
            })->where(fn ($other) => $other->where('user_id','<>',$user->id)
                ->orWhere('installation_hash','<>',$installationHash))->delete();

            return UserPushDevice::query()->updateOrCreate(
                [
                    'user_id'=>$user->id,
                    'installation_hash'=>$installationHash,
                ],
                [
                    'platform'=>$v['platform'],
                    'token'=>$token,
                    'token_hash'=>$tokenHash,
                    'app_build'=>$v['app_build'] ?? null,
                    'protocol_version'=>(int)($v['protocol_version'] ?? 1),
                    'api_token_id'=>$sessionId,
                    'last_seen_at'=>now(),
                    'disabled_at'=>null,
                ],
            );
        });

        return response()->json([
            'data'=>[
                'registered'=>true,
                'user_id'=>(int)$user->id,
                'device_id'=>$device->id,
                'push_enabled'=>true,
            ],
        ]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $v=$request->validate([
            'installation_id'=>['required','string','min:16','max:200'],
        ]);
        $hash=hash('sha256',trim((string)$v['installation_id']));
        $session=$request->attributes->get('stage6_api_token_id');
        $deleted=UserPushDevice::query()->where('user_id',$request->user()->id)->where('installation_hash',$hash)
            ->when($session,fn ($query) => $query->where(fn ($binding) => $binding
                ->whereNull('api_token_id')->orWhere('api_token_id',$session)))
            ->delete();

        return response()->json(['data'=>['removed'=>$deleted>0]]);
    }
}
