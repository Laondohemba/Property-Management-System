<?php

declare(strict_types=1);

namespace App\Modules\Rates\Services;

use App\Modules\Inventory\Models\RoomTypeInventory;
use App\Modules\Property\Models\Property;
use App\Modules\Rates\DTOs\RateGridData;
use App\Modules\Rates\DTOs\RateGridDayData;
use App\Modules\Rates\DTOs\RateGridRowData;
use App\Modules\Rates\DTOs\RatePlanRefData;
use App\Modules\Rates\DTOs\RoomTypeOptionData;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Rates\Models\RatePlanRoomType;
use App\Modules\Rates\Models\RatePrice;
use App\Modules\Rates\Models\RateRestriction;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;

/**
 * Builds the rates grid for one plan (spec §8.2): effective price, restrictions and units left
 * per room type and night, in three queries.
 */
final class RateGrid
{
    public function __construct(private readonly RateCalendarVersion $version) {}

    public function build(Property $property, RatePlan $plan, CarbonImmutable $from, CarbonImmutable $to): RateGridData
    {
        $dates = array_map(fn ($date): string => $date->toDateString(), iterator_to_array(CarbonPeriod::create($from, $to)));
        $range = [$from->toDateString(), $to->toDateString()];

        $prices = $plan->prices()->with('roomType')->get()
            ->sortBy(fn (RatePlanRoomType $price): string => sprintf('%06d %s', $price->roomType->sort_order, $price->roomType->name))
            ->values();
        $roomTypeIds = $prices->pluck('room_type_id')->all();

        $overrides = RatePrice::query()->where('rate_plan_id', $plan->id)->whereBetween('date', $range)->get()
            ->keyBy(fn (RatePrice $row): string => $row->room_type_id.'|'.$row->date->toDateString());
        $restrictions = RateRestriction::query()->where('rate_plan_id', $plan->id)->whereBetween('date', $range)->get()
            ->keyBy(fn (RateRestriction $row): string => $row->room_type_id.'|'.$row->date->toDateString());
        $inventory = RoomTypeInventory::query()->whereIn('room_type_id', $roomTypeIds)->whereBetween('date', $range)->get()
            ->keyBy(fn (RoomTypeInventory $row): string => $row->room_type_id.'|'.$row->date->toDateString());

        $rows = $prices->map(function (RatePlanRoomType $price) use ($dates, $overrides, $restrictions, $inventory): RateGridRowData {
            $days = array_map(function (string $date) use ($price, $overrides, $restrictions, $inventory): RateGridDayData {
                $key = $price->room_type_id.'|'.$date;
                /** @var RatePrice|null $override */
                $override = $overrides->get($key);
                /** @var RateRestriction|null $restriction */
                $restriction = $restrictions->get($key);
                /** @var RoomTypeInventory|null $units */
                $units = $inventory->get($key);

                return new RateGridDayData(
                    date: $date,
                    price_minor: $override !== null ? $override->price_minor : $price->base_price_minor,
                    is_override: $override !== null,
                    available: $units?->available(),
                    closed: $restriction !== null && $restriction->closed,
                    closed_to_arrival: $restriction !== null && $restriction->closed_to_arrival,
                    closed_to_departure: $restriction !== null && $restriction->closed_to_departure,
                    min_stay: $restriction?->min_stay,
                    max_stay: $restriction?->max_stay,
                    min_advance_days: $restriction?->min_advance_days,
                    max_advance_days: $restriction?->max_advance_days,
                );
            }, $dates);

            return new RateGridRowData(RoomTypeOptionData::fromModel($price->roomType), $price->base_price_minor, $days);
        })->all();

        $first = $property->businessDate();

        return new RateGridData(
            rate_plan: new RatePlanRefData($plan->public_id, $plan->name, $plan->code, $plan->is_active),
            currency: $property->currency,
            from: $from->toDateString(),
            to: $to->toDateString(),
            first_date: $first->toDateString(),
            last_date: $first->addDays(max(1, (int) config('pms.inventory.horizon_days')) - 1)->toDateString(),
            min_price_minor: $plan->min_price_minor,
            max_price_minor: $plan->max_price_minor,
            dates: $dates,
            rows: $rows,
            version: $this->version->of($plan),
        );
    }
}
