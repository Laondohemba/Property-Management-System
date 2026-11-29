<?php

declare(strict_types=1);

namespace App\Modules\Rates\DTOs;

use Spatie\LaravelData\Data;

class RateGridMetaData extends Data
{
    /**
     * @param  array<int, RatePlanRefData>  $rate_plans  every plan of the property, for the selector
     */
    public function __construct(
        public array $rate_plans,
    ) {}
}
