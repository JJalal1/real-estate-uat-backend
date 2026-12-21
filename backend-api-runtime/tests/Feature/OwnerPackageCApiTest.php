<?php

namespace Tests\Feature;

use App\Models\AccountVerificationProfile;
use App\Models\AdvertiserRating;
use App\Models\BrokerDealOutcome;
use App\Models\Property;
use App\Models\PropertyPlatformReceivable;
use App\Models\PropertySaiTerm;
use App\Models\Role;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OwnerPackageCApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->travelTo(now('Asia/Aden')->setDate(2026, 12, 10)->setTime(12, 0)->utc());
        config(['background.reminders_via_scheduler' => true]);
    }

    public function test_owner_reduces_a_published_price_using_the_existing_sai_rate(): void
    {
        [$owner, $headers] = $this->actor('price-owner', true);
        [, $other] = $this->actor('price-other', true);
        $listing = $this->listing($owner);
        $term = $listing->currentSaiTerm->replicate();
        $term->fill(['version' => 2, 'requested_broker_rate_percent' => 5, 'sai_rate_percent' => 5])->save();
        $listing->forceFill(['current_sai_term_id' => $term->id])->saveQuietly();
        $url = "/api/properties/{$listing->id}/price-reduction";
        $save = ['new_price' => 90000, 'expected_price' => 100000, 'expected_sai_term_id' => $term->id];

        $this->withHeaders($other)->patchJson($url, $save)->assertForbidden();
        foreach ([null, -1, 0, 100000, 110000, 'invalid', '95000.001'] as $invalid) {
            $this->withHeaders($headers)->postJson("$url/quote", ['new_price' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors(['new_price']);
        }
        $this->withHeaders($headers)->postJson("$url/quote", ['new_price' => 90000])
            ->assertOk()->assertJsonPath('data.before.total_sai', 5000)
            ->assertJsonPath('data.before.platform_share', 500)
            ->assertJsonPath('data.after.total_sai', 4500)
            ->assertJsonPath('data.after.platform_share', 450);
        $this->assertSame(100000.0, $listing->fresh()->price);

        $this->withHeaders($headers)->patchJson($url, $save)
            ->assertOk()->assertJsonPath('data.price', 90000)
            ->assertJsonPath('data.previous_price', 100000)
            ->assertJsonPath('data.status', 'published');
        $this->getJson("/api/properties/{$listing->id}")->assertOk()
            ->assertJsonPath('data.previous_price', 100000);
        $this->getJson('/api/properties?per_page=10')->assertOk()->assertJsonPath('data.0.previous_price', 100000);
        $this->withHeaders($other)->putJson("/api/properties/{$listing->id}/favorite")->assertOk();
        $this->getJson('/api/favorites')->assertOk()->assertJsonPath('data.0.property.previous_price', 100000)
            ->assertJsonMissingPath('data.0.property.latest_price_event');
        $this->withHeaders($headers)->patchJson($url, $save)->assertConflict();
        $this->assertSame(90000.0, $listing->fresh()->price);
        $this->assertSame($term->id, $listing->fresh()->current_sai_term_id);
        $this->assertDatabaseCount('property_platform_receivables', 0);
    }

    public function test_rental_reduction_retains_the_advance_and_tracks_the_immediately_previous_rent(): void
    {
        [$owner, $headers] = $this->actor('rent-price', true);
        $listing = $this->listing($owner, 'rent');
        $listing->forceFill(['advance_months' => 3, 'price' => 300000])->saveQuietly();
        $url = "/api/properties/{$listing->id}/price-reduction";

        foreach ([[100000, 90000], [90000, 80000], [80000, 70000]] as [$previous, $next]) {
            $this->withHeaders($headers)->postJson("$url/quote", ['new_price' => $next])->assertOk()
                ->assertJsonPath('data.current_price', $previous)->assertJsonPath('data.new_price', $next);
            $this->withHeaders($headers)->patchJson($url, [
                'new_price' => $next,
                'expected_price' => $previous,
                'expected_sai_term_id' => $listing->current_sai_term_id,
            ])->assertOk()->assertJsonPath('data.previous_price', $previous)
                ->assertJsonPath('data.monthly_rent', $next);
        }
        $listing->refresh();
        $this->assertSame(210000.0, $listing->price);
        $this->assertSame(3, $listing->advance_months);
        $this->assertSame('approved', $listing->review_status);
    }

    public function test_returning_to_a_discounted_price_after_an_edit_does_not_restore_an_old_discount(): void
    {
        [$owner, $headers] = $this->actor('price-edit-history', true);
        $listing = $this->listing($owner);
        $url = "/api/properties/{$listing->id}";
        $this->withHeaders($headers)->patchJson("$url/price-reduction", [
            'new_price' => 90000,
            'expected_price' => 100000,
            'expected_sai_term_id' => $listing->current_sai_term_id,
        ])->assertOk()->assertJsonPath('data.previous_price', 100000);

        $this->postJson($url, ['title' => 'عنوان معدّل'])->assertOk()->assertJsonPath('data.previous_price', 100000);
        $this->postJson($url, ['price' => 95000])->assertOk()->assertJsonPath('data.previous_price', null);
        $this->postJson($url, ['price' => 90000])->assertOk()->assertJsonPath('data.previous_price', null);
        $this->getJson($url)->assertOk()->assertJsonPath('data.previous_price', null);
        $this->assertDatabaseHas('audit_logs', ['subject_id' => $listing->id, 'action' => Property::PRICE_REDUCED]);
        $this->assertDatabaseHas('audit_logs', ['subject_id' => $listing->id, 'action' => Property::PRICE_EDITED]);
    }

    public function test_all_paid_due_reminders_disappear_only_after_support_confirmation_without_erasing_history(): void
    {
        [$broker, $headers] = $this->actor('notice-broker', true);
        [$buyer, $customer] = $this->actor('notice-buyer');
        [$reviewer, $support] = $this->actor('notice-support');
        $reviewer->forceFill(['is_platform_owner' => true])->saveQuietly();
        $paidListing = $this->listing($broker);
        $openListing = $this->listing($broker);
        foreach ([$paidListing, $openListing] as $property) {
            $thread = $this->conversation($customer, $property);
            $this->withHeaders($headers)->postJson("/api/broker/customers/$thread/completed-deal")
                ->assertCreated()->assertJsonPath('data.status', 'confirmed');
        }
        $due = PropertyPlatformReceivable::query()->where('property_id', $paidListing->id)->sole();
        $otherDue = PropertyPlatformReceivable::query()->where('property_id', $openListing->id)->sole();
        $paidNotices = collect(range(1, 3))->map(fn ($i) => $this->notice($broker, $due->id, ['created_at' => now()->subDays($i)]));
        $readNotice = $this->notice($broker, $due->id, ['read_at' => now(), 'created_at' => now()->subDays(4)]);
        $openNotice = $this->notice($broker, $otherDue->id);
        $reply = $this->notice($broker, $due->id, ['type' => 'support_case_reply', 'entity_type' => 'support_case', 'title' => 'رد جديد من الدعم']);
        $this->assertVisibleNotices($headers, [...$paidNotices->pluck('id'), $readNotice->id, $openNotice->id, $reply->id]);

        $method = DB::table('property_payment_methods')->where('key', 'jeeb')->value('id');
        $payment = $this->withHeaders($headers)->postJson("/api/finance/receivables/{$due->id}/payments", ['payment_method_id' => $method])
            ->assertCreated()->json('data.id');
        $this->post("/api/finance/payments/$payment/proof", ['proof' => UploadedFile::fake()->image('synthetic-proof.png')])
            ->assertOk()->assertJsonPath('data.status', 'proof_submitted');
        $this->assertVisibleNotices($headers, $paidNotices->pluck('id')->all());

        $this->withHeaders($support)->postJson("/api/admin/finance/payments/$payment/review", ['decision' => 'confirm'])
            ->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->withHeaders($headers)->getJson("/api/finance/receivables/{$due->id}")->assertOk()
            ->assertJsonPath('data.receivable.status', 'paid')->assertJsonPath('data.receivable.remaining_amount', 0);
        $hiddenIds = [...$paidNotices->pluck('id'), $readNotice->id];
        foreach (['/api/notifications', '/api/notifications?platform_history=1', '/api/notifications?platform_history=1&unread_only=1'] as $url) {
            $response = $this->withHeaders($headers)->getJson($url)->assertOk();
            $ids = array_column($response->json('data'), 'id');
            foreach ($hiddenIds as $id) $this->assertNotContains($id, $ids);
            $this->assertContains($openNotice->id, $ids);
            $this->assertContains($reply->id, $ids);
        }
        $expectedUnread = UserNotification::query()->where('user_id', $broker->id)->whereNull('read_at')->whereNotIn('id', $hiddenIds)->count();
        $this->getJson('/api/notifications/unread-count')->assertOk()->assertJsonPath('data.count', $expectedUnread);
        $this->assertSame(4, UserNotification::query()->whereIn('id', $hiddenIds)->count());
        $this->assertNull($paidNotices->first()->fresh()->read_at);
        $this->assertDatabaseHas('property_platform_receivables', ['id' => $otherDue->id, 'amount_paid' => 0]);
        $this->assertDatabaseHas('property_payments', ['id' => $payment, 'status' => 'confirmed']);
        $this->assertGreaterThan(0, DB::table('property_payment_allocations')->where('property_payment_id', $payment)->count());
        $this->assertGreaterThan(0, DB::table('property_financial_ledger_lines')->count());
    }

    public function test_partial_payment_or_unconfirmed_status_keeps_reminders_and_other_accounts_cannot_read_them(): void
    {
        [$broker, $headers] = $this->actor('partial-broker', true);
        [, $buyer] = $this->actor('partial-buyer');
        [, $other] = $this->actor('partial-other', true);
        $property = $this->listing($broker);
        $thread = $this->conversation($buyer, $property);
        $this->withHeaders($headers)->postJson("/api/broker/customers/$thread/completed-deal")->assertCreated();
        $due = PropertyPlatformReceivable::query()->where('property_id', $property->id)->sole();
        $notice = $this->notice($broker, $due->id);
        foreach ([['open', 10], ['under_review', 10], ['paid', 10], ['open', $due->amount_total]] as [$status, $amount]) {
            $due->forceFill(['status' => $status, 'amount_paid' => $amount])->save();
            $this->assertVisibleNotices($headers, [$notice->id]);
        }
        $this->withHeaders($other)->getJson('/api/notifications?platform_history=1')->assertOk()->assertJsonCount(0, 'data');
        $this->flushHeaders()->getJson('/api/notifications')->assertUnauthorized();
    }

    public function test_completed_collection_includes_historical_sales_and_rentals_without_mutating_them(): void
    {
        [$broker, $headers] = $this->actor('completed-broker', true);
        [$other, $otherHeaders] = $this->actor('completed-other', true);
        $sale = $this->listing($broker);
        $rent = $this->listing($broker, 'rent');
        $active = $this->listing($broker);
        $foreign = $this->listing($other);
        foreach ([[$sale, 'sold'], [$rent, 'rented'], [$foreign, 'sold']] as [$property, $state]) {
            $property->forceFill(['availability_status' => $state, 'created_at' => now()->subMonths(4), 'updated_at' => now()->subMonths(3)])->saveQuietly();
        }
        $snapshots = [$sale->fresh()->toArray(), $rent->fresh()->toArray()];
        $this->withHeaders($headers)->getJson('/api/properties/mine/list?view=workspace&collection=active')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $active->id)->assertJsonPath('meta.collection', 'active');
        $this->getJson('/api/properties/mine/list?view=workspace&collection=completed')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.availability_status', 'rented')->assertJsonPath('data.0.can_edit', false)
            ->assertJsonPath('data.0.can_delete', false);
        foreach ([['sold', $sale], ['rented', $rent]] as [$state, $property]) {
            $this->getJson('/api/properties/mine/list?collection=completed&completion='.$state)->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $property->id);
        }
        $this->getJson('/api/properties/mine/list?collection=all')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/properties/mine/list')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.collection', 'all');
        $this->getJson('/api/properties/mine/list?completion=sold')->assertUnprocessable()->assertJsonValidationErrors('completion');
        $this->getJson('/api/properties/mine/list?collection=unknown')->assertUnprocessable()->assertJsonValidationErrors('collection');
        $this->getJson('/api/broker/workspace')->assertOk()->assertJsonPath('data.achievements.completed_properties_count', 2);
        $this->withHeaders($otherHeaders)->getJson('/api/properties/mine/list?collection=completed')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $foreign->id);
        $this->assertSame($snapshots, [$sale->fresh()->toArray(), $rent->fresh()->toArray()]);
        $this->withHeaders($headers)->postJson('/api/broker/listings/availability', ['property_ids' => [$active->id], 'state' => 'sold'])->assertOk();
        $this->getJson('/api/properties/mine/list?collection=active')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/properties/mine/list?collection=completed&completion=sold')->assertOk()->assertJsonCount(2, 'data');
        $this->assertDatabaseCount('property_platform_receivables', 0);
    }

    public function test_first_confirmed_deal_uses_confirmation_time_and_only_the_current_advertiser(): void
    {
        [$broker, $headers] = $this->actor('first-broker', true);
        [, $buyer] = $this->actor('first-buyer');
        [$other, $otherHeaders] = $this->actor('first-other', true);
        $ids = [];
        foreach ([$broker, $broker, $other] as $i => $advertiser) {
            $thread = $this->conversation($buyer, $this->listing($advertiser));
            $id = $this->withHeaders($i === 2 ? $otherHeaders : $headers)->postJson("/api/broker/customers/$thread/completed-deal")
                ->assertCreated()->json('data.id');
            DB::table('broker_deal_outcomes')->where('id', $id)->update(['confirmed_at' => now()->subDays($i + 1)]);
            $ids[] = $id;
        }
        $this->withHeaders($headers)->getJson('/api/broker/workspace')->assertOk()
            ->assertJsonPath('data.achievements.first_confirmed_deal', true)
            ->assertJsonPath('data.achievements.first_confirmed_deal_id', $ids[1]);
        $this->getJson('/api/broker/deals/'.$ids[1])->assertOk()->assertJsonPath('data.id', $ids[1]);
        $this->getJson('/api/broker/deals/'.$ids[2])->assertNotFound();
    }

    public function test_ratings_destination_returns_only_visible_confirmed_customers_and_empty_state(): void
    {
        [$broker, $headers] = $this->actor('ratings-broker', true);
        [$other, $otherHeaders] = $this->actor('ratings-other', true);
        $this->withHeaders($headers)->getJson('/api/broker/achievements/ratings')->assertOk()
            ->assertJsonPath('data.count', 0)->assertJsonPath('data.average', 0)->assertJsonCount(0, 'data.latest');
        foreach ([5, 3, 1] as $i => $score) {
            [$buyer, $customer] = $this->actor('ratings-buyer-'.$i);
            $property = $this->listing($broker);
            $thread = $this->conversation($customer, $property);
            $this->withHeaders($headers)->postJson("/api/broker/customers/$thread/completed-deal")->assertCreated();
            $this->withHeaders($customer)->putJson('/api/advertisers/'.$broker->id.'/rating', ['rating' => $score, 'comment' => 'تقييم تجريبي '.$i])
                ->assertCreated();
            if ($i === 2) AdvertiserRating::query()->where('rater_user_id', $buyer->id)->update(['status' => 'hidden']);
        }
        $this->withHeaders($headers)->getJson('/api/broker/achievements/ratings')->assertOk()
            ->assertJsonPath('data.count', 2)->assertJsonPath('data.average', 4)
            ->assertJsonCount(2, 'data.latest')->assertJsonPath('data.latest.0.comment', 'تقييم تجريبي 1')
            ->assertJsonMissingPath('data.latest.0.rater_user_id');
        $this->withHeaders($otherHeaders)->getJson('/api/broker/achievements/ratings')->assertOk()->assertJsonCount(0, 'data.latest');
        $this->flushHeaders()->getJson('/api/broker/achievements/ratings')->assertUnauthorized();
    }

    public function test_inquiries_destination_uses_the_same_month_and_actual_customer_messages_without_marking_read(): void
    {
        [$broker, $headers] = $this->actor('inquiries-broker', true);
        [$buyer, $customer] = $this->actor('inquiries-buyer');
        [$other, $otherHeaders] = $this->actor('inquiries-other', true);
        $inMonth = $this->conversation($customer, $this->listing($broker));
        $old = $this->conversation($customer, $this->listing($broker));
        $calls = $this->conversation($customer, $this->listing($broker));
        $foreign = $this->conversation($customer, $this->listing($other));
        $start = now('Asia/Aden')->startOfMonth()->utc();
        $records = [
            [$inMonth, $buyer->id, 'first', 'الاستفسار الأول', $start],
            [$inMonth, $buyer->id, 'latest', 'الاستفسار الأحدث', $start->copy()->addHour()],
            [$inMonth, $broker->id, 'reply', 'رد الدلال ليس استفسارا', $start->copy()->addHours(2)],
            [$old, $buyer->id, 'old', 'استفسار الشهر الماضي', $start->copy()->subSecond()],
            [$old, $buyer->id, 'followup', 'متابعة قديمة', $start->copy()->addMinute()],
            [$calls, $buyer->id, 'sys-call:only', 'اتصال فقط', $start->copy()->addMinute()],
            [$foreign, $buyer->id, 'foreign', 'مراسلة خاصة بإعلان آخر', $start->copy()->addMinute()],
        ];
        foreach ($records as [$thread, $sender, $key, $body, $created]) {
            DB::table('private_messages')->insert(['thread_id' => $thread, 'sender_user_id' => $sender,
                'client_message_id' => $key, 'body' => $body, 'created_at' => $created]);
        }
        $before = DB::table('message_thread_participants')->where('user_id', $broker->id)->pluck('last_read_message_id', 'thread_id')->all();
        $url = '/api/broker/achievements/inquiries?month=2026-12';
        $this->withHeaders($headers)->getJson($url)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.thread_id', $inMonth)->assertJsonPath('data.0.body', 'الاستفسار الأحدث')
            ->assertJsonPath('meta.total', 1)->assertJsonPath('meta.timezone', 'Asia/Aden')
            ->assertJsonPath('meta.period_basis', 'first_customer_inquiry');
        $this->getJson('/api/broker/workspace')->assertOk()->assertJsonPath('data.achievements.listing_inquiries_this_month', 1)
            ->assertJsonPath('data.achievements.inquiries_month', '2026-12');
        $this->getJson('/api/broker/achievements/inquiries?month=2026-11')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.thread_id', $old)->assertJsonPath('data.0.body', 'استفسار الشهر الماضي');
        $this->getJson('/api/broker/achievements/inquiries?month=2026-13')->assertUnprocessable()->assertJsonValidationErrors('month');
        foreach (['0000-01', '0001-01'] as $unsupportedMonth) {
            $this->getJson('/api/broker/achievements/inquiries?month='.$unsupportedMonth)
                ->assertUnprocessable()->assertJsonValidationErrors('month');
        }
        $this->assertSame($before, DB::table('message_thread_participants')->where('user_id', $broker->id)->pluck('last_read_message_id', 'thread_id')->all());
        $this->withHeaders($otherHeaders)->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.thread_id', $foreign);
        $this->withHeaders($customer)->getJson($url)->assertForbidden();
        $this->flushHeaders()->getJson($url)->assertUnauthorized();
    }

    #[DataProvider('protectedStates')]
    public function test_protected_listings_allow_removal_only_for_unfinished_review_and_rejection(
        string $status, string $review, string $availability, bool $canDelete,
    ): void
    {
        [$broker, $headers] = $this->actor('protected-broker', true);
        $property = $this->listing($broker);
        $property->forceFill(['status' => $status, 'review_status' => $review, 'availability_status' => $availability])->saveQuietly();
        $url = '/api/properties/'.$property->id;
        $before = $property->fresh()->toArray();
        $this->withHeaders($headers)->getJson($url)->assertOk()->assertJsonPath('data.can_edit', false)
            ->assertJsonPath('data.can_delete', $canDelete)->assertJsonPath('data.can_submit', false);
        $this->postJson($url, ['title' => 'An unauthorized state change'])->assertConflict();
        $this->postJson($url.'/submit')->assertConflict();
        $this->putJson('/api/listing-editor-drafts/'.Str::uuid(), [
            'expected_revision' => 0, 'property_id' => $property->id, 'payload' => ['fields' => ['title' => 'Protected checkpoint']],
        ])->assertConflict();
        $this->assertSame($before, $property->fresh()->toArray());

        if (!$canDelete) {
            $this->deleteJson($url)->assertConflict();
            $this->assertSame($before, $property->fresh()->toArray());

            return;
        }

        $evidence = $property->reviews()->create([
            'action' => 'synthetic_review',
            'to_review_status' => $review,
            'listing_snapshot' => ['id' => $property->id],
            'created_at' => now(),
        ]);
        $inReview = $status === 'pending';
        $task = $inReview ? app(\App\Services\SupportTaskService::class)->projectListing($property) : null;
        [, $strangerHeaders] = $this->actor('protected-stranger', true);
        $this->withHeaders($strangerHeaders)->deleteJson($url)->assertForbidden();
        $this->withHeaders($headers)->deleteJson($url)->assertOk();
        $this->assertDatabaseHas('properties', [
            'id' => $property->id,
            'status' => 'archived',
            'review_status' => $inReview ? 'archived' : $review,
        ]);
        $this->assertDatabaseHas('listing_reviews', ['id' => $evidence->id]);
        if ($task) {
            $this->assertSame('completed', $task->fresh()->status);
        }
        $this->getJson('/api/properties/mine/list?collection=active')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/properties/mine/list')->assertOk()->assertJsonCount(0, 'data');
        $this->deleteJson($url)->assertConflict();
    }

    public static function protectedStates(): array
    {
        return [
            'awaiting review' => ['pending', 'submitted', 'available', true],
            'in review' => ['pending', 'under_review', 'available', true],
            'final rejection' => ['rejected', 'rejected_blocked', 'available', true],
            'confirmed duplicate' => ['rejected', 'rejected_duplicate', 'available', true],
            'historical sold' => ['published', 'approved', 'sold', false],
            'archived listing' => ['archived', 'approved', 'available', false],
        ];
    }

    public function test_correctable_rejection_keeps_the_same_listing_edit_and_delete_journeys(): void
    {
        [$owner, $headers] = $this->actor('correctable-owner', true);
        [, $stranger] = $this->actor('correctable-stranger', true);
        $property = $this->listing($owner);
        $property->forceFill(['status' => 'draft', 'review_status' => 'returned_for_correction',
            'last_review_reason' => 'الصور غير واضحة؛ يرجى التصحيح', 'reviewed_at' => now()])->saveQuietly();
        $url = '/api/properties/'.$property->id;
        $this->withHeaders($headers)->getJson($url)->assertOk()->assertJsonPath('data.can_edit', true)
            ->assertJsonPath('data.can_delete', true)->assertJsonPath('data.can_submit', true);
        $this->withHeaders($stranger)->postJson($url, ['title' => 'Not owned'])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        $this->withHeaders($headers)->postJson($url, ['title' => 'عنوان الإعلان المصحح'])
            ->assertOk()->assertJsonPath('data.id', $property->id)->assertJsonPath('data.review_status', 'returned_for_correction')
            ->assertJsonPath('data.last_review_reason', 'الصور غير واضحة؛ يرجى التصحيح');
        $this->deleteJson($url)->assertOk();
        $this->assertDatabaseMissing('properties', ['id' => $property->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'listing.deleted', 'actor_user_id' => $owner->id]);
    }

    #[DataProvider('proofMutations')]
    public function test_a_review_decision_after_route_binding_prevents_a_stale_proof_mutation(string $mutation): void
    {
        [$broker, $headers] = $this->actor('proof-race', true);
        $property = $this->listing($broker);
        $property->forceFill(['status' => 'draft', 'review_status' => 'returned_for_correction'])->saveQuietly();
        $path = 'listing-proofs/synthetic-proof-race.png';
        Storage::disk('local')->put($path, 'synthetic private proof');
        $document = $property->documents()->create([
            'uploaded_by_user_id' => $broker->id, 'kind' => 'proof', 'path' => $path,
            'original_name' => 'synthetic-proof.png', 'mime_type' => 'image/png', 'size_bytes' => 23,
            'created_at' => now(),
        ]);
        $changed = false;
        Property::retrieved(function (Property $bound) use ($property, &$changed): void {
            if ($changed || $bound->id !== $property->id) return;
            $changed = true;
            // Simulate support committing a final decision after the request
            // obtained its old route-bound model, before the actual write.
            DB::table('properties')->where('id', $property->id)
                ->update(['status' => 'rejected', 'review_status' => 'rejected_blocked']);
        });
        $url = '/api/properties/'.$property->id.'/proof-documents';
        if ($mutation === 'upload') {
            $this->withHeaders($headers)->post($url, ['proof_documents' => [UploadedFile::fake()->image('new-proof.png')]])
                ->assertConflict();
        } else {
            $this->withHeaders($headers)->deleteJson($url.'/'.$document->id)->assertConflict();
        }
        $this->assertTrue($changed);
        $this->assertDatabaseCount('listing_documents', 1);
        $this->assertDatabaseHas('listing_documents', ['id' => $document->id, 'path' => $path]);
        Storage::disk('local')->assertExists($path);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'listing.proof_documents_added']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'listing.proof_document_deleted']);
    }

    public static function proofMutations(): array
    {
        return ['upload' => ['upload'], 'delete' => ['delete']];
    }

    public function test_simple_confirmation_uses_existing_authenticated_erasure_and_revokes_only_its_account(): void
    {
        [$user, $headers] = $this->actor('erase-owner');
        [$other, $otherHeaders] = $this->actor('erase-other');
        $this->flushHeaders()->deleteJson('/api/account', ['confirm_phrase' => 'حذف حسابي نهائيًا'])->assertUnauthorized();
        $this->withHeaders($headers)->deleteJson('/api/account', [])->assertUnprocessable()->assertJsonValidationErrors('confirm_phrase');
        $this->deleteJson('/api/account', ['confirm_phrase' => 'حذف حسابي نهائيًا', 'user_id' => $other->id])
            ->assertOk()->assertJsonPath('data.account_deleted', true)->assertJsonPath('data.access_revoked', true)
            ->assertJsonPath('data.retained_for_integrity', ['financial_records', 'contracts', 'audit_history', 'shared_messages']);
        $this->assertSame(User::STATUS_DELETED, $user->fresh()->account_status);
        $this->assertSame(User::STATUS_ACTIVE, $other->fresh()->account_status);
        $this->withHeaders($headers)->getJson('/api/auth/me')->assertUnauthorized();
        $this->withHeaders($otherHeaders)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.id', $other->id);
    }

    public function test_unrecognized_draft_payload_is_a_validation_error_without_a_server_error_or_new_draft(): void
    {
        [, $headers] = $this->actor('unsupported-draft', true);
        $this->withHeaders($headers)->putJson('/api/listing-editor-drafts/'.Str::uuid(), [
            'expected_revision' => 0, 'payload' => ['unknown_client_field' => 'ignored'],
        ])->assertUnprocessable()->assertJsonValidationErrors('payload');
        $this->assertDatabaseCount('listing_editor_drafts', 0);
    }

    public function test_account_erasure_preserves_existing_financial_and_shared_message_records(): void
    {
        [$broker, $headers] = $this->actor('erasure-records', true);
        [, $customer] = $this->actor('erasure-records-buyer');
        $property = $this->listing($broker);
        $thread = $this->conversation($customer, $property);
        $message = $this->withHeaders($customer)->postJson("/api/messages/threads/$thread/messages", ['body' => 'رسالة مشتركة اختبارية'])
            ->assertCreated()->json('data.id');
        $this->withHeaders($headers)->postJson("/api/broker/customers/$thread/completed-deal")->assertCreated();
        $tables = ['property_sai_terms', 'broker_deal_outcomes', 'property_deal_financial_terms', 'property_platform_receivables'];
        $before = [];
        foreach ($tables as $table) $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        $this->deleteJson('/api/account', ['confirm_phrase' => 'حذف حسابي نهائيًا'])->assertOk();
        foreach ($tables as $table) $this->assertSame($before[$table], DB::table($table)->orderBy('id')->get()->toJson());
        $this->assertDatabaseHas('properties', ['id' => $property->id, 'status' => 'archived']);
        $this->assertDatabaseHas('private_messages', ['id' => $message, 'body' => 'رسالة مشتركة اختبارية']);
        $this->assertDatabaseMissing('api_tokens', ['user_id' => $broker->id]);
        $this->withHeaders($customer)->getJson("/api/messages/threads/$thread")->assertOk();
    }

    private function assertVisibleNotices(array $headers, array $expected): void
    {
        $response = $this->withHeaders($headers)->getJson('/api/notifications?platform_history=1')->assertOk();
        foreach ($expected as $id) $this->assertContains($id, array_column($response->json('data'), 'id'));
    }

    private function notice(User $user, int $dueId, array $overrides = []): UserNotification
    {
        return UserNotification::query()->create($overrides + [
            'user_id' => $user->id, 'type' => 'platform_receivable_reminder', 'title' => 'تذكير بمستحق المنصة',
            'body' => 'تذكير تجريبي', 'entity_type' => 'property_platform_receivable', 'entity_id' => $dueId,
            'data' => ['receivable_id' => $dueId], 'created_at' => now(),
        ]);
    }

    private function actor(string $key, bool $professional = false): array
    {
        $user = User::query()->create(['name' => 'Synthetic '.$key, 'email' => $key.'@owner-c.test',
            'phone' => '+9677'.substr(hash('crc32b', $key), 0, 8), 'phone_verified_at' => now(),
            'profile_completed_at' => now(), 'account_status' => 'active', 'password' => Hash::make('local-test-password')]);
        $user->roles()->attach(Role::query()->where('key', 'registered_user')->value('id'));
        if ($professional) AccountVerificationProfile::query()->create(['user_id' => $user->id, 'type' => 'broker',
            'status' => 'approved', 'reviewed_at' => now(), 'details' => ['governorate' => 'صنعاء', 'work_areas' => ['صنعاء']]]);
        $token = 'owner-c-'.hash('sha256', $key);
        $user->apiTokens()->create(['name' => 'local-owner-c', 'token_hash' => hash('sha256', $token),
            'token_prefix' => substr($token, 0, 12), 'expires_at' => now()->addYear()]);
        return [$user, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']];
    }

    private function listing(User $owner, string $purpose = 'sale'): Property
    {
        $property = Property::query()->create(['user_id' => $owner->id, 'title' => 'Synthetic owner C '.$purpose,
            'description' => 'عقار اختباري محلي', 'purpose' => $purpose, 'type' => 'apartment', 'price' => 100000,
            'monthly_rent' => $purpose === 'rent' ? 100000 : null, 'currency' => 'YER',
            'area_m2' => 100, 'bedrooms' => 3, 'bathrooms' => 2, 'address' => 'عنوان اختباري بصنعاء',
            'latitude' => 15.35, 'longitude' => 44.2, 'status' => 'published', 'review_status' => 'approved', 'published_at' => now()]);
        $sai = PropertySaiTerm::query()->create(['property_id' => $property->id, 'version' => 1, 'advertiser_type' => 'broker',
            'purpose' => $purpose, 'source_mode' => 'broker_custom', 'requested_broker_rate_percent' => 2,
            'sai_rate_percent' => 2, 'payer' => $purpose === 'rent' ? 'landlord' : 'seller',
            'calculation_basis' => $purpose === 'rent' ? 'first_month_rent' : 'final_sale_value',
            'platform_share_percent' => 25, 'broker_share_percent' => 75,
            'platform_terms_status' => 'accepted', 'platform_terms_accepted_at' => now(), 'created_by_user_id' => $owner->id]);
        $property->forceFill(['current_sai_term_id' => $sai->id])->saveQuietly();
        return $property;
    }

    private function conversation(array $headers, Property $property): int
    {
        return $this->withHeaders($headers)->postJson('/api/properties/'.$property->id.'/conversation')
            ->assertCreated()->json('data.id');
    }
}
