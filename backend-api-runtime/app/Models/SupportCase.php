<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class SupportCase extends Model
{
    protected $fillable = [
        'reference','kind','requester_user_id','requester_name_snapshot','requester_email_snapshot',
        'subject','description','target_type','target_id','reason_code','status','priority',
        'assigned_to_user_id','assigned_to_name_snapshot','sla_due_at','first_response_at',
        'resolved_at','escalated_at','escalation_level','last_activity_at','channel','intake_key','context_property_id','review_task_id','source_thread_id',
    ];

    protected $hidden = ['evidence_snapshot'];

    protected function casts(): array
    {
        return [
            'sla_due_at'=>'datetime','first_response_at'=>'datetime','resolved_at'=>'datetime',
            'report_contacted_at'=>'datetime','escalated_at'=>'datetime','last_activity_at'=>'datetime','escalation_level'=>'integer',
            'evidence_snapshot' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Support cases are retained as support history.'));
    }

    public function visibleToRequester(): bool
    {
        return $this->kind !== 'report' || $this->report_contacted_at !== null;
    }

    public function taskSourceType(): ?string
    {
        if ($this->kind !== 'report') return 'support_ticket';

        return $this->report_contacted_at ? 'report_contact' : null;
    }

    public function messages(): HasMany { return $this->hasMany(SupportCaseMessage::class)->orderBy('id'); }
    public function events(): HasMany { return $this->hasMany(SupportCaseEvent::class)->orderBy('id'); }
}
