<?php

declare(strict_types=1);

namespace App\Modules\Rates\Models;

use App\Support\Tenancy\BelongsToProperty;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Restrictions for one rate plan, room type and night (RTE-03). Following industry convention
 * (spec §6.3): closed applies to every night of a stay, closed-to-arrival, min/max stay and
 * advance purchase to the arrival date, closed-to-departure to the departure date.
 * Written only by UpdateRateCalendar.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $property_id
 * @property int $rate_plan_id
 * @property int $room_type_id
 * @property Carbon $date
 * @property bool $closed
 * @property bool $closed_to_arrival
 * @property bool $closed_to_departure
 * @property int|null $min_stay
 * @property int|null $max_stay
 * @property int|null $min_advance_days
 * @property int|null $max_advance_days
 * @property int $version
 * @property int|null $updated_by
 */
#[Fillable([
    'organization_id', 'property_id', 'rate_plan_id', 'room_type_id', 'date', 'closed', 'closed_to_arrival',
    'closed_to_departure', 'min_stay', 'max_stay', 'min_advance_days', 'max_advance_days', 'version', 'updated_by',
])]
class RateRestriction extends Model
{
    use BelongsToProperty;

    public const FIELDS = ['closed', 'closed_to_arrival', 'closed_to_departure', 'min_stay', 'max_stay', 'min_advance_days', 'max_advance_days'];

    /** True when the row restricts nothing and can be deleted. */
    public function isEmpty(): bool
    {
        return ! $this->closed && ! $this->closed_to_arrival && ! $this->closed_to_departure
            && $this->min_stay === null && $this->max_stay === null
            && $this->min_advance_days === null && $this->max_advance_days === null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'closed' => 'boolean',
            'closed_to_arrival' => 'boolean',
            'closed_to_departure' => 'boolean',
            'min_stay' => 'integer',
            'max_stay' => 'integer',
            'min_advance_days' => 'integer',
            'max_advance_days' => 'integer',
            'version' => 'integer',
        ];
    }
}
