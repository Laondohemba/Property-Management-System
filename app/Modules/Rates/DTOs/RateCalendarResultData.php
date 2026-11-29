<?php

declare(strict_types=1);

namespace App\Modules\Rates\DTOs;

use Spatie\LaravelData\Data;

class RateCalendarResultData extends Data
{
    public function __construct(
        /** Room-type nights whose price or restrictions actually changed. */
        public int $cells_changed,
        /** The grid's new version, for the next If-Match. */
        public string $version,
    ) {}
}
