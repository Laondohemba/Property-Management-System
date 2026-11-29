<?php

declare(strict_types=1);

namespace App\Modules\Rates\DTOs;

use Spatie\LaravelData\Data;

/**
 * Rates grid (GET /bff/rates/grid, spec §8.2): one rate plan's prices, restrictions and units
 * left per room type and night (RTE-02, RTE-03).
 */
class RateGridData extends Data
{
    /**
     * @param  array<int, string>  $dates  YYYY-MM-DD from `from` to `to`
     * @param  array<int, RateGridRowData>  $rows  room types sold under the plan
     */
    public function __construct(
        public RatePlanRefData $rate_plan,
        public string $currency,
        public string $from,
        public string $to,
        /** The business date: earlier nights can no longer change. */
        public string $first_date,
        /** Last night that can be priced. */
        public string $last_date,
        public ?int $min_price_minor,
        public ?int $max_price_minor,
        public array $dates,
        public array $rows,
        /** Send back as If-Match when changing rates; 412 means someone changed them meanwhile. */
        public string $version,
    ) {}
}
