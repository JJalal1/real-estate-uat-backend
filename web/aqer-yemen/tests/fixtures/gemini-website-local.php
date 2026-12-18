<?php

use Illuminate\Contracts\Console\Kernel as Console;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\GeminiWebsiteFixture as Fixture;

$backend = dirname(__DIR__, 4).'/backend-api-runtime';
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$seed = PHP_SAPI === 'cli';
$kernel = $app->make($seed ? Console::class : HttpKernel::class);
$kernel->bootstrap();

$root = realpath((string) getenv('AQARI_LOCAL_GEMINI_ROOT'));
$db = realpath((string) config('database.connections.sqlite.database'));
$origin = (string) getenv('AQARI_LOCAL_GEMINI_ORIGIN');
if (! $root || ! $db || dirname($db) !== $root || ! $app->environment('testing')
    || config('database.default') !== 'sqlite' || config('database.connections.sqlite.url')
    || preg_match('#\Ahttps://127\.0\.0\.1:[0-9]{1,5}\z#', $origin) !== 1) {
    throw new RuntimeException('The Gemini Web fixture requires a disposable local database and HTTPS origin.');
}

Fixture::configure($origin);
config(['gemini.provider_stream' => true]);
Fixture::fake(
    fn () => trim((string) @file_get_contents($root.'/provider-mode')),
    fn (string $task) => file_put_contents($root.'/transfers', $task."\n", FILE_APPEND | LOCK_EX),
);

if ($seed) {
    if (Artisan::call('migrate', ['--force' => true]) !== 0) throw new RuntimeException('Test migration failed.');
    $first = Fixture::account(1);
    $second = Fixture::account(2);
    $indexed = Fixture::property($second);
    $indexed->update(['title' => 'شقة الشرفة الواسعة', 'published_at' => now()->subHour()]);
    Fixture::index($indexed);
    // The indexed listing sits beyond the visible exact result page.
    for ($number = 1; $number <= 52; $number++) {
        $ordinary = Fixture::property($second);
        $ordinary->update(['title' => 'عقار عادي في حدة '.$number]);
    }
    $draft = Fixture::property($first, false);
    $draft->update(['bedrooms' => 1, 'parking_spaces' => 2, 'has_parking' => true, 'section_elevator' => false]);
    echo json_encode(['first' => $first->id, 'second' => $second->id, 'indexed' => $indexed->id,
        'ordinary' => $ordinary->id, 'draft' => $draft->id], JSON_THROW_ON_ERROR);
    return;
}

$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
