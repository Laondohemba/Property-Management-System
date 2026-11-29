<?php

declare(strict_types=1);

namespace App\Modules\Rates\Models;

use App\Support\Tenancy\BelongsToProperty;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A daily price override (RTE-02): for one rate plan, room type and night, it replaces the
 * plan's base price. Occupancy supplements and the plan's min/max still apply (spec §6.3).
 * Written only by UpdateRateCalendar.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $property_id
 * @property int $rate_plan_id
 * @property int $room_type_id
 * @property Carbon $date
 * @property int $price_minor
 * @property int $version
 * @property int|null $updated_by
 */
#[Fillable(['organization_id', 'property_id', 'rate_plan_id', 'room_type_id', 'date', 'price_minor', 'version', 'updated_by'])]
class RatePrice extends Model
{
    use BelongsToProperty;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'price_minor' => 'integer',
            'version' => 'integer',
        ];
    }
}
