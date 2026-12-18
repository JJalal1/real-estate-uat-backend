<?php

namespace App\Services;

class ReminderSweep
{
    public function __construct(
        private BrokerAvailabilityService $availability,
        private DeadlineReminderService $deadlines,
        private BrokerCustomerFollowupService $followups,
        private BrokerDealService $deals,
    ) {}

    public function run(): void
    {
        $this->availability->requestSweep();
        $this->deadlines->receivables();
        $this->followups->sweep();
        $this->deals->remindSupportOfPendingPrices();
    }
}
