<?php

namespace App\Services;

use App\Models\MessageThread;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class DirectConversationService
{
    /** The caller holds a transaction. A context keeps its own listing, Sai term and customer records. */
    public function open(User $actor, User $peer, ?int $propertyId): MessageThread
    {
        $pair = [(int) $actor->id, (int) $peer->id];
        sort($pair);
        $pairKey = implode(':', $pair);
        app(UserMessagingBlockService::class)->assertCanSend(...$pair);
        $canonical = MessageThread::where('direct_pair_key', $pairKey)->first();
        $contextKey = $propertyId ? "listing:{$propertyId}:{$pairKey}" : "broker:{$pairKey}";
        $context = MessageThread::firstOrCreate(['conversation_key' => $contextKey], [
            'property_id' => $propertyId, 'started_by_user_id' => $actor->id,
            'last_message_at' => $canonical ? null : now(),
        ]);
        $isNewPair = !$canonical;
        foreach ([$actor, $peer] as $person) {
            $context->participants()->firstOrCreate(['user_id' => $person->id], ['user_name_snapshot' => $person->name]);
        }
        // Refuse to group an inconsistent legacy row even if its old key matches.
        abort_unless($context->participants()->count() === 2, 409);
        if ($isNewPair) {
            $context->forceFill(['direct_pair_key' => $pairKey])->save();
        } elseif ($context->id !== $canonical->id && (int) $context->direct_thread_id !== (int) $canonical->id) {
            $context->forceFill(['direct_thread_id' => $canonical->id])->save();
        }
        return $context;
    }

    public function contexts(MessageThread $thread, User $viewer, bool $unified = true): Builder
    {
        $id = $thread->directId();
        return MessageThread::query()->when($unified,
            fn ($q) => $q->where(fn ($family) => $family->where('id', $id)->orWhere('direct_thread_id', $id)),
            fn ($q) => $q->whereKey($thread->id))
            ->whereHas('participants', fn ($p) => $p->where('user_id', $viewer->id));
    }

    /** Inbox replies use the person's chat; CRM and calls still need a real ad context. */
    public function listingContext(MessageThread $thread, User $viewer): ?MessageThread
    {
        return $this->contexts($thread, $viewer)->whereNotNull('property_id')
            ->orderByRaw('CASE WHEN started_by_user_id <> ? AND EXISTS (SELECT 1 FROM properties p WHERE p.id=message_threads.property_id AND p.user_id=?) THEN 0 ELSE 1 END', [$viewer->id, $viewer->id])
            ->orderByRaw('COALESCE((SELECT MAX(m.id) FROM private_messages m WHERE m.thread_id=message_threads.id), 0) DESC')
            ->orderByDesc('id')->first();
    }

    public function unreadMessages(User $viewer)
    {
        return DB::table('private_messages as unread_m')->join('message_thread_participants as read_p', fn ($join) =>
            $join->on('read_p.thread_id', '=', 'unread_m.thread_id')->where('read_p.user_id', '=', $viewer->id))
            ->whereColumn('unread_m.thread_id', 'message_threads.id')->where('unread_m.sender_user_id', '<>', $viewer->id)
            ->where(fn ($q) => $q->whereNull('read_p.last_read_message_id')->orWhereColumn('unread_m.id', '>', 'read_p.last_read_message_id'));
    }

    /** Page people, choosing one eligible (preferably managed) context for property-scoped actions. */
    public function page(Builder $eligible, User $viewer, int $size, bool $onlyUnread, bool $unified, bool $textPreview = false): LengthAwarePaginator
    {
        $last = DB::table('private_messages')->selectRaw('MAX(id)')->whereColumn('thread_id', 'message_threads.id');
        if ($textPreview) $last->where(fn ($q) => $q->whereNull('client_message_id')->orWhere('client_message_id', 'not like', 'sys-call:%'));
        $eligible->addSelect('message_threads.id', 'direct_thread_id', 'last_message_at', 'message_threads.created_at')
            ->selectSub($this->unreadMessages($viewer)->selectRaw('COUNT(*)'), 'context_unread')
            ->selectSub($last, 'latest_id');
        $identity = $unified ? 'COALESCE(direct_thread_id, id)' : 'id';
        $partition = 'PARTITION BY '.$identity;
        $ranked = DB::query()->fromSub($eligible->toBase(), 'eligible')->select('eligible.*')
            ->selectRaw("ROW_NUMBER() OVER ({$partition} ORDER BY is_managed_customer DESC, COALESCE(latest_id, 0) DESC, id DESC) AS position")
            ->selectRaw("SUM(context_unread) OVER ({$partition}) AS unread_count")
            ->selectRaw("MAX(latest_id) OVER ({$partition}) AS latest_message_id")
            ->selectRaw("COALESCE(MAX(CASE WHEN latest_id IS NOT NULL THEN last_message_at END) OVER ({$partition}), MIN(COALESCE(last_message_at, created_at)) OVER ({$partition})) AS activity_at");
        return DB::query()->fromSub($ranked, 'inbox')->where('position', 1)->where('is_managed_customer', '>=', 0)
            ->when($onlyUnread, fn ($q) => $q->where('unread_count', '>', 0))
            ->when(!$unified && $textPreview, fn ($q) => $q->orderByDesc('is_managed_customer'))
            ->when($unified, fn ($q) => $q->orderByRaw('CASE WHEN latest_message_id IS NULL THEN 1 ELSE 0 END'))
            ->orderByDesc('activity_at')
            ->when($unified, fn ($q) => $q->orderByRaw('COALESCE(latest_message_id, 0) DESC'))
            ->orderByRaw($identity.' DESC')->paginate($size);
    }
}
