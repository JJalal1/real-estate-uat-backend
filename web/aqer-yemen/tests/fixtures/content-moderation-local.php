<?php

// Disposable fixture for the real Website -> Laravel moderation test.
use App\Models\AccountVerificationProfile;
use App\Models\BrokerDealOutcome;
use App\Models\ContentModerationCatalog;
use App\Models\ContentModerationRule;
use App\Models\MessageThread;
use App\Models\Permission;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use App\Services\ContentModeration\CatalogDefaults;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

$backend = dirname(__DIR__, 4).'/backend-api-runtime';
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$root = realpath((string) getenv('AQER_LOCAL_BENCH_ROOT'));
$database = realpath((string) config('database.connections.sqlite.database'));
if (!app()->environment('testing') || getenv('AQER_LOCAL_MODERATION_BENCHMARK') !== '1'
    || DB::getDriverName() !== 'sqlite' || !$root || !$database || dirname($database) !== $root) {
    throw new RuntimeException('Expected a disposable local database.');
}
config(['logging.default' => 'null']);
if (Artisan::call('migrate:fresh', ['--force' => true]) !== 0) {
    throw new RuntimeException('Unable to prepare disposable local database.');
}

$actor = static function (int $suffix, array $permissions = []): User {
    $user = User::create(['name' => 'حساب اختبار اصطناعي '.$suffix, 'email' => 'synthetic-'.$suffix.'@example.test',
        'phone' => '+96777000000'.$suffix, 'phone_verified_at' => now(), 'profile_completed_at' => now(),
        'account_status' => User::STATUS_ACTIVE, 'password' => Hash::make(bin2hex(random_bytes(32)))]);
    $user->roles()->attach(Role::where('key', 'registered_user')->value('id'));
    foreach ($permissions as $permission) {
        $user->permissionOverrides()->create(['permission_id' => Permission::where('key', $permission)->value('id'), 'effect' => 'allow']);
    }
    return $user;
};

$author = $actor(1);
$owner = $actor(2);
$reviewer = $actor(3, ['content.moderate']);
$manager = $actor(4, ['content.moderate', 'settings.manage', 'support.handle_reports']);
foreach ([$author, $owner] as $user) {
    AccountVerificationProfile::create(['user_id' => $user->id, 'type' => 'broker', 'status' => 'approved',
        'details' => ['governorate' => 'صنعاء', 'work_areas' => ['صنعاء']], 'reviewed_at' => now()]);
}

$fields = ['type' => 'apartment', 'purpose' => 'sale', 'title' => 'عقار محلي اصطناعي', 'description' => 'وصف عقار محلي',
    'address' => 'حي اصطناعي', 'governorate_name' => 'صنعاء', 'latitude' => 15.3694, 'longitude' => 44.191,
    'bedrooms' => 3, 'bathrooms' => 2, 'floor_number' => '1', 'area_m2' => 100, 'price' => 100000,
    'currency' => 'YER', 'contact_phone' => '+967770000002'];
$published = Property::create($fields + [
    'user_id' => $owner->id, 'status' => 'published', 'review_status' => 'approved', 'published_at' => now(),
]);
$draft = Property::create($fields + ['user_id' => $author->id, 'status' => 'draft', 'review_status' => 'draft']);
$thread = MessageThread::create(['property_id' => $published->id, 'started_by_user_id' => $author->id,
    'conversation_key' => 'web-moderation-fixture']);
BrokerDealOutcome::create(['reference' => 'WEB-CM-LOCAL-1', 'property_id' => $published->id, 'message_thread_id' => $thread->id,
    'advertiser_user_id' => $owner->id, 'customer_user_id' => $author->id, 'status' => 'confirmed',
    'transaction_type' => 'sale', 'basis_amount' => $published->price, 'currency' => 'YER', 'snapshot' => [],
    'confirmed_at' => now(), 'advertiser_confirmed_at' => now(), 'customer_confirmed_at' => now()]);

foreach (['fixturemask' => 'insults', 'fixtureblock' => 'sexual', 'fixturereview' => 'harassment', 'fixturepersonal' => 'personal_data'] as $pattern => $category) {
    ContentModerationRule::create(['key' => $pattern, 'kind' => 'literal', 'category' => $category, 'pattern' => $pattern,
        'language' => 'en', 'surfaces' => [], 'enabled' => true, 'evasion' => false]);
}
ContentModerationCatalog::query()->whereKey(1)->update([
    'revision' => 2, 'surfaces' => array_fill_keys(array_keys(CatalogDefaults::LABELS), true), 'policies' => CatalogDefaults::policies(),
]);
echo json_encode(['property' => $published->id, 'draft' => $draft->id, 'owner' => $owner->id], JSON_THROW_ON_ERROR);
