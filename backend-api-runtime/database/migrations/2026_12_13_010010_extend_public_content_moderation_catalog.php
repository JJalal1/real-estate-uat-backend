<?php

use App\Models\ContentModerationCatalog;
use App\Models\ContentModerationRule;
use App\Services\ContentModeration\ModerationCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function (): void {
            $catalog = ContentModerationCatalog::query()->lockForUpdate()->findOrFail(1);
            $rules = require resource_path('content_moderation/package_i_public.php');
            $installed = ContentModerationRule::query()->whereIn('key', array_column($rules, 'key'))
                ->pluck('key')->flip();
            $newRules = array_values(array_filter($rules, fn (array $rule): bool => !$installed->has($rule['key'])));
            if ($newRules === []) {
                return;
            }

            $timestamp = now();
            ContentModerationRule::query()->insert(array_map(fn (array $rule): array => [
                ...$rule, 'surfaces' => json_encode($rule['surfaces'], JSON_THROW_ON_ERROR),
                'created_at' => $timestamp, 'updated_at' => $timestamp,
            ], $newRules));

            $reader = app(ModerationCatalog::class);
            $reader->validateCandidate($reader->readCatalog($catalog));
            // Snapshots check this revision before reading their cached rules.
            $catalog->increment('revision');
        }, 3);
    }

    public function down(): void
    {
        // Moderators own these editable rows after installation, and immutable
        // decisions may reference their keys. Use the catalog controls to roll back policy.
    }
};
