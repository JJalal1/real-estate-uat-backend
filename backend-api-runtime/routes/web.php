<?php

use App\Http\Controllers\AccountDeletionWebController;
use App\Http\Controllers\LegalDocumentsController;
use App\Http\Controllers\PublicSiteController;
use App\Services\AppleAppLinkAssociation;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/legal', [LegalDocumentsController::class, 'index']);
Route::get('/legal/{key}', [LegalDocumentsController::class, 'current'])->where('key', '[a-z-]+');
Route::get('/legal/{key}/{version}', [LegalDocumentsController::class, 'show'])
    ->where(['key' => '[a-z-]+', 'version' => '[A-Za-z0-9][A-Za-z0-9._-]{0,79}']);

Route::withoutMiddleware([
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
])->group(function (): void {
    Route::get('/l/properties/{property}', [PublicSiteController::class, 'property'])->whereNumber('property');
    Route::get('/robots.txt', [PublicSiteController::class, 'robots']);
    Route::get('/sitemap.xml', [PublicSiteController::class, 'index']);
    Route::get('/sitemaps/pages.xml', [PublicSiteController::class, 'pages']);
    Route::get('/sitemaps/properties/{page}.xml', [PublicSiteController::class, 'properties'])
        ->where('page', '[1-9][0-9]{0,5}');
});

Route::get('/.well-known/assetlinks.json', function () {
    $statements=app(\App\Services\AndroidAppLinkAssociation::class)->statements();
    return response()->json($statements,200,[
        'Cache-Control'=>'public, max-age='.($statements===[] ? 300 : 3600),
        'Content-Type'=>'application/json',
    ]);
});

Route::get('/.well-known/apple-app-site-association', function (AppleAppLinkAssociation $association) {
    $details = $association->details();

    return response()->json(['applinks' => ['details' => $details]])
        ->header('Cache-Control', 'public, max-age='.($details === [] ? 300 : 3600));
});


Route::get('/account-deletion', [AccountDeletionWebController::class, 'show'])
    ->middleware('cache.headers:private;no_store')->name('account-deletion.show');
Route::post('/account-deletion/start', [AccountDeletionWebController::class, 'start'])
    ->middleware('throttle:5,60')
    ->name('account-deletion.start');
Route::post('/account-deletion/verify', [AccountDeletionWebController::class, 'verify'])
    ->middleware('throttle:10,1')
    ->name('account-deletion.verify');
Route::post('/account-deletion/confirm', [AccountDeletionWebController::class, 'confirm'])
    ->middleware('throttle:5,60')
    ->name('account-deletion.confirm');
