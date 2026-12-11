<?php

namespace App\Services;

use App\Models\AdvertiserRating;
use App\Models\ConversationReport;
use App\Models\ListingComment;
use App\Models\MessageThread;
use App\Models\PrivateMessage;
use App\Models\Property;
use App\Models\PropertyImage;
use App\Models\SupportCase;
use App\Models\SupportCaseEvent;
use App\Models\SupportReportGroup;
use App\Models\SupportTask;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;

class SupportReportEvidence
{
    public const CAPTURE_EVENT = 'report_evidence_captured';

    private const CONVERSATION_MESSAGE_LIMIT = 30;

    public static function publicContent(
        SupportCase $case,
        ?Property $listing,
        ListingComment|AdvertiserRating|null $contribution = null,
        ?PropertyImage $image = null,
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
        if ($image !== null) {
            $snapshot['image'] = [
                'id' => $image->id,
                'fingerprint' => app(ListingWorkflowService::class)->mediaFingerprint($image),
            ];
        }

        return $snapshot;
    }

    public static function matchesReportedImage(SupportCase $case, PropertyImage $image): bool
    {
        $record = self::reviewSnapshot($case)['image'] ?? [];

        return (int) $case->target_id === (int) $image->id
            && (int) $case->context_property_id === (int) $image->property_id
            && hash_equals((string) ($record['fingerprint'] ?? ''), app(ListingWorkflowService::class)->mediaFingerprint($image));
    }

    public static function reviewSnapshot(SupportCase $case): ?array
    {
        return $case->target_type === 'conversation_thread' ? null : self::snapshot($case);
    }

    public static function reviewSnapshots(Collection $cases): Collection
    {
        $ids = $cases->reject(fn (SupportCase $case) => $case->target_type === 'conversation_thread')->pluck('id');

        return SupportCaseEvent::query()->where('event', self::CAPTURE_EVENT)->whereIn('support_case_id', $ids)
            ->get(['support_case_id', 'metadata'])->keyBy('support_case_id')->map(fn (SupportCaseEvent $event) => $event->metadata);
    }

    public static function store(SupportCase $case, array $snapshot): void
    {
        $metadata = $case->target_type === 'conversation_thread'
            ? ['encrypted_snapshot' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR))]
            : $snapshot;
        $case->events()->create([
            'event' => self::CAPTURE_EVENT,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }

    private static function snapshot(SupportCase $case): ?array
    {
        return $case->exists
            ? $case->events()->where('event', self::CAPTURE_EVENT)->first(['metadata'])?->metadata
            : null;
    }

    public static function repairClosedReport(ConversationReport $report, SupportReportGroup $group, SupportTask $task): void
    {
        if ($group->closed_at === null || !in_array($report->status, ['open', 'under_review'], true)) return;

        $status = match ($task->status) {
            'completed' => 'resolved',
            'rejected' => 'dismissed',
            default => null,
        };
        if ($status !== null) $report->forceFill(['status' => $status])->save();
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
        $snapshot = self::snapshot($case);
        if (isset($snapshot['encrypted_snapshot'])) {
            try {
                $snapshot = json_decode(Crypt::decryptString($snapshot['encrypted_snapshot']), true, 512, JSON_THROW_ON_ERROR);
            } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException) {
                abort(503, 'تعذّر فتح لقطة البلاغ.');
            }
        }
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
