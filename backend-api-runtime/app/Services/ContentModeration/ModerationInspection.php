<?php

namespace App\Services\ContentModeration;

/** Request-local human fields are deliberately excluded from the public DTO. */
final readonly class ModerationInspection
{
    public function __construct(
        public string $surface,
        public ModerationDecision $decision,
        public int $catalogRevision = 0,
        public array $categories = [],
        private array $humanFields = [],
        private array $maskedValues = [],
    ) {}

    public function sanitizedFields(): array { return $this->maskedValues; }
    public function pendingFields(): array { return $this->humanFields; }
    public function approved(): self
    {
        return new self($this->surface, new ModerationDecision('allow', reason: 'human_approved'),
            $this->catalogRevision, $this->categories, $this->humanFields, $this->maskedValues);
    }
    public function toArray(?int $eventId = null): array
    {
        return $this->decision->toArray() + [
            'surface' => $this->surface, 'catalog_revision' => $this->catalogRevision,
            'categories' => $this->categories, 'masked_fields' => array_keys($this->maskedValues), 'event_id' => $eventId,
        ];
    }
}
