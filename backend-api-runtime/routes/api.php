<?php
use App\Http\Controllers\Api\AccessControlController;
use App\Http\Controllers\Api\AiAssistantController;
use App\Http\Controllers\Api\AccountVerificationController;
use App\Http\Controllers\Api\AdminWorkspaceController;
use App\Http\Controllers\Api\AndroidRestoreController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\BrokerAccountVerificationController;
use App\Http\Controllers\Api\BrokerExperienceController;
use App\Http\Controllers\Api\CloudEventController;
use App\Http\Controllers\Api\CommunityController;
use App\Http\Controllers\Api\ListingMediaIntakeController;
use App\Http\Controllers\Api\ListingVideoController;
use App\Http\Controllers\Api\DevelopmentController;
use App\Http\Controllers\Api\FreeServicesHubController;
use App\Http\Controllers\Api\ListingReviewController;
use App\Http\Controllers\Api\MessagingController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PropertyController;
use App\Http\Controllers\Api\ReleaseController;
use App\Http\Controllers\Api\PropertyFavoriteController;
use App\Http\Controllers\Api\PropertyIdentityController;
use App\Http\Controllers\Api\PropertySaiController;
use App\Http\Controllers\Api\RegionsController;
use App\Http\Controllers\Api\SupportController;
use App\Http\Controllers\Api\UgcPolicyController;
use App\Http\Controllers\Api\ServicePaymentController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::post('/internal/cloud-events', [CloudEventController::class, 'receive']);

Route::get('/health', function () {
    try {
        DB::select('select 1');
        $postgis = true;

        if (DB::connection()->getDriverName() === 'pgsql') {
            $row = DB::selectOne("select count(*)::int as count from pg_extension where extname = 'postgis'");
            $postgis = (int) ($row->count ?? 0) > 0;
        }

        return response()->json([
            'status' => $postgis ? 'ok' : 'degraded',
            'database' => true,
            'postgis' => $postgis,
        ], $postgis ? 200 : 503);
    } catch (\Throwable) {
        return response()->json([
            'status' => 'degraded',
            'database' => false,
            'postgis' => false,
        ], 503);
    }
});

Route::get('/release', [ReleaseController::class, 'show']);
Route::get('/ugc-policy', [UgcPolicyController::class, 'show'])->middleware('throttle:60,1,ugc-policy-public');
Route::get('/legal-documents', [\App\Http\Controllers\LegalDocumentsController::class, 'links'])->middleware('throttle:60,1,legal-documents');
Route::get('/legal-documents/{key}/{version}', [\App\Http\Controllers\LegalDocumentsController::class, 'read'])
    ->where(['key' => '[a-z-]+', 'version' => '[A-Za-z0-9][A-Za-z0-9._-]{0,79}'])->middleware('throttle:60,1,legal-documents');
Route::get('/content-moderation/submissions/{event}', [\App\Http\Controllers\Api\ContentModerationSubmissionController::class, 'show'])
    ->whereNumber('event')->middleware(['auth.api', 'throttle:60,1']);

Route::prefix('auth')->group(function () {
    Route::get('/beta-password', [\App\Http\Controllers\Api\BetaPasswordController::class, 'status'])
        ->middleware('throttle:60,1,beta-password-status');
    Route::post('/beta-password', [\App\Http\Controllers\Api\BetaPasswordController::class, 'login'])
        ->middleware('throttle:12,1,password-login');
    Route::get('/registration-terms', [AuthController::class, 'registrationTerms'])->middleware('throttle:60,1,registration-terms');
    Route::post('/web-session', [\App\Http\Controllers\Api\WebSessionController::class, 'store'])
        ->middleware('throttle:12,1,web-session')->name('auth.web-session');
    Route::post('/whatsapp/start', [AuthController::class, 'startWhatsApp'])->middleware('throttle:6,1,whatsapp-start');
    Route::post('/whatsapp/verify', [AuthController::class, 'verifyWhatsApp'])->middleware('throttle:12,1,whatsapp-verify');
    Route::post('/email/start', [AuthController::class, 'startEmail'])->middleware('throttle:6,1,email-start');
    Route::post('/email/login', [AuthController::class, 'verifyEmailLogin'])->middleware('throttle:12,1,email-login');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:8,1,register');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:12,1,password-login');
    Route::post('/password/forgot', [AuthController::class, 'forgotPassword'])->middleware('throttle:6,1,password-forgot');
    Route::post('/password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:8,1,password-reset');

    Route::prefix('android-restore')->controller(AndroidRestoreController::class)->group(function () {
        Route::post('/verification/options', 'verificationOptions')->middleware('throttle:24,1,android-restore-options');
        Route::post('/verification', 'verify')->middleware('throttle:12,1,android-restore-verification');
        Route::post('/revocation', 'revoke')->middleware('throttle:12,1,android-restore-revocation');
        Route::middleware(['auth.api', 'throttle:12,1,android-restore-enrollment'])->group(function () {
            Route::post('/enrollment/options', 'enrollmentOptions');
            Route::post('/enrollment', 'enroll');
        });
    });

    Route::middleware('auth.api')->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::patch('/profile', [AuthController::class, 'updateProfile']);
        Route::post('/phone/request', [AuthController::class, 'requestPhoneVerification'])->middleware('throttle:6,1,phone-request');
        Route::post('/phone/verify', [AuthController::class, 'verifyPhone'])->middleware('throttle:12,1,phone-verify');
        Route::post('/email/request', [AuthController::class, 'requestEmailVerification'])->middleware('throttle:6,1,email-request');
        Route::post('/email/verify', [AuthController::class, 'verifyEmail'])->middleware('throttle:12,1,email-verify');
        Route::post('/legacy/claim', [AuthController::class, 'claimLegacyOwnership'])->middleware('throttle:6,1,legacy-claim');
    });
});

Route::get('/properties', [PropertyController::class, 'index']);
Route::get('/marketplace', [\App\Http\Controllers\Api\FinancialPropertyController::class, 'marketplace']);
Route::get('/marketplace/inventory-version', [PropertyController::class, 'inventoryVersion']);
Route::get('/marketplace/locations', [PropertyController::class, 'marketplaceLocations']);
Route::get('/marketplace/location-context', [PropertyController::class, 'marketplaceLocationContext'])->middleware('throttle:60,1');
Route::post('/marketplace/address-search', [PropertyController::class, 'marketplaceAddressSearch'])->middleware('throttle:12,1,marketplace-address-search');
Route::get('/ai/capabilities', [AiAssistantController::class, 'capabilities']);
Route::middleware('auth.api:optional')->group(function (): void {
    Route::get('/ai/privacy', [\App\Http\Controllers\Api\AiPrivacyController::class, 'show'])->middleware('throttle:60,1,ai-privacy-read');
    Route::post('/ai/transcribe', [AiAssistantController::class, 'transcribe'])->middleware('throttle:6,1,voice-transcription');
    Route::post('/ai/search', [AiAssistantController::class, 'search'])->middleware('throttle:12,1,smart-search');
    Route::post('/ai/property-matches', \App\Http\Controllers\Api\PropertySemanticSearchController::class)->middleware('throttle:10,1,semantic-search');
    Route::post('/properties/{property}/ask', [AiAssistantController::class, 'question'])->middleware('throttle:12,1,property-question');
});
Route::get('/properties/nearby', [PropertyController::class, 'nearby']);
Route::get('/properties/visible', [PropertyController::class, 'visible'])->middleware('throttle:60,1,public-property-visibility');
Route::get('/properties/{property}/comments', [CommunityController::class, 'comments']);
Route::get('/properties/{property}/sai', [PropertySaiController::class, 'show']);
Route::get('/properties/{property}', [PropertyController::class, 'show'])->whereNumber('property');
Route::get('/property-media/{image}', [PropertyController::class, 'media']);
Route::get('/listing-videos/{video}/{asset}', [ListingVideoController::class, 'media'])
    ->whereUuid('video')->whereIn('asset', ['poster', 'economy', 'standard'])->middleware('throttle:240,1,listing-video');
Route::get('/admin/workspace/tasks/{task}/reports/{case}/listing/video/{asset}', [ListingVideoController::class, 'evidence'])
    ->whereNumber('task')->whereNumber('case')->whereIn('asset', ['poster', 'economy', 'standard'])
    ->middleware('throttle:240,1,listing-video-evidence');
Route::get('/advertisers/{advertiser}/ratings/summary', [CommunityController::class, 'ratingSummary']);
Route::get('/regions/cells', [RegionsController::class, 'publicCells']);
Route::get('/regions/resolve', [RegionsController::class, 'resolvePoint']);
Route::match(['get','post'],'/regions/reverse-address', [RegionsController::class, 'reverseAddress'])->middleware('throttle:30,1');
Route::get('/developers', [DevelopmentController::class, 'developers']);
Route::get('/developers/{developer}', [DevelopmentController::class, 'developerShow']);
Route::get('/developments', [DevelopmentController::class, 'index']);
Route::get('/developments/{development}', [DevelopmentController::class, 'show']);
Route::get('/services/catalog', [ServicePaymentController::class, 'catalog']);
Route::get('/properties/{property}/services', [ServicePaymentController::class, 'propertyServices']);

Route::middleware('auth.api')->group(function (): void {
    Route::get('/account/deletion-overview', [\App\Http\Controllers\Api\AccountSafetyController::class, 'deletionOverview'])
        ->middleware('throttle:30,1,account-erasure-overview')->name('account.erasure.overview');
    Route::delete('/account', [\App\Http\Controllers\Api\AccountSafetyController::class, 'erase'])
        ->middleware('throttle:2,60,account-erasure')->name('account.erasure.perform');
});

Route::middleware(['auth.api', 'account.active'])->group(function () {
    Route::post('/properties/{property}/price-reduction/quote', [PropertyController::class, 'quotePriceReduction'])
        ->whereNumber('property')->middleware('throttle:30,1,price-reduction-quote');
    Route::patch('/properties/{property}/price-reduction', [PropertyController::class, 'confirmPriceReduction'])
        ->whereNumber('property')->middleware('throttle:20,1,price-reduction-confirm');
    Route::put('/ai/privacy/{purpose}', [\App\Http\Controllers\Api\AiPrivacyController::class, 'decide'])->middleware('throttle:24,1,ai-privacy-decision');
    Route::post('/ai/feedback/{receipt}', [\App\Services\AiAnswerFeedback::class, 'report'])
        ->whereUuid('receipt')->middleware('throttle:10,1,ai-feedback');
    Route::get('/account/ugc-policy', [UgcPolicyController::class, 'status'])->middleware('throttle:120,1,ugc-policy-status');
    Route::post('/account/ugc-policy/accept', [UgcPolicyController::class, 'accept'])->middleware('throttle:20,1,ugc-policy-accept');
    Route::get('/account/blocked-users',[\App\Http\Controllers\Api\AccountSafetyController::class,'blocked']);
    Route::put('/users/{user}/messaging-block',[\App\Http\Controllers\Api\AccountSafetyController::class,'block'])->middleware('throttle:30,1,messaging-block');
    Route::delete('/users/{user}/messaging-block',[\App\Http\Controllers\Api\AccountSafetyController::class,'unblock'])->middleware('throttle:30,1,messaging-block');
    Route::get('/account/deletion-request',[\App\Http\Controllers\Api\AccountSafetyController::class,'deletionStatus']);
    Route::post('/account/deletion-request',[\App\Http\Controllers\Api\AccountSafetyController::class,'requestDeletion'])->middleware('throttle:5,1,account-deletion');

    Route::post('/brokers/{broker}/conversation', [\App\Http\Controllers\Api\MessagingController::class,'startForBroker'])->middleware('throttle:12,1')->middleware('ugc.accepted');
    Route::get('/listing-editor-drafts', [\App\Http\Controllers\Api\ListingEditorDraftController::class,'index']);
    Route::post('/listing-videos/{video}/preview-grant', [ListingVideoController::class, 'previewGrant'])
        ->whereUuid('video')->middleware('throttle:30,1,listing-video-grant');
    Route::post('/listing-editor-drafts/restart', [\App\Http\Controllers\Api\ListingEditorDraftController::class,'restart'])->middleware('throttle:60,1');
    Route::get('/listing-editor-drafts/{key}', [\App\Http\Controllers\Api\ListingEditorDraftController::class,'show']);
    Route::put('/listing-editor-drafts/{key}', [\App\Http\Controllers\Api\ListingEditorDraftController::class,'save'])->middleware('throttle:120,1')->middleware('ugc.accepted');
    Route::delete('/listing-editor-drafts/{key}', [\App\Http\Controllers\Api\ListingEditorDraftController::class,'destroy']);
    Route::post('/listing-editor-drafts/{key}/uploads/{imageKey}', [ListingMediaIntakeController::class, 'issue'])->middleware('throttle:60,1')->middleware('ugc.accepted');
    Route::post('/listing-editor-drafts/{key}/uploads/{imageKey}/offset', [ListingMediaIntakeController::class, 'offset'])->middleware('throttle:60,1')->middleware('ugc.accepted');
    Route::post('/listing-editor-drafts/{key}/uploads/{imageKey}/complete', [ListingMediaIntakeController::class, 'complete'])->middleware('throttle:60,1')->middleware('ugc.accepted');
    Route::delete('/listing-editor-drafts/{key}/uploads/{imageKey}', [ListingMediaIntakeController::class, 'cancel']);
    Route::prefix('/listing-editor-drafts/{key}/video')->where(['key'=>'[0-9a-fA-F-]{36}'])->group(function () {
        Route::get('/', [ListingVideoController::class, 'status'])->middleware('throttle:120,1,listing-video-status');
        Route::put('/files/{fileKey}', [ListingVideoController::class, 'issue'])->whereUuid('fileKey')->middleware(['ugc.accepted', 'throttle:30,1,listing-video-issue']);
        Route::post('/{video}/offset', [ListingVideoController::class, 'offset'])->whereUuid('video')->middleware(['ugc.accepted', 'throttle:60,1,listing-video-offset']);
        Route::post('/{video}/complete', [ListingVideoController::class, 'complete'])->whereUuid('video')->middleware(['ugc.accepted', 'throttle:30,1,listing-video-complete']);
        Route::post('/{video}/retry', [ListingVideoController::class, 'retry'])->whereUuid('video')->middleware(['ugc.accepted', 'throttle:10,1,listing-video-retry']);
        Route::delete('/{video}', [ListingVideoController::class, 'remove'])->whereUuid('video')->middleware('throttle:30,1,listing-video-remove');
    });
    Route::post('/listing-editor-drafts/{key}/images/{imageKey}', [\App\Http\Controllers\Api\ListingEditorDraftController::class,'upload'])->middleware('throttle:30,1')->middleware('ugc.accepted');
    Route::get('/listing-editor-drafts/{key}/images/{imageKey}', [\App\Http\Controllers\Api\ListingEditorDraftController::class,'image']);
    Route::delete('/listing-editor-drafts/{key}/images/{imageKey}', [\App\Http\Controllers\Api\ListingEditorDraftController::class,'removeImage']);

    Route::get('/properties/{property}/contact', \App\Http\Controllers\Api\PropertyContactController::class)->middleware('throttle:12,1');
    Route::post('/ai/listing-fields', [AiAssistantController::class, 'extract'])->middleware('throttle:8,1,listing-assistant');
    Route::post('/ai/listing-draft', [AiAssistantController::class, 'draft'])->middleware('throttle:8,1,listing-assistant');
    Route::post('/ai/rental-conditions', [AiAssistantController::class, 'rentalConditions'])->middleware('throttle:8,1,rental-conditions');
    Route::post('/ai/listing-description', [AiAssistantController::class, 'description'])->middleware('throttle:8,1,listing-description');
    Route::get('/listing-access', [PropertyController::class, 'listingAccess']);
    Route::get('/listing-sai-policy', [PropertySaiController::class, 'policy']);
    Route::get('/properties/{property}/sai-management', [PropertySaiController::class, 'management']);
    Route::get('/services/hub', [FreeServicesHubController::class, 'show']);
    Route::get('/properties/mine/list', [PropertyController::class, 'mine']);
    Route::post('/properties', [PropertyController::class, 'store'])->middleware('ugc.accepted');
    Route::post('/properties/{property}', [PropertyController::class, 'update'])->middleware('ugc.accepted');
    Route::delete('/properties/{property}', [PropertyController::class, 'destroy']);
    Route::post('/properties/{property}/submit', [PropertyController::class, 'submit'])->middleware('ugc.accepted');
    Route::post('/properties/{property}/identity/check', [PropertyIdentityController::class, 'check']);
    Route::post('/properties/{property}/identity/self-verify', [PropertyIdentityController::class, 'selfVerify']);
    Route::put('/properties/{property}/sai', [PropertySaiController::class, 'update']);
    Route::get('/properties/{property}/proof-documents', [ListingReviewController::class, 'ownerDocuments']);
    Route::post('/properties/{property}/proof-documents', [PropertyController::class, 'uploadProofDocuments']);
    Route::delete('/properties/{property}/proof-documents/{document}', [PropertyController::class, 'deleteProofDocument']);
    Route::get('/listing-documents/{document}', [ListingReviewController::class, 'document']);

    Route::get('/favorites', [PropertyFavoriteController::class, 'index']);
    Route::get('/favorites/ids', [PropertyFavoriteController::class, 'ids']);
    Route::get('/properties/{property}/favorite', [PropertyFavoriteController::class, 'status']);
    Route::put('/properties/{property}/favorite', [PropertyFavoriteController::class, 'store']);
    Route::delete('/properties/{property}/favorite', [PropertyFavoriteController::class, 'destroy']);

    Route::get('/account-verification', [AccountVerificationController::class, 'status']);
    Route::post('/account-verification', [AccountVerificationController::class, 'submit'])->middleware('throttle:4,1');
    Route::get('/account-verification/users/{user}/documents/{kind}', [AccountVerificationController::class, 'document']);

    Route::get('/broker/account-verification', [BrokerAccountVerificationController::class, 'status']);
    Route::post('/broker/account-verification', [BrokerAccountVerificationController::class, 'submit'])->middleware('throttle:4,1');
    Route::get('/broker/account-verification/users/{user}/documents/{kind}', [BrokerAccountVerificationController::class, 'document']);

    Route::post('/properties/{property}/comments', [CommunityController::class, 'storeComment'])->middleware('ugc.accepted');
    Route::patch('/comments/{comment}', [CommunityController::class, 'updateComment'])->middleware('ugc.accepted');
    Route::delete('/comments/{comment}', [CommunityController::class, 'deleteComment']);
    Route::put('/advertisers/{advertiser}/rating', [CommunityController::class, 'upsertRating'])->middleware('ugc.accepted');
    Route::delete('/advertisers/{advertiser}/rating', [CommunityController::class, 'deleteRating']);

    Route::post('/reports', [SupportController::class, 'report'])->middleware('throttle:10,1,content-report')->name('reports.user.submit');
    Route::get('/reports/{reference}/status', [SupportController::class, 'reportStatus'])
        ->where('reference', 'SUP-[A-Z0-9-]{1,36}')->middleware('throttle:30,1,content-report-status')->name('reports.user.status');
    Route::get('/support/help', [SupportController::class, 'help'])->name('support.user.help');
    Route::post('/support/interactions', [SupportController::class, 'openInteraction'])->middleware('throttle:20,1,support-interactions')->name('support.user.interactions');
    Route::post('/support/cases/{case}/handoff', [SupportController::class, 'handoff'])->name('support.user.handoff');
    Route::post('/support/cases/{case}/assistant-reply', [SupportController::class, 'assistantReply'])
        ->middleware('throttle:30,1,support-assistant-reply');
    Route::get('/support/cases/{case}/files/{file}', [SupportController::class, 'fileMine'])->whereNumber('file')->name('support.user.file');
    Route::get('/support/listing-decisions/{property}', [SupportController::class, 'listingDecision']);
    Route::post('/support/listing-decisions/{property}/review', [SupportController::class, 'reviewListingDecision']);
    Route::get('/support/moderation/{action}', [SupportController::class, 'moderationNotice'])->name('support.moderation.notice');
    Route::post('/support/moderation/{action}/appeal', [SupportController::class, 'appealModeration'])
        ->middleware('throttle:10,1,ugc-appeals')->name('support.moderation.appeal');
    Route::get('/support/publication-holds/{case}', [SupportController::class, 'publicationHold']);
    Route::post('/support/publication-holds/{case}/review', [SupportController::class, 'reviewPublicationHold']);
    Route::get('/support/cases/mine', [SupportController::class, 'mine'])->name('support.user.mine');
    Route::post('/support/cases', [SupportController::class, 'retiredTicket']);
    Route::get('/support/cases/{case}', [SupportController::class, 'showMine'])->name('support.user.case');
    Route::post('/support/cases/{case}/messages', [SupportController::class, 'replyMine'])->name('support.user.reply');

    Route::get('/services/orders/mine', [ServicePaymentController::class, 'mineOrders']);
    Route::get('/services/entitlements/mine', [ServicePaymentController::class, 'mineEntitlements']);
    Route::post('/services/orders', [ServicePaymentController::class, 'createOrder']);
    Route::get('/services/orders/{order}', [ServicePaymentController::class, 'showOrder']);
    Route::post('/services/orders/{order}/cancel', [ServicePaymentController::class, 'cancelOrder']);

    Route::prefix('admin/services')->group(function () {
        Route::get('/offers', [ServicePaymentController::class, 'adminOffers'])->middleware('permission:services.manage');
        Route::post('/offers', [ServicePaymentController::class, 'storeOffering'])->middleware('permission:services.manage');
        Route::patch('/offers/{offering}', [ServicePaymentController::class, 'updateOffering'])->middleware('permission:services.manage');
    });

    Route::prefix('admin/payments')->group(function () {
        Route::get('/orders', [ServicePaymentController::class, 'adminOrders'])->middleware('permission:payments.manage');
        Route::get('/orders/{order}', [ServicePaymentController::class, 'showOrder'])->middleware('permission:payments.manage');
        Route::post('/orders/{order}/settle', [ServicePaymentController::class, 'settle'])->middleware('permission:payments.manage');
        Route::post('/orders/{order}/refund', [ServicePaymentController::class, 'refund'])->middleware('permission:payments.manage');
    });

    Route::get('/bookings/mine', [BookingController::class, 'mine'])->middleware(\App\Http\Middleware\RetiredViewingFeature::class);
    Route::get('/bookings/managed', [BookingController::class, 'managed'])->middleware(\App\Http\Middleware\RetiredViewingFeature::class);
    Route::get('/bookings/{booking}', [BookingController::class, 'show'])->middleware(\App\Http\Middleware\RetiredViewingFeature::class);
    Route::post('/properties/{property}/viewings', [BookingController::class, 'requestForProperty'])->middleware(\App\Http\Middleware\RetiredViewingFeature::class);
    Route::post('/development-units/{unit}/viewings', [BookingController::class, 'requestForUnit'])->middleware(\App\Http\Middleware\RetiredViewingFeature::class);
    Route::post('/bookings/{booking}/confirm', [BookingController::class, 'confirm'])->middleware(\App\Http\Middleware\RetiredViewingFeature::class);
    Route::post('/bookings/{booking}/decline', [BookingController::class, 'decline'])->middleware(\App\Http\Middleware\RetiredViewingFeature::class);
    Route::post('/bookings/{booking}/cancel', [BookingController::class, 'cancel'])->middleware(\App\Http\Middleware\RetiredViewingFeature::class);
    Route::post('/bookings/{booking}/reschedule', [BookingController::class, 'reschedule'])->middleware(\App\Http\Middleware\RetiredViewingFeature::class);
    Route::post('/bookings/{booking}/complete', [BookingController::class, 'complete'])->middleware(\App\Http\Middleware\RetiredViewingFeature::class);

    Route::get('/messages/threads', [MessagingController::class, 'threads']);
    Route::post('/properties/{property}/conversation', [MessagingController::class, 'startForProperty'])->middleware('ugc.accepted');
    Route::get('/messages/threads/{thread}', [MessagingController::class, 'show']);
    Route::get('/messages/threads/{thread}/profile', [BrokerExperienceController::class, 'conversationProfile'])->whereNumber('thread');
    Route::match(['get', 'post'], '/messages/threads/{thread}/typing', [MessagingController::class, 'typing'])
        ->middleware('throttle:120,1,message-typing');
    Route::post('/messages/threads/{thread}/messages', [MessagingController::class, 'send'])->middleware('throttle:60,1,message-send')->middleware('ugc.accepted');
    Route::post('/messages/threads/{thread}/external-call', [MessagingController::class, 'startExternalCall'])->middleware('throttle:12,1');
    Route::post('/messages/threads/{thread}/read', [MessagingController::class, 'markRead']);
    Route::post('/messages/threads/{thread}/report', [MessagingController::class, 'report'])->middleware('throttle:10,1,content-report');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('notifications.unread-count');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('/notifications/history/read-all', [NotificationController::class, 'readAllHistory'])->name('notifications.history.read-all');
    Route::post('/notifications/{notification}/open', [NotificationController::class, 'open'])
        ->whereNumber('notification')->middleware([\App\Http\Middleware\ObserveFirebaseAppCheck::class,'throttle:60,1,notification-open'])->name('notifications.open');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');
    Route::post('/app-check/verify',fn (\Illuminate\Http\Request $request) =>
        response()->json(['data'=>['app_check'=>$request->attributes->get('firebase_app_check')]])
            ->header('Cache-Control','private, no-store'))
        ->middleware([\App\Http\Middleware\ObserveFirebaseAppCheck::class,'throttle:20,1,app-check-verify'])
        ->name('app-check.verify');
    Route::get('/push/config', [\App\Http\Controllers\Api\PushDeviceController::class, 'config']);
    Route::post('/push/devices', [\App\Http\Controllers\Api\PushDeviceController::class, 'store'])->middleware([\App\Http\Middleware\ObserveFirebaseAppCheck::class,'throttle:20,1,push-device-register']);
    Route::delete('/push/devices', [\App\Http\Controllers\Api\PushDeviceController::class, 'destroy'])->middleware('throttle:20,1,push-device-remove');

    Route::get('/admin/dashboard', [AdminWorkspaceController::class, 'dashboard'])->middleware('permission:dashboard.view');
    Route::get('/admin/settings', [AdminWorkspaceController::class, 'settings'])->middleware('permission:settings.view');
    Route::patch('/admin/settings', [AdminWorkspaceController::class, 'updateSettings'])->middleware('permission:settings.manage');

    Route::prefix('admin/messages')->group(function () {
        Route::get('/reports/{report}/content', [MessagingController::class, 'adminOpenReportedContent'])->middleware('permission:conversations.review_private');
    });

    Route::prefix('admin/developments')->group(function () {
        Route::get('/developers', [DevelopmentController::class, 'adminDevelopers'])->middleware('permission:developments.manage');
        Route::post('/developers', [DevelopmentController::class, 'storeDeveloper'])->middleware('permission:developments.manage');
        Route::patch('/developers/{developer}', [DevelopmentController::class, 'updateDeveloper'])->middleware('permission:developments.manage');
        Route::get('/projects', [DevelopmentController::class, 'adminProjects'])->middleware('permission:developments.manage');
        Route::post('/projects', [DevelopmentController::class, 'storeProject'])->middleware('permission:developments.manage');
        Route::get('/projects/{development}', [DevelopmentController::class, 'adminProjectShow'])->middleware('permission:developments.manage');
        Route::patch('/projects/{development}', [DevelopmentController::class, 'updateProject'])->middleware('permission:developments.manage');
        Route::post('/projects/{development}/publish', [DevelopmentController::class, 'publish'])->middleware('permission:developments.publish');
        Route::post('/projects/{development}/unpublish', [DevelopmentController::class, 'unpublish'])->middleware('permission:developments.publish');
        Route::post('/projects/{development}/units', [DevelopmentController::class, 'storeUnit'])->middleware('permission:developments.manage');
        Route::patch('/units/{unit}', [DevelopmentController::class, 'updateUnit'])->middleware('permission:developments.manage');
        Route::delete('/units/{unit}', [DevelopmentController::class, 'deleteUnit'])->middleware('permission:developments.manage');
    });

    Route::prefix('admin/community')->group(function () {
        Route::post('/comments/{comment}/hide', [CommunityController::class, 'hideComment'])->middleware('permission:content.moderate');
        Route::post('/comments/{comment}/unhide', [CommunityController::class, 'unhideComment'])->middleware('permission:content.moderate');
        Route::post('/ratings/{rating}/hide', [CommunityController::class, 'hideRating'])->middleware('permission:content.moderate');
        Route::post('/ratings/{rating}/unhide', [CommunityController::class, 'unhideRating'])->middleware('permission:content.moderate');
    });

    Route::prefix('admin/account-verifications')->group(function () {
        Route::get('/', [AccountVerificationController::class, 'adminIndex'])->middleware('permission:accounts.verify_profiles');
        Route::post('/{user}/approve', [AccountVerificationController::class, 'approve'])->middleware('permission:accounts.verify_profiles');
        Route::post('/{user}/more-info', [AccountVerificationController::class, 'requestMoreInfo'])->middleware('permission:accounts.verify_profiles');
        Route::post('/{user}/reject', [AccountVerificationController::class, 'reject'])->middleware('permission:accounts.verify_profiles');
    });

    Route::prefix('admin/broker-account-verifications')->group(function () {
        Route::get('/', [BrokerAccountVerificationController::class, 'adminIndex'])->middleware('permission:brokers.verify_accounts');
        Route::post('/{user}/approve', [BrokerAccountVerificationController::class, 'approve'])->middleware('permission:brokers.verify_accounts');
        Route::post('/{user}/reject', [BrokerAccountVerificationController::class, 'reject'])->middleware('permission:brokers.verify_accounts');
    });

    Route::prefix('admin/support')->group(function () {
        Route::get('/summary', [SupportController::class, 'summaryAdmin'])->middleware('permission:support.handle_reports');
        Route::get('/cases', [SupportController::class, 'queue'])->middleware('permission:support.handle_reports');
        Route::get('/cases/{case}/files/{file}', [SupportController::class, 'fileAdmin'])->whereNumber('file')->middleware('permission:support.handle_reports');
        Route::get('/cases/{case}/suggestion', [SupportController::class, 'suggestReply'])->middleware(['permission:support.handle_reports', 'throttle:20,1,support-suggestions']);
        Route::post('/cases/{case}/restore-publication', [SupportController::class, 'restorePublication'])
            ->middleware(['permission:support.handle_reports', 'permission:users.manage_status']);
        Route::get('/cases/{case}', [SupportController::class, 'showAdmin'])->middleware('permission:support.handle_reports');
        Route::post('/cases/{case}/moderation-appeal', [SupportController::class, 'decideModerationAppeal'])
            ->middleware(['permission:support.handle_reports', 'throttle:30,1,ugc-appeal-decisions']);
        Route::post('/cases/{case}/start', [SupportController::class, 'start'])->middleware('permission:support.handle_reports');
        Route::post('/cases/{case}/reply', [SupportController::class, 'replyAdmin'])->middleware('permission:support.handle_reports');
        Route::post('/cases/{case}/note', [SupportController::class, 'note'])->middleware('permission:support.handle_reports');
        Route::patch('/cases/{case}/status', [SupportController::class, 'updateStatus'])->middleware('permission:support.handle_reports');
        Route::put('/cases/{case}/assign', [SupportController::class, 'assign'])->middleware('permission:support.reassign');
        Route::post('/cases/{case}/escalate', [SupportController::class, 'escalate'])->middleware('permission:support.escalate');
        Route::post('/cases/{case}/reopen', [SupportController::class, 'reopen'])->middleware('permission:support.reopen');
        Route::get('/agents', [SupportController::class, 'agents'])->middleware('permission:support.reassign');
        Route::get('/users/{user}', [SupportController::class, 'userContext'])->middleware(['permission:support.handle_reports','permission:users.view']);
        Route::post('/users/{user}/financial-hold/restore', [SupportController::class, 'restoreFinancialHold'])
            ->middleware(['permission:support.handle_reports','permission:users.view','permission:users.manage_status']);
        Route::get('/worklog', [SupportController::class, 'worklog'])->middleware('permission:support.view_worklog');
        Route::post('/escalate-overdue', [SupportController::class, 'escalateOverdue'])->middleware('permission:support.manage');
    });

    Route::prefix('admin/listing-review')->group(function () {
        Route::get('/queue', [ListingReviewController::class, 'queue'])->middleware('permission:listings.moderate');
        Route::get('/listings/{property}', [ListingReviewController::class, 'show'])->middleware('permission:listings.moderate');
        Route::get('/listings/{property}/duplicates/{candidate}/images/{image}', [ListingReviewController::class, 'duplicateMedia'])
            ->whereNumber(['candidate', 'image'])->middleware('permission:listings.moderate');
        Route::post('/listings/{property}/media-review', [ListingReviewController::class, 'reviewMedia'])->middleware(['permission:listings.moderate','throttle:60,1,media-review']);
        Route::post('/listings/{property}/video-review', [ListingReviewController::class, 'reviewVideo'])->middleware(['permission:listings.moderate','throttle:30,1,video-review']);
        Route::post('/listings/{property}/start', [ListingReviewController::class, 'start'])->middleware('permission:listings.moderate');
        Route::post('/listings/{property}/return', [ListingReviewController::class, 'returnForCorrection'])->middleware('permission:listings.moderate');
        Route::post('/listings/{property}/approve', [ListingReviewController::class, 'approve'])->middleware('permission:listings.moderate');
        Route::post('/listings/{property}/reject-duplicate', [ListingReviewController::class, 'rejectDuplicate'])->middleware('permission:listings.moderate');
        Route::post('/listings/{property}/reject-final', [ListingReviewController::class, 'rejectFinal'])->middleware('permission:listings.moderate');
        Route::post('/listings/{property}/link-property', [ListingReviewController::class, 'linkPropertyAsset'])->middleware('permission:listings.moderate');
        Route::post('/listings/{property}/transfer-representation', [PropertyIdentityController::class, 'transferRepresentation'])->middleware('permission:listings.manage_blocks');
        Route::get('/blocks', [ListingReviewController::class, 'blocks'])->middleware('permission:listings.moderate');
        Route::post('/blocks/{block}/lift', [ListingReviewController::class, 'liftBlock'])->middleware('permission:listings.manage_blocks');
    });

    Route::prefix('admin/regions')->group(function () {
        Route::get('/governorates', [RegionsController::class, 'governorates'])->middleware('permission:regions.manage');
        Route::post('/governorates', [RegionsController::class, 'storeGovernorate'])->middleware('permission:regions.manage');
        Route::patch('/governorates/{governorate}', [RegionsController::class, 'updateGovernorate'])->middleware('permission:regions.manage');
        Route::get('/cells', [RegionsController::class, 'cells'])->middleware('permission:regions.manage');
        Route::get('/cells/{cell}/properties', [RegionsController::class, 'cellProperties'])->middleware('permission:regions.manage');
        Route::post('/cells', [RegionsController::class, 'storeCell'])->middleware('permission:regions.manage');
        Route::patch('/cells/{cell}', [RegionsController::class, 'updateCell'])->middleware('permission:regions.manage');
    });

    Route::prefix('admin/access')->group(function () {
        Route::get('/catalog', [AccessControlController::class, 'catalog'])->middleware('permission:users.view');
        Route::get('/users', [AccessControlController::class, 'users'])->middleware('permission:users.view');
        Route::patch('/users/{user}/status', [AccessControlController::class, 'updateStatus'])->middleware('permission:users.manage_status');
        Route::put('/users/{user}/roles', [AccessControlController::class, 'updateRoles'])->middleware('permission:users.manage_roles');
        Route::put('/users/{user}/permission-overrides', [AccessControlController::class, 'updatePermissionOverrides'])->middleware('permission:users.manage_permissions');
        Route::get('/audit-logs', [AccessControlController::class, 'auditLogs'])->middleware('permission:audit.view');
    });
});
