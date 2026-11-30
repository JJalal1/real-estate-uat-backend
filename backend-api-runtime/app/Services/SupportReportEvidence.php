<?php

namespace App\Services;

use App\Models\AdvertiserRating;
use App\Models\ConversationReport;
use App\Models\ListingComment;
use App\Models\MessageThread;
use App\Models\PrivateMessage;
use App\Models\Property;
use App\Models\SupportCase;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class SupportReportEvidence
{
    private const CONVERSATION_MESSAGE_LIMIT = 30;

    public static function publicContent(
        SupportCase $case,
        ?Property $listing,
        ListingComment|AdvertiserRating|null $contribution = null,
    ): array {
        $snapshot = [
            'type' => $case->target_type,
            'target_id' => $case->target_id,
            'captured_at' => $case->created_at->toIso8601String(),
            'property_id' => $case->context_property_id,
            'listing' => $listing?->only($case->target_type === 'listing'
                ? ['id', 'title', 'description', 'price', 'currency', 'address', 'purpose', 'status']
                : ['id', 'title']),
        ];

        if ($contribution instanceof ListingComment) {
            $snapshot['body'] = $contribution->body;
        }
        if ($contribution instanceof AdvertiserRating) {
            $snapshot['body'] = $contribution->comment;
            $snapshot['rating'] = $contribution->rating;
        }

        return $snapshot;
    }

    public static function reviewSnapshot(SupportCase $case): ?array
    {
        return $case->target_type === 'conversation_thread' ? null : $case->evidence_snapshot;
    }

    public static function captureConversation(MessageThread $thread, ?PrivateMessage $message): array
    {
        $capturedAt = now();
        $messages = $message === null
            ? self::messagesThrough($thread, $capturedAt)->get()->reverse()->values()
            : collect([$message]);

        return [
            'type' => $message ? 'message' : 'conversation',
            'target_id' => $message?->id ?? $thread->id,
            'captured_at' => $capturedAt->toIso8601String(),
            'property_id' => $thread->property_id,
            'listing' => $thread->property()->first(['id', 'title'])?->only(['id', 'title']),
            'messages' => $messages->map(self::messageSnapshot(...))->all(),
        ];
    }

    public static function conversationContent(SupportCase $case, ConversationReport $report, MessageThread $thread): array
    {
        $snapshot = $case->evidence_snapshot;
        $cutoff = $report->created_at ?? $case->created_at;
        if ($snapshot !== null) {
            $messages = $snapshot['messages'];
            $status = 'captured';
        } elseif ($cutoff !== null) {
            // Older records have no saved message IDs. An equal timestamp does not prove ordering.
            $messages = self::messagesThrough($thread, $cutoff, '<')->get()->reverse()->values()
                ->map(self::messageSnapshot(...))->all();
            $status = $messages === [] ? 'unavailable' : 'bounded';
        } else {
            $messages = [];
            $status = 'unavailable';
        }

        // Resolve presentation names separately so the existing account erasure path still applies.
        $names = $thread->messages()->whereIn('id', array_column($messages, 'id'))->pluck('sender_name_snapshot', 'id');
        $mode = $snapshot['type'] ?? 'conversation';

        return [
            'evidence' => [
                'mode' => $mode,
                'status' => $status,
                'reported_at' => $snapshot['captured_at'] ?? $cutoff?->toIso8601String(),
                'message_id' => $mode === 'message' ? $snapshot['target_id'] : null,
                'listing' => $snapshot['listing'] ?? null,
            ],
            'messages' => array_map(fn (array $message): array => [
                ...$message,
                'sender_name' => $names->get($message['id']),
            ], $messages),
        ];
    }

    private static function messagesThrough(MessageThread $thread, CarbonInterface $cutoff, string $operator = '<='): Builder
    {
        return $thread->messages()->getQuery()->where('created_at', $operator, $cutoff)
            ->latest('id')->limit(self::CONVERSATION_MESSAGE_LIMIT);
    }

    private static function messageSnapshot(PrivateMessage $message): array
    {
        return [
            'id' => $message->id,
            'sender_user_id' => $message->sender_user_id,
            'body' => $message->body,
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }
}
