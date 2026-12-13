<?php

namespace App\Services;

use App\Models\ListingEditorDraft;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AccountErasureService
{
    public function __construct(
        private readonly CloudAssetStorageService $storage,
        private readonly AuditLogService $audit,
        private readonly ListingMediaIntake $intake,
        private readonly CloudEventOutbox $events,
        private readonly PrivacyRetention $retention,
    ) {}

    public function erase(User $user, Request $request, ?string $verifiedDestination = null): array
    {
        return $this->eraseAccount($user, $request, verifiedDestination: $verifiedDestination);
    }

    public function eraseSupportManager(User $user): void
    {
        $this->eraseAccount($user, null, retireSupportManager: true);
    }

    private function eraseAccount(User $user, ?Request $request, bool $retireSupportManager = false, ?string $verifiedDestination = null): array
    {
        $staffRoles = [
            'super_admin',
            'platform_admin',
            'permissions_manager',
            'support_manager',
            'support_agent',
            'regions_manager',
            'content_moderator',
        ];
        $anonymizedEmail = sprintf(
            'deleted-%d-%s@deleted.invalid',
            $user->id,
            Str::lower(Str::random(16)),
        );

        [$verificationHeld, $receiptReference] = DB::transaction(function () use ($user, $request, $anonymizedEmail, $staffRoles, $retireSupportManager, $verifiedDestination): array {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $rights = app(ErasureCleanupRights::class);
            $verificationHeld = $this->retention->held('R03', $locked->id) || $this->retention->held('R06', $locked->id)
                || $this->retention->held('R08', $locked->id) || $rights->accountHasFinancialRecord($locked->id)
                || $rights->accountHasOpenCase($locked->id);
            $draftsHeld = $this->retention->held('R04', $locked->id) || $this->retention->held('R06', $locked->id);
            $draftsHeld = $draftsHeld || ($verificationHeld && ListingEditorDraft::query()->where('user_id', $locked->id)
                ->whereNotNull('payload->cleanup_documents')->exists());
            if ($locked->account_status === User::STATUS_DELETED) {
                return [$verificationHeld, DB::table('account_erasure_receipts')->where('user_id', $locked->id)->value('id')];
            }
            if ($verifiedDestination !== null
                && ! (($locked->phone_verified_at && $locked->phone === $verifiedDestination)
                    || ($locked->email_verified_at && $locked->email === $verifiedDestination))) {
                throw new ConflictHttpException('تغيرت وسيلة التحقق. أعد بدء طلب الحذف.');
            }
            if ($retireSupportManager) {
                if ($locked->is_platform_owner || !$locked->hasRole('support_manager')) {
                    throw new ConflictHttpException('الحذف مخصص لحسابات الدور المتقاعد، وحساب مالك المنصة محمي.');
                }
                app(SupportTaskService::class)->releaseRetiredAccountTasks($locked);
            } elseif ($locked->is_platform_owner || $locked->roles()->whereIn('key', $staffRoles)->exists()) {
                throw new ConflictHttpException('يجب نقل مهام وصلاحيات حساب الموظف قبل حذفه.');
            }

            // The editor also locks the account before writing a draft. Collect
            // its owned paths while holding that same lock, then remove the rows
            // before checking whether another draft or listing still uses a file.
            $draftPaths = [];
            $drafts = $draftsHeld ? [] : ListingEditorDraft::query()->where('user_id', $locked->id)
                ->lockForUpdate()->get(['id', 'images', 'payload']);
            foreach ($drafts as $draft) {
                if (($draft->payload['draft_kind'] ?? null) === 'retired') {
                    app(ListingEditorDraftService::class)->cleanRetiredMedia($draft);
                }
                foreach ($draft->images ?? [] as $path) {
                    if (! is_string($path) || ! str_starts_with($path, 'editor-drafts/'.$locked->id.'/')) {
                        throw new RuntimeException('Draft image ownership is inconsistent; erasure was not confirmed.');
                    }
                    $draftPaths[] = $path;
                }
            }

            $this->archiveListings($locked);
            $this->fencePendingAccountWork($locked);
            $this->deleteTransientData($locked, $draftsHeld);

            foreach (array_unique($draftPaths) as $path) {
                // Do not issue a successful erasure receipt after a provider
                // failure. A retry retains the draft paths through DB rollback;
                // already removed objects are safe to delete again idempotently.
                app(ListingImageService::class)->removeIfUnused($path, true);
            }
            if (! $verificationHeld) $this->purgeVerificationDocuments($locked);
            $professionalPhoto = trim((string) ($locked->public_professional_photo_path ?? ''));
            $photoHeld = $professionalPhoto !== '' && ($this->retention->held('R05', $locked->id)
                || $this->retention->held('R07', $locked->id) || $rights->accountHasOpenCase($locked->id));
            if ($professionalPhoto !== '' && !$photoHeld && !User::query()->where('id', '<>', $locked->id)
                ->where('public_professional_photo_path', $professionalPhoto)->exists()
                && !DB::table('privacy_erasure_cleanup_work')->where('protected_asset_path', $professionalPhoto)->exists()) {
                app(ProfessionalPhotoService::class)->remove($professionalPhoto);
            }

            DB::table('user_role')->where('user_id', $locked->id)->delete();
            DB::table('user_permission_overrides')->where('user_id', $locked->id)->delete();

            $this->eraseSharedContactSnapshots($locked);
            if (!$this->retention->held('R07', $locked->id) && !$this->retention->held('R08', $locked->id)) {
                DB::table('support_cases')->where('requester_user_id', $locked->id)
                    ->update(['requester_name_snapshot' => null, 'requester_email_snapshot' => null]);
                DB::table('support_tasks')->where('requester_user_id', $locked->id)->update(['requester_name_snapshot' => null]);
            }
            if ($retireSupportManager) {
                DB::table('support_task_events')->where('actor_user_id', $locked->id)
                    ->update(['actor_name_snapshot' => null]);
            }

            $locked->forceFill([
                'name' => 'مستخدم محذوف',
                'email' => $anonymizedEmail,
                'email_verified_at' => null,
                'phone' => null,
                'phone_verified_at' => null,
                'password' => Hash::make(Str::random(96)),
                'remember_token' => null,
                'account_type' => User::ACCOUNT_TYPE_REGULAR,
                'identity_policy_version' => 0,
                'account_status' => User::STATUS_DELETED,
                'last_login_at' => null,
                'profile_completed_at' => null,
                'broker_verification_status' => User::BROKER_VERIFICATION_NOT_REQUIRED,
                'broker_verification_submitted_at' => null,
                'broker_verified_at' => null,
                'broker_verified_by_user_id' => null,
                'broker_verification_note' => null,
                'broker_enrolled_at' => null,
                'draft_restart_us' => null,
                'marketplace_governorate' => null,
                'marketplace_is_office' => null,
                'marketplace_office_name' => null,
                'support_publication_hold_case_id' => null,
                'public_professional_bio' => null,
                'public_professional_photo_path' => null,
            ])->save();

            $reference = (string) Str::uuid();
            DB::table('account_erasure_receipts')->insert([
                'id'=>$reference, 'user_id'=>$locked->id, 'erased_at'=>now(),
            ]);
            if ($photoHeld) app(ErasureCleanup::class)->recordHeldProfessionalPhoto($reference, $professionalPhoto);

            $this->audit->record(
                $locked,
                $retireSupportManager ? 'account.support_manager_erased' : 'account.erased',
                $locked,
                ['retained_records' => ['financial', 'contracts', 'audit', 'shared_messages']],
                $request,
                $locked->id,
            );

            return [$verificationHeld, $reference];
        });

        return [
            'account_deleted' => true,
            'receipt_reference' => $receiptReference,
            'access_revoked' => true,
            'personal_identity_erased' => true,
            'public_listings_archived' => true,
            'verification_documents_held' => $verificationHeld,
            'retained_for_integrity' => ['financial_records', 'contracts', 'audit_history', 'shared_messages'],
        ];
    }

    /** Called inside the account lock after category, case and financial checks. */
    public function purgeVerificationDocuments(User $user): int
    {
        $paths = $this->verificationPaths($user);
        $removed = 0;
        foreach ($paths as $path) {
            $anotherProfile = DB::table('account_verification_documents as document')
                ->join('account_verification_profiles as profile', 'profile.id', '=', 'document.profile_id')
                ->where('document.path', $path)->where('profile.user_id', '<>', $user->id)->exists();
            $anotherBroker = DB::table('broker_verification_documents')->where('path', $path)
                ->where('user_id', '<>', $user->id)->exists();
            if ($anotherProfile || $anotherBroker) continue;
            $this->storage->deletePrivate($path);
            $removed++;
        }
        DB::table('account_verification_profiles')->where('user_id', $user->id)->delete();
        DB::table('broker_verification_documents')->where('user_id', $user->id)->delete();

        return $removed;
    }

    private function verificationPaths(User $user): array
    {
        $paths = [];
        if (Schema::hasTable('account_verification_profiles')) {
            $profileId = DB::table('account_verification_profiles')->where('user_id', $user->id)->value('id');
            if ($profileId && Schema::hasTable('account_verification_documents')) {
                $paths = array_merge($paths, DB::table('account_verification_documents')
                    ->where('profile_id', $profileId)->pluck('path')->filter()->all());
            }
        }
        if (Schema::hasTable('broker_verification_documents')) {
            $paths = array_merge($paths, DB::table('broker_verification_documents')
                ->where('user_id', $user->id)->pluck('path')->filter()->all());
        }
        return array_values(array_unique(array_filter($paths, 'is_string')));
    }

    private function eraseSharedContactSnapshots(User $user): void
    {
        $anonymous = 'مستخدم محذوف';
        DB::table('message_thread_participants')->where('user_id', $user->id)->update(['user_name_snapshot' => $anonymous]);
        DB::table('private_messages')->where('sender_user_id', $user->id)->update(['sender_name_snapshot' => null]);
        DB::table('conversation_reports')->where('reporter_user_id', $user->id)->update(['reporter_name_snapshot' => $anonymous]);
        DB::table('conversation_reports')->where('resolved_by_user_id', $user->id)->update(['resolved_by_name_snapshot' => null]);
        DB::table('listing_broker_verifications')->where('requested_by_user_id', $user->id)->update(['requested_by_name_snapshot' => null]);
        DB::table('listing_broker_verifications')->where('broker_user_id', $user->id)->update(['broker_name_snapshot' => null]);

        $staffThreads = DB::table('support_staff_threads')->where('manager_user_id', $user->id)
            ->orWhere('recipient_user_id', $user->id)->select('id');
        DB::table('user_notifications')->where('entity_type', 'support_staff_thread')->whereIn('entity_id', $staffThreads)->delete();

        // A private thread connects two users. Only the other participant received the sender's notification.
        $threads = DB::table('message_thread_participants')->where('user_id', $user->id)->select('thread_id');
        $notices = DB::table('user_notifications')->where('entity_type', 'message_thread')
            ->where('user_id', '<>', $user->id)->whereIn('entity_id', $threads);
        (clone $notices)->where('type', 'message_received')->update(['title' => 'رسالة جديدة']);
        (clone $notices)->where('type', 'external_call_started')->update(['body' => 'بدأ اتصال هاتفي بخصوص الإعلان.']);
    }

    private function archiveListings(User $user): void
    {
        if (! Schema::hasTable('properties')) return;
        DB::table('properties')->where('user_id', $user->id)->update([
            'status' => 'archived',
            'contact_phone' => null,
            'contact_whatsapp' => null,
            'ownership_document_type' => null,
            'document_owner_name' => null,
            'owner_relationship_type' => null,
            'owner_relationship_note' => null,
            'availability_event_id' => null,
            'updated_at' => now(),
        ]);
    }

    private function fencePendingAccountWork(User $user): void
    {
        $this->intake->retireForAccount($user);
        app(ListingVideoIntake::class)->retireAccount($user);
        app(PropertySemanticIndex::class)->forgetOwner($user->id);
        $this->events->cancelFor(AvailabilityReminderSchedule::EVENT, 'owner_id', [$user->id]);
        $this->events->cancelFor('push.deliver', 'device_id', DB::table('user_push_devices')->where('user_id', $user->id)->pluck('id')->all());
    }

    private function deleteTransientData(User $user, bool $draftsHeld): void
    {
        $simple = [
            'api_tokens' => ['user_id'],
            'sessions' => ['user_id'],
            'verification_challenges' => ['user_id'],
            'listing_editor_drafts' => ['user_id'],
            'property_favorites' => ['user_id'],
            'saved_property_searches' => ['user_id'],
            'user_notifications' => ['user_id'],
            'user_notification_preferences' => ['user_id'],
            'user_push_devices' => ['user_id'],
            'broker_customer_followups' => ['user_id'],
            'support_team_members' => ['user_id'],
            'ai_review_eligibilities' => ['user_id'],
        ];

        foreach ($simple as $table => $columns) {
            if ($draftsHeld && $table === 'listing_editor_drafts') continue;
            if (! Schema::hasTable($table)) continue;
            $query = DB::table($table);
            foreach ($columns as $column) $query->where($column, $user->id);
            $query->delete();
        }

        if (Schema::hasTable('user_messaging_blocks')) {
            DB::table('user_messaging_blocks')
                ->where('user_id', $user->id)
                ->orWhere('blocked_user_id', $user->id)
                ->delete();
        }
        if (Schema::hasTable('listing_comments')) {
            DB::table('listing_comments')->where('author_user_id', $user->id)->delete();
        }
        if (Schema::hasTable('advertiser_ratings')) {
            DB::table('advertiser_ratings')->where('rater_user_id', $user->id)->delete();
        }
        if (Schema::hasTable('password_reset_tokens')) {
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        }

        // Keep approval receipts (R09) and AI consent decisions (R11) for the
        // approved audit and claims purposes. Unreported AI-answer references
        // have no case to preserve and cannot be used after erasure.
        if (!$this->retention->held('R11', $user->id)) {
            DB::table('ai_answer_receipts')->where('user_id', $user->id)->whereNull('support_case_id')->delete();
        }
    }
}
