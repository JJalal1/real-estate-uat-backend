<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class CheckStoreReviewer extends Command
{
    protected $signature = 'store:check-reviewer {user-id : Database ID of an approved test account} {--publisher}';
    protected $description = 'Verify an existing review account and its effective access without issuing credentials';

    public function handle(): int
    {
        $id = (string) $this->argument('user-id');
        if (!ctype_digit($id) || (int) $id < 1) return self::FAILURE;
        $account = User::query()->with('roles')->find((int) $id);
        if (! $account || $account->account_status !== User::STATUS_ACTIVE || $account->supportAccountRestriction()
            || ($account->phone_verified_at === null && $account->email_verified_at === null)) {
            $this->error('The account must have an active, verified sign-in channel.');
            return self::FAILURE;
        }

        $allowed = ['listings.verify_local'];
        if ($account->is_platform_owner || ! in_array('registered_user', $account->roleKeys(), true)
            || array_diff($account->roleKeys(), ['registered_user', 'broker'])
            || array_diff($account->effectivePermissionKeys(), $allowed)
            || $account->permissionOverrides()->where('effect', 'allow')->exists()) {
            $this->error('The account has roles or permissions outside the review scope.');
            return self::FAILURE;
        }
        if ($this->option('publisher') && ! $account->canCreateListings()) {
            $this->error('The account does not meet the normal publishing conditions.');
            return self::FAILURE;
        }
        $this->info('Account access is within the store review scope.');

        return self::SUCCESS;
    }
}
