<?php

namespace App\Services\ContentModeration;

/** Content-free DTO. A match never grants permission to punish an account. */
final readonly class ModerationDecision
{
    public function __construct(
        public string $action,
        public array $ruleIds = [],
        public array $fields = [],
        public bool $needsReview = false,
        public ?string $reason = null,
    ) {}

    public function toArray(): array
    {
        return ['action' => $this->action, 'rule_ids' => $this->ruleIds, 'fields' => $this->fields,
            'needs_review' => $this->needsReview, 'reason' => $this->reason];
    }
}
