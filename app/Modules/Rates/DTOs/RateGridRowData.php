<?php

declare(strict_types=1);

namespace App\Modules\Rates\DTOs;

use Spatie\LaravelData\Data;

class RateGridRowData extends Data
{
    /**
     * @param  array<int, RateGridDayData>  $days  one per date of the grid, in order
     */
    public function __construct(
        public RoomTypeOptionData $room_type,
        /** The plan's base price for this room type, used on nights without an override. */
        public int $base_price_minor,
        public array $days,
    ) {}
}
