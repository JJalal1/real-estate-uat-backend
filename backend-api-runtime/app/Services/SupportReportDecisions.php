<?php

namespace App\Services;

use App\Models\AdvertiserRating;
use App\Models\ListingComment;
use App\Models\MessageThreadParticipant;
use App\Models\Property;
use App\Models\SupportCase;

class SupportReportDecisions
{
    public function reportedUserId(SupportCase $case): ?int
    {
        if ($case->kind !== 'report' || !$case->target_id) return null;
        $id = match ($case->target_type) {
            'advertiser' => $case->target_id,
            'listing', 'listing_video' => Property::query()->whereKey($case->target_id)->value('user_id'),
            'listing_image' => Property::query()->whereKey($case->context_property_id)->value('user_id'),
            'comment' => ListingComment::query()->whereKey($case->target_id)->value('author_user_id'),
            'rating' => AdvertiserRating::query()->whereKey($case->target_id)->value('rater_user_id'),
            'conversation_thread' => MessageThreadParticipant::query()->where('thread_id', $case->target_id)
                ->where('user_id', '!=', $case->requester_user_id)->value('user_id'),
            default => null,
        };

        return $id === null ? null : (int) $id;
    }
}
