<?php

namespace App\Services;

use RuntimeException;

final class CloudEventRetryAfter extends RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct('Cloud event is waiting to retry.');
    }
}
