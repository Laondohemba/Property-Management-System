<?php

declare(strict_types=1);

namespace App\Modules\Rates\Http\Requests\Concerns;

use App\Modules\Rates\Models\RatePlan;
use App\Support\PropertyContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Shared pieces for rate calendar changes: the plan, the room types it sells, and the editable
 * date window (from the business date to the end of the horizon).
 *
 * @mixin FormRequest
 */
trait ResolvesRateCalendar
{
    protected function firstDate(): CarbonImmutable
    {
        return app(PropertyContext::class)->require()->businessDate();
    }

    protected function lastDate(): CarbonImmutable
    {
        return $this->firstDate()->addDays(max(1, (int) config('pms.inventory.horizon_days')) - 1);
    }

    /**
     * @return array<string, array<mixed>>
     */
    protected function planRules(): array
    {
        $propertyId = app(PropertyContext::class)->require()->id;

        return [
            'rate_plan_id' => ['required', 'string', Rule::exists('rate_plans', 'public_id')->where('property_id', $propertyId)->whereNull('deleted_at')],
            'room_type_ids' => ['required', 'array', 'min:1', 'max:100'],
            'room_type_ids.*' => ['string', 'distinct'],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function ratePlan(): RatePlan
    {
        return RatePlan::forProperty(app(PropertyContext::class)->require())
            ->where('public_id', (string) $this->validated('rate_plan_id'))
            ->firstOrFail();
    }

    /**
     * Internal ids of the chosen room types; each must be sold under the plan.
     *
     * @return list<int>
     */
    public function roomTypeIds(RatePlan $plan): array
    {
        /** @var list<string> $publicIds */
        $publicIds = $this->validated('room_type_ids');

        $ids = $plan->prices()
            ->join('room_types', 'room_types.id', '=', 'rate_plan_room_types.room_type_id')
            ->whereIn('room_types.public_id', $publicIds)
            ->pluck('rate_plan_room_types.room_type_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $ids = array_values($ids);

        if (count($ids) !== count($publicIds)) {
            throw ValidationException::withMessages(['room_type_ids' => 'Choose room types that are sold under this rate plan.']);
        }

        return $ids;
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) && trim($reason) !== '' ? trim($reason) : null;
    }

    protected function validatedDate(string $field): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $this->validated($field));
    }
}
