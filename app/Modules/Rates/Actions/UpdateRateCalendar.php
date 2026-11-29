<?php

declare(strict_types=1);

namespace App\Modules\Rates\Actions;

use App\Modules\Audit\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\RoomType;
use App\Modules\Property\Models\Property;
use App\Modules\Rates\DTOs\RateCalendarResultData;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Rates\Models\RatePrice;
use App\Modules\Rates\Models\RateRestriction;
use App\Modules\Rates\Services\RateCalendarVersion;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes a rate plan's daily prices and restrictions (RTE-02, RTE-03).
 *
 * - bulk(): set or clear the price and any restriction fields on a range of nights for several
 *   room types, optionally only on some weekdays (seasons and weekend pricing).
 * - copy(): repeat a source pattern of nights forward until a date ("copy forward").
 *
 * Both run in one transaction with the rate plan row locked, check the If-Match version first
 * (spec §8.1), write only the cells that actually change, and record one audit entry with the
 * old and new values and the reason (RTE-09).
 */
final class UpdateRateCalendar
{
    /** Changed cells listed in the audit entry; the total is always recorded. */
    public const AUDIT_CELL_LIMIT = 200;

    private const RESTRICTION_DEFAULTS = [
        'closed' => false,
        'closed_to_arrival' => false,
        'closed_to_departure' => false,
        'min_stay' => null,
        'max_stay' => null,
        'min_advance_days' => null,
        'max_advance_days' => null,
    ];

    public function __construct(private readonly RateCalendarVersion $version) {}

    /**
     * @param  list<int>  $roomTypeIds
     * @param  list<int>|null  $weekdays  ISO days (1 = Monday … 7 = Sunday); null for every night
     * @param  array<string, mixed>  $changes  `price_minor` (int sets an override, null clears it) and any restriction fields
     */
    public function bulk(
        User $actor,
        Property $property,
        RatePlan $plan,
        array $roomTypeIds,
        CarbonImmutable $from,
        CarbonImmutable $to,
        ?array $weekdays,
        array $changes,
        ?string $reason,
        string $ifMatch,
    ): RateCalendarResultData {
        $dates = [];
        foreach (CarbonPeriod::create($from, $to) as $date) {
            if ($weekdays === null || in_array($date->dayOfWeekIso, $weekdays, true)) {
                $dates[] = $date->toDateString();
            }
        }

        $restrictionChanges = array_intersect_key($changes, self::RESTRICTION_DEFAULTS);
        $cells = [];
        foreach ($roomTypeIds as $roomTypeId) {
            foreach ($dates as $date) {
                $cells[] = [
                    'room_type_id' => $roomTypeId,
                    'date' => $date,
                    'price' => array_key_exists('price_minor', $changes) ? ['value' => $changes['price_minor']] : null,
                    'restrictions' => $restrictionChanges,
                    'replace' => false,
                ];
            }
        }

        return $this->write($actor, $property, $plan, $cells, $ifMatch, 'rates_changed', [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'weekdays' => $weekdays,
            'set' => $changes,
            'reason' => $reason,
        ]);
    }

    /**
     * Repeat the nights from $sourceFrom to $sourceTo (prices and restrictions, including the
     * absence of an override) on every following night until $until.
     *
     * @param  list<int>  $roomTypeIds
     */
    public function copy(
        User $actor,
        Property $property,
        RatePlan $plan,
        array $roomTypeIds,
        CarbonImmutable $sourceFrom,
        CarbonImmutable $sourceTo,
        CarbonImmutable $until,
        ?string $reason,
        string $ifMatch,
    ): RateCalendarResultData {
        $source = [$sourceFrom->toDateString(), $sourceTo->toDateString()];
        $length = (int) $sourceFrom->diffInDays($sourceTo) + 1;

        $prices = RatePrice::query()->where('rate_plan_id', $plan->id)->whereIn('room_type_id', $roomTypeIds)->whereBetween('date', $source)->get()
            ->keyBy(fn (RatePrice $row): string => $row->room_type_id.'|'.$row->date->toDateString());
        $restrictions = RateRestriction::query()->where('rate_plan_id', $plan->id)->whereIn('room_type_id', $roomTypeIds)->whereBetween('date', $source)->get()
            ->keyBy(fn (RateRestriction $row): string => $row->room_type_id.'|'.$row->date->toDateString());

        $cells = [];
        $offset = 0;
        foreach (CarbonPeriod::create($sourceTo->addDay(), $until) as $date) {
            $sourceDate = $sourceFrom->addDays($offset % $length)->toDateString();
            $offset++;

            foreach ($roomTypeIds as $roomTypeId) {
                $key = $roomTypeId.'|'.$sourceDate;
                /** @var RatePrice|null $price */
                $price = $prices->get($key);
                /** @var RateRestriction|null $restriction */
                $restriction = $restrictions->get($key);

                $cells[] = [
                    'room_type_id' => $roomTypeId,
                    'date' => $date->toDateString(),
                    'price' => ['value' => $price?->price_minor],
                    'restrictions' => $restriction === null ? self::RESTRICTION_DEFAULTS : $restriction->only(RateRestriction::FIELDS),
                    'replace' => true,
                ];
            }
        }

        return $this->write($actor, $property, $plan, $cells, $ifMatch, 'rates_copied', [
            'source_from' => $source[0],
            'source_to' => $source[1],
            'until' => $until->toDateString(),
            'reason' => $reason,
        ]);
    }

    /**
     * @param  list<array{room_type_id: int, date: string, price: array{value: mixed}|null, restrictions: array<string, mixed>, replace: bool}>  $cells
     * @param  array<string, mixed>  $summary
     */
    private function write(User $actor, Property $property, RatePlan $plan, array $cells, string $ifMatch, string $event, array $summary): RateCalendarResultData
    {
        return DB::transaction(function () use ($actor, $property, $plan, $cells, $ifMatch, $event, $summary): RateCalendarResultData {
            // Serialise edits of the same plan, then make sure nobody changed it since the screen loaded.
            RatePlan::query()->whereKey($plan->id)->lockForUpdate()->first();

            if ($this->version->of($plan) !== $ifMatch) {
                throw new ProblemException(412, 'rates_changed', 'Rates changed',
                    'Someone changed these rates after you loaded them. Reload the grid and try again.');
            }

            if ($cells === []) {
                return new RateCalendarResultData(0, $ifMatch);
            }

            $roomTypeIds = array_values(array_unique(array_column($cells, 'room_type_id')));
            $dates = array_column($cells, 'date');
            $range = [min($dates), max($dates)];

            $prices = RatePrice::query()->where('rate_plan_id', $plan->id)->whereIn('room_type_id', $roomTypeIds)->whereBetween('date', $range)->get()
                ->keyBy(fn (RatePrice $row): string => $row->room_type_id.'|'.$row->date->toDateString());
            $restrictions = RateRestriction::query()->where('rate_plan_id', $plan->id)->whereIn('room_type_id', $roomTypeIds)->whereBetween('date', $range)->get()
                ->keyBy(fn (RateRestriction $row): string => $row->room_type_id.'|'.$row->date->toDateString());

            $now = now();
            $owned = ['organization_id' => $property->organization_id, 'property_id' => $property->id, 'rate_plan_id' => $plan->id];
            $priceUpserts = $priceDeletes = $restrictionUpserts = $restrictionDeletes = $diffs = $badStay = [];
            $changedCells = [];

            foreach ($cells as $cell) {
                $key = $cell['room_type_id'].'|'.$cell['date'];

                if ($cell['price'] !== null) {
                    /** @var RatePrice|null $existing */
                    $existing = $prices->get($key);
                    $new = $cell['price']['value'] === null ? null : (int) $cell['price']['value'];
                    $old = $existing?->price_minor;

                    if ($new !== $old) {
                        $changedCells[$key] = true;
                        $diffs[] = [$cell['room_type_id'], $cell['date'], 'price_minor', $old, $new];

                        if ($new === null && $existing !== null) {
                            $priceDeletes[] = $existing->id;
                        } elseif ($new !== null) {
                            $priceUpserts[] = [...$owned, 'room_type_id' => $cell['room_type_id'], 'date' => $cell['date'], 'price_minor' => $new,
                                'version' => ($existing->version ?? 0) + 1, 'updated_by' => $actor->id, 'created_at' => $now, 'updated_at' => $now];
                        }
                    }
                }

                if ($cell['restrictions'] === [] && ! $cell['replace']) {
                    continue;
                }

                /** @var RateRestriction|null $existing */
                $existing = $restrictions->get($key);
                $current = $existing === null ? self::RESTRICTION_DEFAULTS : $existing->only(RateRestriction::FIELDS);
                $next = [...($cell['replace'] ? self::RESTRICTION_DEFAULTS : $current), ...$cell['restrictions']];
                $next = $this->normalise($next);

                if ($next['min_stay'] !== null && $next['max_stay'] !== null && $next['max_stay'] < $next['min_stay']) {
                    $badStay[] = $cell['date'];

                    continue;
                }

                if ($next == $current) {
                    continue;
                }

                $changedCells[$key] = true;
                foreach ($next as $field => $value) {
                    if ($value !== $current[$field]) {
                        $diffs[] = [$cell['room_type_id'], $cell['date'], $field, $current[$field], $value];
                    }
                }

                if ($next == self::RESTRICTION_DEFAULTS) {
                    if ($existing !== null) {
                        $restrictionDeletes[] = $existing->id;
                    }
                } else {
                    $restrictionUpserts[] = [...$owned, 'room_type_id' => $cell['room_type_id'], 'date' => $cell['date'], ...$next,
                        'version' => ($existing->version ?? 0) + 1, 'updated_by' => $actor->id, 'created_at' => $now, 'updated_at' => $now];
                }
            }

            if ($badStay !== []) {
                $nights = count(array_unique($badStay));
                throw ValidationException::withMessages([
                    'max_stay' => "The maximum stay would be below the minimum stay on {$nights} ".($nights === 1 ? 'night' : 'nights').' (first: '.min($badStay).').',
                ]);
            }

            foreach (array_chunk($priceUpserts, 500) as $chunk) {
                RatePrice::query()->upsert($chunk, ['rate_plan_id', 'room_type_id', 'date'], ['price_minor', 'version', 'updated_by', 'updated_at']);
            }
            foreach (array_chunk($restrictionUpserts, 500) as $chunk) {
                RateRestriction::query()->upsert($chunk, ['rate_plan_id', 'room_type_id', 'date'], [...RateRestriction::FIELDS, 'version', 'updated_by', 'updated_at']);
            }
            if ($priceDeletes !== []) {
                RatePrice::query()->whereKey($priceDeletes)->delete();
            }
            if ($restrictionDeletes !== []) {
                RateRestriction::query()->whereKey($restrictionDeletes)->delete();
            }

            if ($changedCells !== []) {
                $this->version->bump($plan);
                $this->audit($actor, $property, $plan, $event, $summary, $diffs, count($changedCells));
            }

            return new RateCalendarResultData(count($changedCells), $this->version->of($plan));
        });
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{closed: bool, closed_to_arrival: bool, closed_to_departure: bool, min_stay: int|null, max_stay: int|null, min_advance_days: int|null, max_advance_days: int|null}
     */
    private function normalise(array $values): array
    {
        $int = fn (mixed $value): ?int => $value === null || $value === '' ? null : (int) $value;

        return [
            'closed' => (bool) $values['closed'],
            'closed_to_arrival' => (bool) $values['closed_to_arrival'],
            'closed_to_departure' => (bool) $values['closed_to_departure'],
            'min_stay' => $int($values['min_stay']),
            'max_stay' => $int($values['max_stay']),
            'min_advance_days' => $int($values['min_advance_days']),
            'max_advance_days' => $int($values['max_advance_days']),
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  list<array{0: int, 1: string, 2: string, 3: mixed, 4: mixed}>  $diffs
     */
    private function audit(User $actor, Property $property, RatePlan $plan, string $event, array $summary, array $diffs, int $cellsChanged): void
    {
        /** @var Collection<int, string> $codes */
        $codes = RoomType::withTrashed()->whereIn('id', array_unique(array_column($diffs, 0)))->pluck('code', 'id');

        $listed = array_map(fn (array $diff): array => [
            'room_type' => $codes[$diff[0]] ?? (string) $diff[0],
            'date' => $diff[1],
            'field' => $diff[2],
            'old' => $diff[3],
            'new' => $diff[4],
        ], array_slice($diffs, 0, self::AUDIT_CELL_LIMIT));

        $what = $event === 'rates_copied' ? 'copied forward' : 'changed';
        $description = "Rate plan {$plan->code}: rates {$what} on {$cellsChanged} room-type ".($cellsChanged === 1 ? 'night' : 'nights')
            .' ('.$codes->unique()->sort()->implode(', ').')';

        Audit::record(Audit::DATA, $event, $description, $plan, [
            ...$summary,
            'cells_changed' => $cellsChanged,
            'changes' => $listed,
            'changes_truncated' => count($diffs) > self::AUDIT_CELL_LIMIT,
        ], $actor, $property);
    }
}
