<?php

namespace App\Services\ContentModeration;

use App\Models\AdvertiserRating;
use App\Models\ContentModerationEvent;
use App\Models\Developer;
use App\Models\Development;
use App\Models\DevelopmentUnit;
use App\Models\ListingComment;
use App\Models\Property;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Human approval permits a retry; it never publishes or alters a financial/domain record. */
final class ContentModerationTargetService
{
    public const MODELS = [
        'property' => Property::class, 'comment' => ListingComment::class,
        'rating' => AdvertiserRating::class, 'user' => User::class,
        'developer' => Developer::class, 'development' => Development::class,
        'development_unit' => DevelopmentUnit::class,
    ];

    public function type(?Model $target, ?string $fallback = null): ?string
    {
        if ($target === null) return $fallback;
        return array_search($target::class, self::MODELS, true) ?: null;
    }

    public function resolve(?string $type, ?int $id): ?Model
    {
        if ($id === null || !isset(self::MODELS[$type])) return null;
        return self::MODELS[$type]::query()->find($id);
    }

    public function fingerprint(?Model $target, string $newScope = ''): string
    {
        // Only explicit public fields and state participate. Passwords, phone,
        // email, tokens, financial records and private conversation IDs do not.
        $fields = $target === null ? ['new_scope' => $newScope] : [
            'type' => $this->type($target), 'id' => $target->getKey(),
            'state' => $target->only([
                'title', 'description', 'address', 'rental_conditions', 'body', 'comment',
                'name', 'public_professional_bio', 'marketplace_office_name',
                'status', 'review_status', 'account_status', 'updated_at', 'edited_at', 'moderated_at',
            ]),
        ];
        return app(ContentModerationService::class)->fingerprint($fields);
    }

    public function apply(ContentModerationEvent $event, string $decision, User $reviewer): void
    {
        abort_unless($reviewer->hasPermission('content.moderate'), 403);
        abort_if($event->surface === 'private_message', 404);
        if ($decision !== 'approve') return;
        $actor = $event->actor_user_id ? User::query()->find($event->actor_user_id) : null;
        if (!$actor || in_array($actor->account_status, [User::STATUS_DELETED, User::STATUS_BANNED, User::STATUS_SUSPENDED], true)) {
            throw new ConflictHttpException('لم يعد الحساب مؤهلًا لإعادة إرسال هذا المحتوى.');
        }
        if ($event->subject_id !== null) {
            $target = $this->resolve($event->subject_type, (int)$event->subject_id);
            if (!$target || !hash_equals((string)$event->expected_subject_hash, $this->fingerprint($target))) {
                throw new ConflictHttpException('تغير المحتوى أو حالته. يجب إعادة فحص النسخة الحالية.');
            }
        }
        // Intentionally no model save: all ownership, publication, verification,
        // deal eligibility and immutable financial checks run on the user's retry.
    }
}
