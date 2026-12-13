<?php

use App\Models\Property;
use App\Http\Controllers\AccountDeletionWebController;
use App\Http\Controllers\LegalDocumentsController;
use App\Services\AppleAppLinkAssociation;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/legal', [LegalDocumentsController::class, 'index']);
Route::get('/legal/{key}', [LegalDocumentsController::class, 'current'])->where('key', '[a-z-]+');
Route::get('/legal/{key}/{version}', [LegalDocumentsController::class, 'show'])
    ->where(['key' => '[a-z-]+', 'version' => '[A-Za-z0-9][A-Za-z0-9._-]{0,79}']);

Route::get('/l/properties/{property}', function (string $property) {
    $listing = Property::query()->publiclyVisible()->findOrFail($property);

    return response()
        ->view('property-link', ['property' => $listing])
        ->header('Cache-Control', 'no-store');
})->whereNumber('property');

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
