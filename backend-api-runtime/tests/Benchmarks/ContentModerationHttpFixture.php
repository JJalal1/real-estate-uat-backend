<?php

// Local synthetic HTTP load fixture. Never prints its token or application key.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AccountVerificationProfile;
use App\Models\ContentModerationCatalog;
use App\Models\ContentModerationRule;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$root = realpath((string) getenv('AQER_LOCAL_BENCH_ROOT'));
$database = realpath((string) config('database.connections.sqlite.database'));
$target = $argv[1] ?? '';
if (!app()->environment('testing') || getenv('AQER_LOCAL_MODERATION_BENCHMARK') !== '1'
    || DB::getDriverName() !== 'sqlite' || !$root || !$database
    || !str_starts_with($database, $root.DIRECTORY_SEPARATOR)
    || dirname($target) !== $root || file_exists($target)) {
    fwrite(STDERR, "Refusing a non-disposable moderation fixture.\n"); exit(2);
}
config(['database.connections.sqlite.busy_timeout' => 5000, 'database.connections.sqlite.journal_mode' => 'WAL',
    'database.connections.sqlite.synchronous' => 'NORMAL', 'logging.default' => 'null']);
Artisan::call('migrate:fresh', ['--force' => true]);
$actor = function (string $suffix): User {
    $user = User::query()->create(['name' => 'Synthetic local '.$suffix, 'email' => $suffix.'@local-moderation.invalid',
        'phone' => $suffix === 'owner' ? '+967700000001' : '+967700000002',
        'phone_verified_at' => now(), 'profile_completed_at' => now(), 'account_status' => 'active',
        'password' => Hash::make(bin2hex(random_bytes(32)))]);
    $user->roles()->attach(Role::query()->where('key', 'registered_user')->value('id'));
    return $user;
};
$owner = $actor('owner'); $sender = $actor('sender');
AccountVerificationProfile::query()->create(['user_id' => $owner->id, 'type' => 'broker', 'status' => 'approved',
    'reviewed_at' => now(), 'details' => ['governorate' => 'صنعاء', 'work_areas' => ['صنعاء']]]);
$property = Property::query()->create(['user_id' => $owner->id, 'title' => 'Synthetic local HTTP benchmark',
    'description' => 'عقار اصطناعي لاختبار محلي فقط', 'purpose' => 'sale', 'type' => 'apartment',
    'price' => 100000, 'currency' => 'YER', 'area_m2' => 100, 'bedrooms' => 3, 'bathrooms' => 2,
    'address' => 'عنوان اصطناعي', 'latitude' => 15.35, 'longitude' => 44.2,
    'status' => 'published', 'review_status' => 'approved', 'published_at' => now()]);
$token = bin2hex(random_bytes(40));
$sender->apiTokens()->create(['name' => 'local-synthetic-http', 'token_hash' => hash('sha256', $token),
    'token_prefix' => substr($token, 0, 12), 'expires_at' => now()->addHour(), 'last_used_at' => now()]);
$catalog = ContentModerationCatalog::query()->findOrFail(1); $surfaces = $catalog->surfaces; $surfaces['comment'] = true;
$catalog->forceFill(['surfaces' => $surfaces])->save();
DB::statement('PRAGMA wal_checkpoint(TRUNCATE)');
$oldMask = umask(0077);
$handle = fopen($target, 'x');
if ($handle === false) throw new RuntimeException('Could not create protected fixture manifest.');
chmod($target, 0600);
fwrite($handle, json_encode(['token' => $token, 'property_id' => $property->id,
    'rule_count' => ContentModerationRule::query()->where('enabled', true)->whereNull('archived_at')->count()], JSON_THROW_ON_ERROR));
fclose($handle); umask($oldMask);
DB::disconnect();
