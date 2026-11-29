<?php

declare(strict_types=1);

namespace App\Modules\Rates\DTOs;

use Spatie\LaravelData\Data;

/**
 * One room type on one night of a rate plan: price, restrictions and units left.
 */
class RateGridDayData extends Data
{
    public function __construct(
        public string $date,
        /** Price for the base occupancy that night: the override, or the plan's base price. */
        public int $price_minor,
        public bool $is_override,
        /** Units not sold or blocked (from inventory); null when the ledger has no row yet. */
        public ?int $available,
        public bool $closed,
        public bool $closed_to_arrival,
        public bool $closed_to_departure,
        public ?int $min_stay,
        public ?int $max_stay,
        public ?int $min_advance_days,
        public ?int $max_advance_days,
    ) {}
}
