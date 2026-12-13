<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PrivacyRetention;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ManagePrivacyHold extends Command
{
    protected $signature = 'privacy:hold {user : Internal account ID} {category : R01 through R14}
        {--authority= : Approved case or release reference} {--release= : Existing hold ID}';
    protected $description = 'Place or release an authorized privacy hold with an auditable reference';

    public function handle(): int
    {
        $user = filter_var($this->argument('user'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $category = (string) $this->argument('category');
        $authority = trim((string) $this->option('authority'));
        $release = $this->option('release');
        if (!$user || !isset(PrivacyRetention::CATEGORIES[$category]) || $authority === '' || mb_strlen($authority) > 120
            || ($release !== null && !filter_var($release, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            $this->error('Provide a valid account, category and approval reference.');
            return self::FAILURE;
        }

        $changed = DB::transaction(function () use ($user, $category, $authority, $release): ?int {
            // The same account lock serializes retention work and the hold.
            if (!User::query()->lockForUpdate()->find($user)) return null;
            // Existing intake workers lock their own rows but cannot write the
            // account. Order the hold after any in-flight object removal.
            if (in_array($category, ['R04', 'R14'], true)) {
                DB::table('listing_media_uploads')->where('actor_id', $user)->orderBy('id')->lockForUpdate()->get(['id']);
            }
            if (in_array($category, ['R04', 'R05', 'R07', 'R14'], true)) {
                DB::table('listing_videos')->where('actor_id', $user)->orderBy('id')->lockForUpdate()->get(['id']);
            }
            $holds = DB::table('privacy_retention_holds')->where('user_id', $user)->where('category', $category);
            if ($release !== null) {
                $hold = $holds->where('id', (int) $release)->first();
                if (!$hold) return null;
                if ($hold->released_at) return $hold->release_authority_reference === $authority ? (int) $hold->id : null;
                $holds->update(['released_at' => now(), 'release_authority_reference' => $authority]);
                return (int) $hold->id;
            }

            $existing = $holds->where('authority_reference', $authority)->whereNull('released_at')->value('id');
            if ($existing) return (int) $existing;

            return (int) DB::table('privacy_retention_holds')->insertGetId([
                'user_id' => $user, 'category' => $category, 'authority_reference' => $authority, 'placed_at' => now(),
            ]);
        });
        if (!$changed) {
            $this->error('The specified account or hold is unavailable.');
            return self::FAILURE;
        }
        $this->info('Recorded privacy hold '.$changed.'.');

        return self::SUCCESS;
    }
}
