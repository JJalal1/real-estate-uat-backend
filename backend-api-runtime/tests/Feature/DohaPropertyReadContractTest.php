<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Services\DohaPropertyReadContract;
use Tests\TestCase;

class DohaPropertyReadContractTest extends TestCase
{
    public function test_the_two_contracts_cover_the_real_model_global_scope_without_private_columns(): void
    {
        $query = Property::query()->select(['id', 'user_id', 'status', 'review_status', 'availability_status'])->toSql();
        $this->assertStringContainsString('"properties"."draft_expires_at" is null', $query);
        $this->assertStringContainsString('"properties"."draft_expires_at" > ?', $query);
        foreach ([DohaPropertyReadContract::WORKER, DohaPropertyReadContract::VIDEO] as $columns) {
            $this->assertContains('draft_expires_at', $columns);
            $this->assertNotContains('contact_phone', $columns);
            $this->assertNotContains('price', $columns);
            $this->assertSame($columns, array_values(array_unique($columns)));
        }
    }

    public function test_reviewed_sql_patch_uses_the_same_columns_and_preserves_the_existing_view_order(): void
    {
        $sql = file_get_contents(base_path('../infra/google-cloud/doha-ai-property-projections.sql'));
        preg_match_all('/ARRAY\[(.*?)\]::text\[\]/s', $sql, $arrays);
        $this->assertCount(2, $arrays[1]);
        foreach ([DohaPropertyReadContract::WORKER, DohaPropertyReadContract::VIDEO] as $index => $columns) {
            preg_match_all("/'([a-z_]+)'/", $arrays[1][$index], $names);
            $this->assertSame($columns, $names[1]);
        }
        $this->assertStringContainsString('ORDER BY attnum', $sql);
        $this->assertStringContainsString('security_invoker=true', $sql);
        $this->assertStringContainsString('GRANT SELECT (draft_expires_at)', $sql);
        $this->assertStringNotContainsString('GRANT SELECT ON public.properties', $sql);
        $this->assertStringNotContainsString('DISABLE ROW LEVEL SECURITY', $sql);
        $this->assertStringNotContainsString('ALTER TABLE', $sql);
    }

    public function test_unknown_service_scope_cannot_select_a_property_contract(): void
    {
        $this->assertFalse(app(DohaPropertyReadContract::class)->satisfied('api'));
        $this->assertFalse(app(DohaPropertyReadContract::class)->satisfied(''));
    }
}
