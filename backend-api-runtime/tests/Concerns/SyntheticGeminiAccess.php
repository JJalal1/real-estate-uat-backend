<?php

namespace Tests\Concerns;

use App\Services\AiFeatureQuota;
use App\Services\AiProviderAccess;
use App\Services\LegalDocuments;
use Illuminate\Support\Facades\Http;
use Mockery;

trait SyntheticGeminiAccess
{
    protected function setUpSyntheticGeminiAccess(): void
    {
        Http::preventStrayRequests();
        $access = Mockery::mock(AiProviderAccess::class, [$this->app->make(LegalDocuments::class)])->makePartial();
        $access->shouldReceive('authorizeTransfer')->andReturn([])->byDefault();
        $this->app->instance(AiProviderAccess::class, $access);
        $this->partialMock(AiFeatureQuota::class)->shouldReceive('reserve')->andReturnNull()->byDefault();
    }
}
