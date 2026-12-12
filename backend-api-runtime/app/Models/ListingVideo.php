<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ListingVideo extends Model
{
    use HasUuids;

    protected $guarded = ['id'];
    protected $hidden = ['session_uri', 'generation', 'work_token', 'sha256'];

    protected function casts(): array
    {
        return [
            'active'=>'boolean', 'bytes'=>'integer', 'declared_duration_ms'=>'integer',
            'attempt'=>'integer', 'property_id'=>'integer', 'draft_id'=>'integer', 'actor_id'=>'integer',
            'expires_at'=>'immutable_datetime', 'work_until'=>'immutable_datetime',
            'retired_at'=>'immutable_datetime', 'cleaned_at'=>'immutable_datetime',
            'session_uri'=>'encrypted', 'renditions'=>'array',
        ];
    }

    public function sourcePath(): string
    {
        return "listing-video-intake/$this->id/source";
    }

    public function derivativePath(string $name, ?int $attempt = null): string
    {
        $attempt ??= $this->attempt;
        return "listing-video-output/$this->id/$attempt/$name";
    }

    public function statusData(bool $preview = false): array
    {
        return [
            'id'=>$this->id, 'file_key'=>$this->file_key, 'state'=>$this->state,
            'review'=>$this->review, 'bytes'=>$this->bytes, 'duration_ms'=>$this->duration_ms ?? $this->declared_duration_ms,
            'expires_at'=>$this->expires_at->toIso8601String(),
            ...($this->state === 'ready' && $preview ? $this->playbackData() : []),
        ];
    }

    public function publiclyPlayable(?Property $listing): bool
    {
        return config('listing_video.playback') && $this->active && $this->state === 'ready'
            && $this->review === 'approved' && $listing?->isPubliclyVisible()
            && $this->property_id === (int) $listing->id && $this->actor_id === (int) $listing->user_id
            && !SupportModerationAction::query()->where('listing_video_id', $this->id)->effective()->exists();
    }

    public function playbackData(?string $base = null): array
    {
        $base ??= url("/api/listing-videos/$this->id");

        return [
            'id'=>$this->id, 'duration_ms'=>(int) $this->duration_ms,
            'poster_url'=>"$base/poster",
            'renditions'=>array_map(fn ($quality, $facts) => ['quality'=>$quality, 'url'=>"$base/$quality", ...$facts],
                array_keys($this->renditions ?? []), array_values($this->renditions ?? [])),
        ];
    }
}
