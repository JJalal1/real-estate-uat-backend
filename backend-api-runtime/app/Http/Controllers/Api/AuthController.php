<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\SerializesSessionUser;
use App\Models\User;
use App\Models\SupportModerationAction;
use App\Models\VerificationChallenge;
use App\Services\AccessControlService;
use App\Services\ApiTokenService;
use App\Services\AuditLogService;
use App\Services\LegacyOwnershipService;
use App\Services\RegistrationTerms;
use App\Services\TemporaryAccountSuspension;
use App\Services\VerificationCodeService;
use App\Services\WhatsAppVerificationSender;
use App\Services\EmailVerificationSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    use SerializesSessionUser;

    public function __construct(
        private readonly ApiTokenService $tokens,
        private readonly VerificationCodeService $verification,
        private readonly LegacyOwnershipService $legacyOwnership,
        private readonly AccessControlService $access,
        private readonly AuditLogService $audit,
        private readonly WhatsAppVerificationSender $whatsapp,
        private readonly EmailVerificationSender $emailSender,
        private readonly RegistrationTerms $registrationTerms,
    ) {}

    public function registrationTerms(Request $request): JsonResponse
    {
        $language = $request->query('locale') === 'en' ? 'en' : 'ar';

        return response()->json(['data' => $this->registrationTerms->current($language)])->header('Cache-Control', 'no-store');
    }

    public function register(Request $request): JsonResponse
    {
        // Legacy email/password registration remains available only to the local/test
        // regression harness. Current account creation uses the unified WhatsApp flow;
        // publishing identity is selected later through account verification.
        abort_unless(app()->environment('local', 'testing'), 410, 'Legacy registration is retired. Use WhatsApp registration.');
        $registration = $this->registrationTerms->requireDecision($request);
        $this->normalizeIdentityInput($request);
        $v = $request->validate([
            'name'=>['required','string','min:2','max:120'],
            'email'=>['required','email','max:190','unique:users,email'],
            'phone'=>['required','string','max:32','regex:/^\+?[0-9]{7,20}$/','unique:users,phone'],
            'password'=>['required','string','min:8','max:128','confirmed'],
            'legacy_owner_key'=>['nullable','string','min:32','max:96'],
        ]);
        $v=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard($request,'public_name',$v,newType:'user');
        $email = Str::lower(trim((string)$v['email']));
        $phone = $this->normalizePhone((string)$v['phone']);

        $result = DB::transaction(function () use ($request,$v,$email,$phone,$registration) {
            $user = User::query()->create([
                'name'=>trim((string)$v['name']),
                'email'=>$email,
                'phone'=>$phone,
                'password'=>Hash::make((string)$v['password']),
                'account_type'=>User::ACCOUNT_TYPE_REGULAR,
                'identity_policy_version'=>1,
                'broker_verification_status'=>User::BROKER_VERIFICATION_NOT_REQUIRED,
                'account_status'=>User::STATUS_PENDING_VERIFICATION,
            ]);
            $this->access->ensureRegisteredUser($user);
            $this->registrationTerms->record($user, $registration);
            $claimed = $user->paymentOnlyRestriction() ? 0 : $this->legacyOwnership->claim($user,$v['legacy_owner_key'] ?? null);
            $token = $this->tokens->issue($user,$request);
            $this->audit->record($user,'auth.registered',$user,['legacy_listings_claimed'=>$claimed],$request,$user->id);
            return compact('user','claimed','token');
        });

        return response()->json([
            'message'=>'Account created. Verify the phone number to activate listing actions.',
            'data'=>[
                'user'=>$this->userData($result['user']->fresh(['roles','permissionOverrides.permission'])),
                'token'=>$result['token']['plain_text_token'],
                'token_expires_at'=>$result['token']['expires_at'],
                'legacy_listings_claimed'=>$result['claimed'],
            ],
        ],201);
    }

    public function startWhatsApp(Request $request): JsonResponse
    {
        $this->normalizeIdentityInput($request);
        $v = $request->validate([
            'intent'=>['required',Rule::in(['continue','register','login'])],
            'account_type'=>['nullable',Rule::in([User::ACCOUNT_TYPE_REGULAR,User::ACCOUNT_TYPE_BROKER])],
            'name'=>['nullable','string','max:120'],
            'phone'=>['required','string','max:32','regex:/^\+?[0-9]{7,20}$/'],
        ]);
        $v=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard($request,'public_name',$v,newType:'user');
        $intent=(string)$v['intent'];
        if ($intent === 'continue' && !empty($v['name'])) $this->validateUnifiedFullName(trim($v['name']));
        $phone=$this->normalizePhone((string)$v['phone']);
        $accountType=(string)($v['account_type'] ?? User::ACCOUNT_TYPE_REGULAR);
        $createdNow=false;
        $user=User::query()->where('phone',$phone)->first();
        if ($user && !$this->canAuthenticateByPhone($user)) {
            throw ValidationException::withMessages(['phone'=>['أكّد رقم واتساب من الملف الشخصي بعد الدخول بالبريد.']]);
        }

        if($intent==='continue'){
            if(!$user){
                $this->registrationTerms->requireDecision($request);
                $createdNow=true;
                $user=DB::transaction(function()use($phone){
                    $user=User::query()->create([
                        'name'=>'مستخدم جديد',
                        'email'=>$this->phoneOnlyPlaceholderEmail($phone),
                        'phone'=>$phone,
                        'password'=>Hash::make(Str::random(64)),
                        'account_type'=>User::ACCOUNT_TYPE_REGULAR,
                        'identity_policy_version'=>2,
                        'account_status'=>User::STATUS_PENDING_VERIFICATION,
                        'broker_verification_status'=>User::BROKER_VERIFICATION_NOT_REQUIRED,
                        'profile_completed_at'=>null,
                    ]);
                    $this->access->ensureRegisteredUser($user);
                    return $user;
                });
            }
        }elseif($intent==='register'){
            $name=trim((string)($v['name']??''));
            $this->validateFullName($name,$accountType);
            if($user){
                if($user->account_type!==$accountType){
                    throw ValidationException::withMessages(['account_type'=>['رقم واتساب مسجل بنوع حساب مختلف.']]);
                }
                if($user->phone_verified_at!==null){
                    throw ValidationException::withMessages(['phone'=>['هذا الرقم مسجل مسبقاً. اختر تسجيل الدخول.']]);
                }
                if ($this->awaitsFirstIdentityProof($user)) $this->registrationTerms->requireDecision($request);
                $user->forceFill(['name'=>$name,'identity_policy_version'=>1,'profile_completed_at'=>now()])->save();
            }else{
                $this->registrationTerms->requireDecision($request);
                $user=DB::transaction(function()use($name,$phone,$accountType,&$createdNow){
                    $createdNow=true;
                    $user=User::query()->create([
                        'name'=>$name,
                        'email'=>$this->phoneOnlyPlaceholderEmail($phone),
                        'phone'=>$phone,
                        'password'=>Hash::make(Str::random(64)),
                        'account_type'=>$accountType,
                        'identity_policy_version'=>1,
                        'account_status'=>User::STATUS_PENDING_VERIFICATION,
                        'broker_verification_status'=>$accountType===User::ACCOUNT_TYPE_BROKER
                            ? User::BROKER_VERIFICATION_NOT_SUBMITTED
                            : User::BROKER_VERIFICATION_NOT_REQUIRED,
                        'profile_completed_at'=>now(),
                    ]);
                    $this->access->ensureRegisteredUser($user);
                    return $user;
                });
            }
        }else{
            if(!$user){
                throw ValidationException::withMessages(['phone'=>['لا يوجد حساب بهذا الرقم. أنشئ حساباً جديداً أولاً.']]);
            }
            if(array_key_exists('account_type',$v) && $user->account_type!==$accountType){
                throw ValidationException::withMessages(['account_type'=>['نوع الحساب لا يطابق الحساب المسجل لهذا الرقم.']]);
            }
        }

        if($user->account_status===User::STATUS_SUSPENDED){
            return response()->json(['message'=>'This account is suspended.','code'=>'ACCOUNT_SUSPENDED'],403);
        }
        if($user->account_status===User::STATUS_BANNED){
            return response()->json(['message'=>'This account is banned.','code'=>'ACCOUNT_BANNED'],403);
        }

        if ($this->awaitsFirstIdentityProof($user)) $this->registrationTerms->requireDecision($request);

        try{
            $created=$this->verification->create($user,VerificationChallenge::PURPOSE_PHONE,$phone);
            $this->whatsapp->sendCode($phone,(string)$created['code']);
        }catch(\Throwable $e){
            if($createdNow){
                try{$user->delete();}catch(\Throwable){}
            }
            throw $e;
        }
        $this->audit->record($user,'auth.whatsapp_code_requested',$user,[
            'intent'=>$intent,
            'unified_login'=>$intent==='continue',
        ],$request,$user->id);

        return response()->json([
            'message'=>'Verification code sent by WhatsApp.',
            'data'=>[
                'phone'=>$phone,
                'intent'=>$intent,
                'account_type'=>$user->account_type,
                'is_new_account'=>$createdNow,
                'expires_in_minutes'=>VerificationCodeService::EXPIRES_MINUTES,
                'debug_code'=>$created['debug_code'],
            ],
        ]);
    }

    public function verifyWhatsApp(Request $request): JsonResponse
    {
        $this->normalizeIdentityInput($request);
        $v=$request->validate([
            'phone'=>['required','string','max:32','regex:/^\+?[0-9]{7,20}$/'],
            'account_type'=>['nullable',Rule::in([User::ACCOUNT_TYPE_REGULAR,User::ACCOUNT_TYPE_BROKER])],
            'code'=>['required','digits:6'],
            'name'=>['nullable','string','max:120'],
            'legacy_owner_key'=>['nullable','string','min:32','max:96'],
        ]);
        $phone=$this->normalizePhone((string)$v['phone']);
        $user=User::query()->where('phone',$phone)->first();
        if(!$user || !$this->canAuthenticateByPhone($user)
            || (array_key_exists('account_type',$v) && $user->account_type!==(string)$v['account_type'])){
            throw ValidationException::withMessages(['code'=>['رمز التحقق غير صالح أو انتهت صلاحيته.']]);
        }
        if($user->account_status===User::STATUS_SUSPENDED){
            return response()->json(['message'=>'This account is suspended.','code'=>'ACCOUNT_SUSPENDED'],403);
        }
        if($user->account_status===User::STATUS_BANNED){
            return response()->json(['message'=>'This account is banned.','code'=>'ACCOUNT_BANNED'],403);
        }

        if (!empty($v['name'])) $this->validateUnifiedFullName(trim($v['name']));
        $v=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard($request,'public_name',$v,newType:'user');
        $registration = $this->awaitsFirstIdentityProof($user) ? $this->registrationTerms->requireDecision($request) : null;
        $this->verification->verify($user,VerificationChallenge::PURPOSE_PHONE,$phone,(string)$v['code']);
        return DB::transaction(function () use ($user,$phone,$v,$request,$registration): JsonResponse {
            $user=$this->lockAvailableUser($user,phone:$phone);
            if (!$this->canAuthenticateByPhone($user)) {
                throw ValidationException::withMessages(['code'=>['رمز التحقق غير صالح أو انتهت صلاحيته.']]);
            }
            if ($this->awaitsFirstIdentityProof($user)) $this->registrationTerms->record($user, $registration);
            $this->completeLoginName($user, $v['name'] ?? null);
            $user->forceFill([
                'phone_verified_at'=>now(),
                'account_status'=>User::STATUS_ACTIVE,
                'last_login_at'=>now(),
            ])->save();
            $this->access->ensureRegisteredUser($user);
            $claimed = $user->paymentOnlyRestriction() ? 0 : $this->legacyOwnership->claim($user, $v['legacy_owner_key'] ?? null);
            $token=$this->tokens->issue($user,$request);
            $this->audit->record($user,'auth.whatsapp_verified',$user,[
                'unified_login'=>!array_key_exists('account_type',$v),
                'legacy_listings_claimed'=>$claimed,
            ],$request,$user->id);

            return response()->json(['message'=>'WhatsApp verification completed.','data'=>[
                'user'=>$this->userData($user->fresh(['roles','permissionOverrides.permission','accountVerificationProfile.documents'])),
                'token'=>$token['plain_text_token'],
                'token_expires_at'=>$token['expires_at'],
                'legacy_listings_claimed'=>$claimed,
            ]]);
        });
    }

    public function login(Request $request): JsonResponse
    {
        $v = $request->validate([
            'login'=>['required','string','max:190'],
            'password'=>['required','string','max:128'],
            'legacy_owner_key'=>['nullable','string','min:32','max:96'],
        ]);
        $login=(string)$v['login'];
        $user = $this->findByLogin($login);
        if (! $user || ! Hash::check((string)$v['password'],$user->password)) {
            $this->audit->record(null,'auth.login_failed',null,['login_fingerprint'=>$this->audit->loginFingerprint($login),'reason'=>'invalid_credentials'],$request,$user?->id);
            throw ValidationException::withMessages(['login'=>['The login details are incorrect.']]);
        }
        if ($user->account_status === User::STATUS_SUSPENDED) {
            $this->audit->record($user,'auth.login_blocked',$user,['reason'=>'suspended'],$request,$user->id);
            return response()->json(['message'=>'This account is suspended.','code'=>'ACCOUNT_SUSPENDED'],403);
        }
        if ($user->account_status === User::STATUS_BANNED) {
            $this->audit->record($user,'auth.login_blocked',$user,['reason'=>'banned'],$request,$user->id);
            return response()->json(['message'=>'This account is banned.','code'=>'ACCOUNT_BANNED'],403);
        }

        return DB::transaction(function () use ($user,$v,$request): JsonResponse {
            $user=$this->lockAvailableUser($user);
            if (!Hash::check((string)$v['password'],$user->password)) throw ValidationException::withMessages(['login'=>['The login details are incorrect.']]);
            $claimed = $user->paymentOnlyRestriction() ? 0 : $this->legacyOwnership->claim($user, $v['legacy_owner_key'] ?? null);
            $user->forceFill(['last_login_at'=>now()])->save();
            $this->access->ensureRegisteredUser($user);
            $token = $this->tokens->issue($user,$request);
            $this->audit->record($user,'auth.login_succeeded',$user,['legacy_listings_claimed'=>$claimed],$request,$user->id);

            return response()->json(['message'=>'Logged in.','data'=>[
                'user'=>$this->userData($user->fresh(['roles','permissionOverrides.permission'])),
                'token'=>$token['plain_text_token'],
                'token_expires_at'=>$token['expires_at'],
                'legacy_listings_claimed'=>$claimed,
            ]]);
        });
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user=$request->user();
        $this->audit->record($user,'auth.logout',$user,[],$request,$user->id);
        $this->tokens->revokeCurrent($request);
        return response()->json(['message'=>'Logged out.']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $this->userData($request->user());
        if ($suspension = TemporaryAccountSuspension::forRequest($request)) {
            $user['temporary_account_suspension_id'] = $suspension->id;
            $user['automatic_account_suspension'] = $suspension->restriction_kind === SupportModerationAction::AUTOMATIC_KIND;
        }
        return response()->json(['data' => ['user' => $user]]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->normalizeIdentityInput($request);
        $v = $request->validate([
            'name'=>['sometimes','string','min:2','max:120'],
            'email'=>['sometimes','email','max:190',Rule::unique('users','email')->ignore($user->id)],
            'phone'=>['sometimes','string','max:32','regex:/^\+?[0-9]{7,20}$/',Rule::unique('users','phone')->ignore($user->id)],
        ]);
        $v=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard($request,'public_name',$v,$user);
        return DB::transaction(function () use ($user,$v,$request): JsonResponse {
            $user=$this->lockAvailableUser($user);
            $changed=[];
            if (array_key_exists('name',$v)) {
                $name=trim((string)$v['name']);
                if ((int) $user->identity_policy_version >= 2 || $user->profile_completed_at === null) {
                    $this->validateUnifiedFullName($name);
                    $user->profile_completed_at = now();
                } else {
                    $this->validateFullName($name,$user->account_type ?? User::ACCOUNT_TYPE_REGULAR);
                }
                $user->name=$name;
                $changed[]='name';
            }
            if (array_key_exists('email',$v)) {
                $email = Str::lower(trim((string)$v['email']));
                if ($email !== $user->email) {
                    $user->email = $email;
                    $user->email_verified_at = null;
                    $user->verificationChallenges()->whereIn('purpose', [VerificationChallenge::PURPOSE_EMAIL, VerificationChallenge::PURPOSE_EMAIL_LOGIN])
                        ->whereNull('consumed_at')->update(['consumed_at'=>now()]);
                    $changed[]='email';
                }
            }
            if (array_key_exists('phone',$v)) {
                $phone = $this->normalizePhone((string)$v['phone']);
                if ($phone !== $user->phone) {
                    $user->phone = $phone;
                    $user->phone_verified_at = null;
                    $changed[]='phone';
                }
            }
            if ($user->isDirty(['email', 'phone']) && $user->account_status === User::STATUS_ACTIVE
                && !$user->hasVerifiedContact()) {
                $user->account_status = User::STATUS_PENDING_VERIFICATION;
            }
            $user->save();
            $this->audit->record($user,'account.profile_updated',$user,['changed_fields'=>$changed],$request,$user->id);
            return response()->json(['message'=>'Profile updated.','data'=>['user'=>$this->userData($user->fresh(['roles','permissionOverrides.permission']))]]);
        });
    }

    public function requestPhoneVerification(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->phone === null) throw ValidationException::withMessages(['phone'=>['Add a phone number first.']]);
        if ($user->phone_verified_at !== null && $user->isActive()) return response()->json(['message'=>'Phone is already verified.','data'=>['debug_code'=>null]]);
        $created = $this->verification->create($user,VerificationChallenge::PURPOSE_PHONE,$user->phone);
        $this->whatsapp->sendCode($user->phone,(string)$created['code']);
        $this->audit->record($user,'auth.phone_verification_requested',$user,[],$request,$user->id);
        return response()->json(['message'=>'Verification code created.','data'=>[
            'expires_in_minutes'=>VerificationCodeService::EXPIRES_MINUTES,
            'debug_code'=>$created['debug_code'],
        ]]);
    }

    public function verifyPhone(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $v = $request->validate(['code'=>['required','digits:6']]);
        if ($user->phone === null) throw ValidationException::withMessages(['phone'=>['No phone number is configured.']]);
        $this->verification->verify($user,VerificationChallenge::PURPOSE_PHONE,$user->phone,(string)$v['code']);
        return DB::transaction(function () use ($user,$request): JsonResponse {
            $user=$this->lockAvailableUser($user,phone:$user->phone);
            $user->forceFill(['phone_verified_at'=>now(),'account_status'=>User::STATUS_ACTIVE])->save();
            $this->audit->record($user,'auth.phone_verified',$user,[],$request,$user->id);
            return response()->json(['message'=>'Phone verified.','data'=>['user'=>$this->userData($user->fresh(['roles','permissionOverrides.permission']))]]);
        });
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $v = $request->validate(['login'=>['required','string','max:190']]);
        $login=(string)$v['login'];
        $user = $this->findByLogin($login);
        $debugCode = null;
        if ($user && $user->phone !== null) {
            $created = $this->verification->create($user,VerificationChallenge::PURPOSE_PASSWORD_RESET,$user->phone);
            $this->whatsapp->sendCode($user->phone,(string)$created['code']);
            $debugCode = $created['debug_code'];
        }
        $this->audit->record($user,'auth.password_reset_requested',$user,['login_fingerprint'=>$this->audit->loginFingerprint($login),'account_found'=>$user !== null],$request,$user?->id);
        return response()->json(['message'=>'If the account exists, a recovery code has been created.','data'=>['debug_code'=>$debugCode]]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $v = $request->validate([
            'login'=>['required','string','max:190'],
            'code'=>['required','digits:6'],
            'password'=>['required','string','min:8','max:128','confirmed'],
        ]);
        $user = $this->findByLogin((string)$v['login']);
        if (! $user || $user->phone === null) throw ValidationException::withMessages(['code'=>['The recovery code is invalid or expired.']]);
        $this->verification->verify($user,VerificationChallenge::PURPOSE_PASSWORD_RESET,$user->phone,(string)$v['code']);
        return DB::transaction(function () use ($user,$v,$request): JsonResponse {
            $user=$this->lockAvailableUser($user,phone:$user->phone);
            $user->forceFill(['password'=>Hash::make((string)$v['password'])])->save();
            $this->tokens->revokeAll($user);
            $this->audit->record($user,'auth.password_reset_completed',$user,[],$request,$user->id);
            return response()->json(['message'=>'Password reset completed. Sign in again.']);
        });
    }

    public function claimLegacyOwnership(Request $request): JsonResponse
    {
        $v = $request->validate(['legacy_owner_key'=>['required','string','min:32','max:96']]);
        $claimed = $this->legacyOwnership->claim($request->user(),(string)$v['legacy_owner_key']);
        $this->audit->record($request->user(),'listing.legacy_claimed',$request->user(),['listings_claimed'=>$claimed],$request,$request->user()->id);
        return response()->json(['message'=>'Legacy ownership claim completed.','data'=>['legacy_listings_claimed'=>$claimed]]);
    }

    public function startEmail(Request $request): JsonResponse
    {
        $this->normalizeIdentityInput($request);
        $v = $request->validate(['email'=>['required','email','max:190','not_regex:/@(phone\.local\.invalid|example\.invalid)$/i'],
            'intent'=>['sometimes',Rule::in(['continue','login'])],
            'name'=>['nullable','string','max:120']]);
        if (!empty($v['name'])) $this->validateUnifiedFullName(trim($v['name']));
        $v=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard($request,'public_name',$v,newType:'user');
        $this->emailSender->ensureConfigured();
        $email = (string) $v['email'];
        $this->limitEmailRequests($email);
        $user = User::query()->where('email', $email)->first();
        if (!$user && ($v['intent'] ?? 'continue') === 'login') {
            throw ValidationException::withMessages(['email'=>['لا يوجد حساب بهذا البريد. اختر إنشاء حساب جديد.']]);
        }
        if (!$user || $this->awaitsFirstIdentityProof($user)) $this->registrationTerms->requireDecision($request);
        $user ??= User::query()->firstOrCreate(['email'=>$email], [
            'name'=>'مستخدم جديد', 'phone'=>null, 'password'=>Hash::make(Str::random(64)),
            'account_type'=>User::ACCOUNT_TYPE_REGULAR, 'identity_policy_version'=>2,
            'account_status'=>User::STATUS_PENDING_VERIFICATION,
            'broker_verification_status'=>User::BROKER_VERIFICATION_NOT_REQUIRED,
        ]);
        $this->rejectBlockedAccount($user);
        // An unverified email added to an existing phone account cannot become a
        // recovery credential. That account must confirm it while signed in first.
        $eligible = $user->email_verified_at !== null || ($user->phone === null && (int)$user->identity_policy_version >= 2);
        $created = null;
        if ($eligible) {
            $this->access->ensureRegisteredUser($user);
            $created = $this->sendEmailChallenge($user, VerificationChallenge::PURPOSE_EMAIL_LOGIN);
        }
        return response()->json(['message'=>'إذا كان البريد مؤهلًا للدخول، سيصلك رمز التحقق. البريد المضاف لحساب واتساب يُوثّق أولًا من الملف الشخصي.',
            'data'=>['email'=>$email, 'expires_in_minutes'=>VerificationCodeService::EXPIRES_MINUTES,
                'debug_code'=>$created['debug_code'] ?? null]]);
    }

    public function verifyEmailLogin(Request $request): JsonResponse
    {
        $this->normalizeIdentityInput($request);
        $v = $request->validate(['email'=>['required','email','max:190'], 'code'=>['required','digits:6'],
            'name'=>['nullable','string','max:120']]);
        if (!empty($v['name'])) $this->validateUnifiedFullName(trim($v['name']));
        $user = User::query()->where('email', $v['email'])->first();
        if (!$user || ($user->email_verified_at === null && ($user->phone !== null || (int)$user->identity_policy_version < 2))) {
            throw ValidationException::withMessages(['code'=>['رمز التحقق غير صالح أو انتهت صلاحيته.']]);
        }
        $this->rejectBlockedAccount($user);
        $v=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard($request,'public_name',$v,newType:'user');
        $registration = $this->awaitsFirstIdentityProof($user) ? $this->registrationTerms->requireDecision($request) : null;
        $this->verification->verify($user, VerificationChallenge::PURPOSE_EMAIL_LOGIN, $user->email, (string)$v['code']);
        return DB::transaction(function () use ($user,$v,$request,$registration): JsonResponse {
            $user=$this->lockAvailableUser($user,email:$user->email);
            if ($this->awaitsFirstIdentityProof($user)) $this->registrationTerms->record($user, $registration);
            $this->completeLoginName($user, $v['name'] ?? null);
            $this->confirmVerifiedEmail($user);
            $user->forceFill(['last_login_at'=>now()])->save();
            $token = $this->tokens->issue($user, $request);
            $this->audit->record($user, 'auth.email_verified_login', $user, [], $request, $user->id);
            return response()->json(['message'=>'تم التحقق من البريد.', 'data'=>[
                'user'=>$this->userData($user->fresh()), 'token'=>$token['plain_text_token'],
                'token_expires_at'=>$token['expires_at'], 'legacy_listings_claimed'=>0]]);
        });
    }

    public function requestEmailVerification(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->rejectBlockedAccount($user);
        if (str_ends_with($user->email, '.invalid')) {
            throw ValidationException::withMessages(['email'=>['احفظ بريدًا صحيحًا في الملف الشخصي أولًا.']]);
        }
        $this->emailSender->ensureConfigured();
        $this->limitEmailRequests($user->email);
        $created = $this->sendEmailChallenge($user, VerificationChallenge::PURPOSE_EMAIL);
        return response()->json(['message'=>'تم إرسال رمز تأكيد البريد.', 'data'=>[
            'email'=>$user->email, 'debug_code'=>$created['debug_code'],
            'expires_in_minutes'=>VerificationCodeService::EXPIRES_MINUTES]]);
    }

    public function verifyEmail(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->rejectBlockedAccount($user);
        $v = $request->validate(['code'=>['required','digits:6']]);
        $this->verification->verify($user, VerificationChallenge::PURPOSE_EMAIL, $user->email, (string)$v['code']);
        return DB::transaction(function () use ($user,$request): JsonResponse {
            $user=$this->lockAvailableUser($user,email:$user->email);
            $this->confirmVerifiedEmail($user);
            $user->save();
            $this->audit->record($user, 'account.email_verified', $user, [], $request, $user->id);
            return response()->json(['message'=>'تم تأكيد البريد.', 'data'=>['user'=>$this->userData($user->fresh())]]);
        });
    }

    private function confirmVerifiedEmail(User $user): void
    {
        $user->email_verified_at = now();
        if ($user->account_status === User::STATUS_PENDING_VERIFICATION) {
            $user->account_status = User::STATUS_ACTIVE;
        }
    }

    private function sendEmailChallenge(User $user, string $purpose): array
    {
        $created = $this->verification->create($user, $purpose, $user->email, allowUatCode: false);
        try { $this->emailSender->sendCode($user->email, $created['code']); }
        catch (\Throwable $error) {
            $created['challenge']->forceFill(['consumed_at'=>now()])->save();
            throw $error;
        }
        return $created;
    }

    private function limitEmailRequests(string $email): void
    {
        $key = 'email-otp:'.hash('sha256', $email);
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429, 'طلبات كثيرة لهذا البريد. حاول لاحقًا.');
        RateLimiter::hit($key, 3600);
    }

    /** Call inside the completion transaction, after committed OTP attempts. */
    private function lockAvailableUser(User $observed, ?string $phone = null, ?string $email = null): User
    {
        $current=User::query()->whereKey($observed->id)->lockForUpdate()->first();
        abort_unless($current,403,'هذا الحساب غير متاح.');
        $this->rejectBlockedAccount($current);
        abort_if(($phone!==null && $current->phone!==$phone) || ($email!==null && $current->email!==$email),403,'تغيرت وسيلة التحقق. أعد بدء العملية.');
        return $current;
    }

    private function rejectBlockedAccount(User $user): void
    {
        abort_if(in_array($user->account_status, [User::STATUS_SUSPENDED, User::STATUS_BANNED, User::STATUS_DELETED], true), 403, 'هذا الحساب غير متاح.');
    }

    private function awaitsFirstIdentityProof(User $user): bool
    {
        return $user->account_status === User::STATUS_PENDING_VERIFICATION
            && !$user->hasVerifiedContact();
    }

    private function canAuthenticateByPhone(User $user): bool
    {
        // An added number becomes a sign-in credential only after confirmation
        // from the already authenticated email account.
        return $user->email_verified_at === null || $user->phone_verified_at !== null;
    }

    private function completeLoginName(User $user, ?string $name): void
    {
        if ($name === null || trim($name) === '') return;
        $name = preg_replace('/\s+/u', ' ', trim($name));
        $this->validateUnifiedFullName($name);
        if ($user->profile_completed_at === null && (int)$user->identity_policy_version >= 2 && !$user->verificationProfile()) {
            $user->forceFill(['name'=>$name, 'profile_completed_at'=>now()]);
        }
    }

    private function normalizeIdentityInput(Request $request): void
    {
        $input = [];
        if ($request->filled('email')) $input['email'] = Str::lower(trim((string) $request->input('email')));
        if ($request->filled('phone')) $input['phone'] = $this->normalizePhone((string) $request->input('phone'));
        if ($input !== []) $request->merge($input);
    }

    private function findByLogin(string $login): ?User
    {
        $login = trim($login);
        $phone = $this->tryNormalizePhone($login);
        return User::query()->where(function ($q) use ($login,$phone) {
            $q->where('email',Str::lower($login));
            if ($phone !== null) $q->orWhere('phone',$phone);
        })->first();
    }

    private function normalizePhone(string $phone): string
    {
        $phone = strtr(trim($phone), [
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '＋'=>'+','﹢'=>'+',
        ]);
        $phone = preg_replace('/[\p{Cf}\p{Z}\s\-().]/u','',$phone) ?? '';
        if (str_starts_with($phone,'00')) $phone = '+'.substr($phone,2);
        if (! preg_match('/^\+?[0-9]{7,20}$/',$phone)) throw ValidationException::withMessages(['phone'=>['Use digits and an optional leading +.']]);
        return $phone;
    }

    private function tryNormalizePhone(string $value): ?string
    {
        try { return $this->normalizePhone($value); }
        catch (ValidationException) { return null; }
    }

    private function validateFullName(string $name, string $accountType): void
    {
        $parts=preg_split('/\s+/u',trim($name),-1,PREG_SPLIT_NO_EMPTY)?:[];
        if($accountType===User::ACCOUNT_TYPE_BROKER){
            if(count($parts)<3 || count($parts)>4){
                throw ValidationException::withMessages(['name'=>['اسم الدلال يجب أن يكون ثلاثياً أو رباعياً.']]);
            }
            return;
        }
        if(count($parts)!==3){
            throw ValidationException::withMessages(['name'=>['اسم المستخدم العادي يجب أن يكون ثلاثياً.']]);
        }
    }

    private function validateUnifiedFullName(string $name): void
    {
        $parts=preg_split('/\s+/u',trim($name),-1,PREG_SPLIT_NO_EMPTY)?:[];
        if(count($parts)!==4){
            throw ValidationException::withMessages(['name'=>['أدخل الاسم الرباعي كما هو في وثيقة الهوية.']]);
        }
    }

    private function phoneOnlyPlaceholderEmail(string $phone): string
    {
        return 'wa_'.substr(hash('sha256',$phone.'|'.Str::uuid()->toString()),0,32).'@phone.local.invalid';
    }

}

