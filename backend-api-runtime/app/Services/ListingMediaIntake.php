<?php

namespace App\Services;

use App\Models\ListingEditorDraft;
use App\Models\ListingMediaUpload;
use App\Models\Property;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ListingMediaIntake
{
    public const MIMES=['image/jpeg','image/png','image/webp'];

    public function __construct(
        private readonly ListingEditorDraftService $drafts,
        private readonly CloudAssetStorageService $storage,
        private readonly ListingImageService $images,
        private readonly CloudEventOutbox $outbox,
    ) {}

    public static function enabled(): bool
    {
        return config('cloud_events.image_uploads') && config('cloud_events.dispatch')
            && config('services.supabase_storage.enabled') && config('services.uat_storage_provider') === 'gcs';
    }

    public function statuses(ListingEditorDraft $draft): array
    {
        return ListingMediaUpload::query()->where('draft_id',$draft->id)->where('actor_id',$draft->user_id)
            ->whereIn('image_key',$this->uploadKeys($draft))->get()
            ->map(fn(ListingMediaUpload $row)=>$row->statusData())->values()->all();
    }

    private function uploadKeys(ListingEditorDraft $draft): array
    {
        // Promoted images use property-<id> aliases in the same ordered
        // checkpoint. Only pending/uploaded file UUIDs identify intake rows.
        return array_values(array_filter($draft->payload['image_order'] ?? [],
            fn ($key) => is_string($key) && Str::isUuid($key)));
    }

    public function assertReadyForSubmission(User $actor, Property $property): void
    {
        if (!static::enabled()) return;
        $draft=ListingEditorDraft::query()->where('property_id',$property->id)->where('user_id',$actor->id)
            ->where('created_at','>',now()->subDays(7))
            ->where(fn($query)=>$query->whereNull('payload->draft_kind')->orWhere('payload->draft_kind','!=','retired'))
            ->latest('updated_at')->latest('id')->first();
        if (!$draft) return;
        $unattached=ListingMediaUpload::query()->where('draft_id',$draft->id)->where('actor_id',$actor->id)
            ->whereIn('image_key',$this->uploadKeys($draft))->where('state','!=','cancelled')->exists();
        abort_if($unattached,409,'أكمل معالجة صور المسودة واحفظها أو أزل الصور المتعثرة قبل الإرسال.');
    }

    public function issue(User $actor, string $draftKey, string $key, array $input, ?string $origin): array
    {
        if ($origin !== null) {
            $allowed=array_map('trim',explode(',',(string) config('cloud_events.upload_origins')));
            abort_unless(preg_match('#^https://[a-zA-Z0-9.-]+(?::[0-9]+)?$#D',$origin)
                && in_array($origin,$allowed,true),403,'أصل رفع الصور غير معتمد.');
        }
        // Native requests use the primary web origin for cross-device resumption.
        $primary=trim(explode(',',(string)config('cloud_events.upload_origins'))[0]);
        $origin ??= preg_match('#^https://[a-zA-Z0-9.-]+(?::[0-9]+)?$#D',$primary) ? $primary : null;
        $intent=DB::transaction(function () use ($actor,$draftKey,$key,$input) {
            $draft=$this->editable($actor,$draftKey);
            abort_unless($this->wanted($draft,$key),409,'احفظ ترتيب الصور في المسودة أولًا.');
            $previous=$this->find($draft,$key);
            if ($previous) {
                abort_unless($previous->sha256 === $input['sha256'] && (int)$previous->size === $input['size']
                    && $previous->mime === $input['mime'],409,'معرّف الصورة مرتبط بملف آخر.');
                if ($previous->state === 'ready') {
                    abort_unless(isset($draft->images[$key]),409,'استخدم معرّفًا جديدًا لإعادة اختيار الصورة.');
                }
                abort_if($previous->state === 'issued' && $previous->expires_at->isPast(),410,'انتهت صلاحية رفع الصورة.');
                return $previous;
            }
            abort_if(isset($draft->images[$key]),409,'هذه الصورة موجودة بالفعل.');
            $pending=ListingMediaUpload::query()->where('actor_id',$actor->id)->where('expires_at','>',now())
                ->whereIn('state',['issued','received','processing'])->count();
            abort_if($pending>=36,429,'أكمل الصور قيد الرفع أو ألغِها قبل إضافة ملفات أخرى.');
            $intent=ListingMediaUpload::create([
                'id'=>(string)Str::uuid(),'draft_id'=>$draft->id,'actor_id'=>$actor->id,'image_key'=>$key,
                'state'=>'issued','sha256'=>$input['sha256'],'size'=>$input['size'],'mime'=>$input['mime'],
                'expires_at'=>now()->addDay()->min($this->drafts->firstSavedAt($draft)->addDays(7)),
            ]);
            $this->outbox->record('media.expire',$intent->id,['upload_id'=>$intent->id],$intent->expires_at);
            return $intent;
        });

        // Persist the bearer capability before returning it. The provider
        // session is scoped to one new private object and its declared length.
        if ($intent->state === 'issued' && !$intent->session_uri) {
            $intent=DB::transaction(function () use ($intent,$origin) {
                $current=ListingMediaUpload::query()->lockForUpdate()->findOrFail($intent->id);
                if ($current->state === 'issued' && !$current->session_uri) {
                    try {
                        $session=$this->storage->startListingIntake($current->stagingPath(),$current->size,$current->mime,$origin);
                    } catch (\Throwable) {
                        abort(503,'تعذّر تجهيز جلسة الرفع. أعد محاولة هذه الصورة.');
                    }
                    $current->update(['session_uri'=>$session]);
                }
                return $current;
            });
        }
        return $intent->statusData()+($intent->state === 'issued' ? ['upload_url'=>$intent->session_uri] : []);
    }

    public function offset(User $actor, string $draftKey, string $key): int
    {
        $draft=$this->drafts->owned($actor,$draftKey);
        $intent=$this->find($draft,$key);
        abort_unless($intent && $this->wanted($draft,$key),404);
        abort_if($intent->expires_at->isPast(),410);
        if (in_array($intent->state,['received','processing','ready'],true)) return (int)$intent->size;
        abort_unless($intent->state === 'issued' && $intent->session_uri,409);
        try {
            return $this->storage->listingIntakeOffset($intent->session_uri,(int)$intent->size);
        } catch (\Throwable) {
            abort(503,'تعذّر استعادة تقدم الرفع. أعد محاولة هذه الصورة.');
        }
    }

    /** Runs in the saved-checkpoint transaction with the owner and draft locked. */
    public function cancelOmitted(ListingEditorDraft $draft): void
    {
        if (!static::enabled()) return;
        $rows=ListingMediaUpload::query()->where('draft_id',$draft->id)->where('actor_id',$draft->user_id)
            ->whereNotIn('image_key',$this->uploadKeys($draft))->whereIn('state',['issued','received','processing'])
            ->lockForUpdate()->get();
        foreach ($rows as $row) {
            $row->update(['state'=>'cancelled']);
            $this->outbox->record('media.cleanup',$row->id.':cancel',['upload_id'=>$row->id]);
        }
    }

    public function complete(User $actor, string $draftKey, string $key): array
    {
        $snapshot=$this->drafts->owned($actor,$draftKey);
        $intent=$this->find($snapshot,$key);
        abort_unless($intent,404);
        if ($intent->state !== 'issued') return $intent->statusData();
        abort_if($intent->expires_at->isPast(),410,'انتهت صلاحية رفع الصورة.');
        try {
            $object=$this->storage->listingIntakeMetadata($intent->stagingPath());
        } catch (\Throwable) {
            abort(503,'تعذّر تأكيد استلام الصورة. أعد المحاولة.');
        }
        abort_unless($object,409,'لم يكتمل رفع الصورة بعد.');
        $intent=DB::transaction(function () use ($actor,$draftKey,$key,$object) {
            $draft=$this->editable($actor,$draftKey);
            abort_unless($this->wanted($draft,$key),409,'أزيلت هذه الصورة من المسودة.');
            $locked=$this->find($draft,$key,true);
            abort_unless($locked,404);
            if ($locked->state !== 'issued') return $locked;
            abort_if($locked->expires_at->isPast(),410);
            if ($object['size'] !== (int)$locked->size || $object['mime'] !== $locked->mime) {
                $this->fail($locked,'size_or_type');
                return $locked;
            }
            $locked->update(['generation'=>$object['generation'],'state'=>'received']);
            $this->outbox->record('media.prepare',$locked->id,['upload_id'=>$locked->id]);
            return $locked;
        });
        if ($intent->state === 'failed') throw ValidationException::withMessages(['image'=>['نوع الصورة أو حجمها لا يطابق الملف المصرح به.']]);
        return $intent->statusData();
    }

    public function cancel(User $actor, string $draftKey, string $key): ListingEditorDraft
    {
        return DB::transaction(function () use ($actor,$draftKey,$key) {
            $draft=$this->editable($actor,$draftKey);
            $intent=$this->find($draft,$key,true);
            abort_unless($intent,404);
            if (!$this->wanted($draft,$key)) return $draft;
            $images=$draft->images;
            $payload=$draft->payload;
            unset($images[$key]);
            $payload['image_order']=array_values(array_diff($payload['image_order'],[$key]));
            unset($payload['checkpoint_key']);
            $draft->update(['images'=>$images,'payload'=>$payload,'revision'=>$draft->revision+1]);
            $intent->update(['state'=>'cancelled']);
            // A prior cleanup for a ready upload may already have removed the staging object.
            $this->outbox->record('media.cleanup',$intent->id.':cancel',['upload_id'=>$intent->id]);
            return $draft;
        });
    }

    public function prepare(string $id): void
    {
        $intent=ListingMediaUpload::find($id);
        if (!$intent || !in_array($intent->state,['received','processing'],true)) return;
        if (!$this->active($intent)) {
            $this->cleanup($id,true);
            return;
        }
        ListingMediaUpload::query()->whereKey($id)->where('state','received')->update(['state'=>'processing']);
        $bytes=$this->storage->listingIntakeBytes($intent->stagingPath(),$intent->generation,(int)$intent->size);
        try {
            if (!hash_equals($intent->sha256,hash('sha256',$bytes))) {
                throw ValidationException::withMessages(['image'=>['بصمة الصورة غير مطابقة.']]);
            }
            $directory='editor-drafts/'.$intent->actor_id.'/direct-'.$intent->draft_id;
            $prepared=$this->images->prepareUpload($bytes,$directory,$intent->image_key,mime:$intent->mime);
        } catch (ValidationException) {
            DB::transaction(function () use ($id) {
                $row=ListingMediaUpload::query()->lockForUpdate()->find($id);
                if ($row?->state === 'processing') $this->fail($row,'invalid_image');
            });
            return;
        }

        // Retain a cleanup pointer even if the process stops partway through writing.
        ListingMediaUpload::query()->whereKey($id)->where('state','processing')->update(['original_path'=>$prepared['path']]);
        DB::transaction(function () use ($intent,$prepared) {
            $actor=User::query()->lockForUpdate()->find($intent->actor_id);
            $draft=ListingEditorDraft::query()->where('user_id',$intent->actor_id)->lockForUpdate()->find($intent->draft_id);
            $row=ListingMediaUpload::query()->lockForUpdate()->find($intent->id);
            if (!$row || $row->state !== 'processing') return;
            if (!$this->isEditable($actor,$draft,$row)) {
                $this->fail($row,'draft_unavailable');
                return;
            }
            $current=$draft->images;
            if (isset($current[$row->image_key]) || count($current)>=12) {
                $this->fail($row,'draft_image_conflict');
                return;
            }
            $this->images->writeUpload($prepared);
            $current[$row->image_key]=$prepared['path'];
            // The worker reads an invoker projection without updated_at. Write
            // through the base table using the same role, column grants and RLS.
            if ($draft->getConnection()->getDriverName() === 'pgsql') $draft->setTable('public.listing_editor_drafts');
            $draft->update(['images'=>$current,'revision'=>$draft->revision+1]);
            $row->update(['state'=>'ready']);
            $this->outbox->record('media.cleanup',$row->id,['upload_id'=>$row->id]);
        });
    }

    public function cleanup(string $id, bool $expire = false): void
    {
        $this->cleanupUpload($id, $expire, null);
    }

    /** Called by the approved retention sweep while the erased owner is locked. */
    public function purgeErased(string $id, User $owner): bool
    {
        if ($owner->account_status !== User::STATUS_DELETED) return false;
        $this->cleanupUpload($id, true, $owner->id);

        return !ListingMediaUpload::query()->whereKey($id)->exists();
    }

    private function cleanupUpload(string $id, bool $expire, ?int $approvedErasedOwner): void
    {
        DB::transaction(function () use ($id, $expire, $approvedErasedOwner): void {
            $row=ListingMediaUpload::query()->lockForUpdate()->find($id);
            if (!$row) return;
            if ($approvedErasedOwner !== null && (int) $row->actor_id !== $approvedErasedOwner) return;
            if ($expire && in_array($row->state,['issued','received','processing'],true)) {
                $row->update(['state'=>'expired']);
            }
            if (in_array($row->state,['issued','received','processing'],true)) return;
            $erased = User::query()->whereKey($row->actor_id)->where('account_status', User::STATUS_DELETED)->exists();
            if ($erased && (app(PrivacyRetention::class)->held('R04', $row->actor_id)
                || ($approvedErasedOwner === null && config('privacy_retention.cleanup_enabled')))) {
                if ($row->session_uri) {
                    $this->storage->revokeListingIntake($row->session_uri);
                    $row->update(['session_uri' => null]);
                }
                return;
            }
            $this->storage->clearListingIntake($row->stagingPath(),$row->session_uri);
            if ($row->state !== 'ready' && $row->original_path) $this->images->removeIfUnused($row->original_path,true);
            if ($erased) {
                $row->delete();
            } else {
                $row->update(['session_uri'=>null]);
            }
        });
    }

    /** Fence unfinished writes before deleting the parent drafts. Preserve the cleanup pointer for retries. */
    public function retireForAccount(User $user): void
    {
        $rows = ListingMediaUpload::query()->where('actor_id', $user->id)->lockForUpdate()->get();
        $this->outbox->cancelFor('media.prepare', 'upload_id', $rows->modelKeys());
        foreach ($rows as $row) {
            $row->update(['state'=>'cancelled']);
            $this->outbox->record('media.cleanup', $row->id.':account-erasure', ['upload_id'=>$row->id], immediate: false);
        }
    }

    private function editable(User $actor, string $key): ListingEditorDraft
    {
        $locked=User::query()->lockForUpdate()->findOrFail($actor->id);
        $draft=$this->drafts->owned($locked,$key,true);
        $this->drafts->assertEditable($locked,$draft->property_id ? Property::query()->findOrFail($draft->property_id) : null);
        return $draft;
    }

    private function wanted(ListingEditorDraft $draft, string $key): bool
    {
        return ($draft->payload['media_version'] ?? 0) === 1 && in_array($key,$draft->payload['image_order'] ?? [],true);
    }

    private function find(ListingEditorDraft $draft, string $key, bool $lock = false): ?ListingMediaUpload
    {
        $query=ListingMediaUpload::query()->where('draft_id',$draft->id)->where('actor_id',$draft->user_id)->where('image_key',$key);
        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    private function active(ListingMediaUpload $row): bool
    {
        return $this->isEditable(User::find($row->actor_id),ListingEditorDraft::find($row->draft_id),$row);
    }

    private function isEditable(?User $actor, ?ListingEditorDraft $draft, ListingMediaUpload $row): bool
    {
        if (!$actor || !$draft || (int)$draft->user_id !== (int)$actor->id || $row->expires_at->isPast()
            || ($draft->payload['draft_kind'] ?? null) === 'retired' || !$this->wanted($draft,$row->image_key)) return false;
        try {
            $this->drafts->assertNotExpired($draft);
            $this->drafts->assertEditable($actor,$draft->property_id ? Property::query()->findOrFail($draft->property_id) : null);
            return true;
        } catch (HttpExceptionInterface|\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return false;
        }
    }

    private function fail(ListingMediaUpload $row, string $reason): void
    {
        $row->update(['state'=>'failed','failure'=>$reason]);
        $this->outbox->record('media.cleanup',$row->id,['upload_id'=>$row->id]);
    }
}
