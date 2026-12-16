<?php

namespace Tests\Concerns;

use App\Services\AiProviderAccess;
use Illuminate\Support\Facades\Http;

trait SyntheticGeminiAccess
{
    protected function setUpSyntheticGeminiAccess(): void
    {
        Http::preventStrayRequests();
        $this->partialMock(AiProviderAccess::class)->shouldReceive('authorizeTransfer')->andReturn([])->byDefault();
    }
}
