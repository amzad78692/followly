<?php

namespace App\AI;

use App\Models\Admin;
use App\Models\AiUsage;
use App\Notifications\AiBudgetReached;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/**
 * The monthly OpenAI spending cap (OPENAI_MONTHLY_BUDGET_USD). Spend is the sum of the ai_usage log.
 */
class AiBudget
{
    public function limit(): float
    {
        return (float) config('services.openai.monthly_budget_usd');
    }

    public function spent(): float
    {
        return (float) AiUsage::where('date', '>=', now()->startOfMonth()->toDateString())->sum('cost_usd');
    }

    public function reached(): bool
    {
        return $this->limit() > 0 && $this->spent() >= $this->limit();
    }

    /**
     * Email every admin, once per month.
     */
    public function alert(): void
    {
        if (Cache::add('ai:budget-alert:'.now()->format('Y-m'), true, now()->endOfMonth())) {
            Notification::send(Admin::all(), new AiBudgetReached($this->spent(), $this->limit()));
        }
    }
}
