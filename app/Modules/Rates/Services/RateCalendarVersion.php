<?php

declare(strict_types=1);

namespace App\Modules\Rates\Services;

use App\Modules\Rates\Models\RatePlan;
use Illuminate\Support\Facades\DB;

/**
 * The version of a rate plan's calendar, used for optimistic locking (spec §8.1): the grid
 * hands it out, and a change must send it back as If-Match. It is built from the plan's
 * calendar_version counter (bumped by every calendar change) and the plan's base prices, so a
 * stale screen gets 412 instead of overwriting someone else's work.
 */
final class RateCalendarVersion
{
    public function of(RatePlan $plan): string
    {
        $counter = (int) DB::table('rate_plans')->where('id', $plan->id)->value('calendar_version');
        $base = DB::table('rate_plan_room_types')->where('rate_plan_id', $plan->id)
            ->selectRaw('count(*) as c, coalesce(sum(base_price_minor), 0) as s, max(updated_at) as m')
            ->first();

        $fingerprint = implode('|', [$plan->id, $counter, $base->c ?? 0, $base->s ?? 0, $base->m ?? '']);

        return '"'.substr(hash('sha256', $fingerprint), 0, 20).'"';
    }

    /** Called inside the transaction that changed the calendar. */
    public function bump(RatePlan $plan): void
    {
        DB::table('rate_plans')->where('id', $plan->id)->increment('calendar_version');
    }
}
