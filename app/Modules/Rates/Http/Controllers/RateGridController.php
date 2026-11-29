<?php

declare(strict_types=1);

namespace App\Modules\Rates\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Enums\Permission;
use App\Modules\Rates\Actions\UpdateRateCalendar;
use App\Modules\Rates\DTOs\RateGridMetaData;
use App\Modules\Rates\DTOs\RatePlanRefData;
use App\Modules\Rates\Http\Requests\RateGridCopyRequest;
use App\Modules\Rates\Http\Requests\RateGridRequest;
use App\Modules\Rates\Http\Requests\RateGridUpdateRequest;
use App\Modules\Rates\Models\RatePlan;
use App\Modules\Rates\Services\RateGrid;
use App\Support\Http\Bff;
use App\Support\Http\ProblemException;
use App\Support\PropertyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * /bff/rates/grid (spec §8.2): daily prices and restrictions per rate plan (RTE-02, RTE-03),
 * with optimistic locking through ETag / If-Match (spec §8.1).
 */
class RateGridController extends Controller implements HasMiddleware
{
    public function __construct(private readonly PropertyContext $context) {}

    public static function middleware(): array
    {
        return [new Middleware('can:'.Permission::RatesManage->value)];
    }

    public function index(RateGridRequest $request, RateGrid $grid): JsonResponse
    {
        $property = $this->context->require();
        $plans = RatePlan::forProperty($property)->orderByDesc('is_active')->orderBy('sort_order')->orderBy('name')->get();
        $meta = new RateGridMetaData($plans->map(fn (RatePlan $plan): RatePlanRefData => new RatePlanRefData($plan->public_id, $plan->name, $plan->code, $plan->is_active))->all());

        $chosen = $request->validated('rate_plan_id');
        $plan = is_string($chosen) ? $plans->firstWhere('public_id', $chosen) : $plans->first();

        if (! $plan instanceof RatePlan) {
            throw new ProblemException(404, 'no_rate_plans', 'No rate plans', 'Create a rate plan before editing rates.');
        }

        $data = $grid->build($property, $plan, $request->from(), $request->to());

        return Bff::respond($data, $meta)->setEtag(trim($data->version, '"'));
    }

    /**
     * PUT /bff/rates/grid: bulk change. Requires If-Match with the grid's version.
     */
    public function update(RateGridUpdateRequest $request, UpdateRateCalendar $calendar): JsonResponse
    {
        $plan = $request->ratePlan();

        $result = $calendar->bulk(
            $this->actor($request),
            $this->context->require(),
            $plan,
            $request->roomTypeIds($plan),
            $request->from(),
            $request->to(),
            $request->weekdays(),
            $request->changes(),
            $request->reason(),
            $this->ifMatch($request),
        );

        return Bff::respond($result)->setEtag(trim($result->version, '"'));
    }

    /**
     * POST /bff/rates/grid/copy: copy a pattern of nights forward. Requires If-Match.
     */
    public function copy(RateGridCopyRequest $request, UpdateRateCalendar $calendar): JsonResponse
    {
        $plan = $request->ratePlan();

        $result = $calendar->copy(
            $this->actor($request),
            $this->context->require(),
            $plan,
            $request->roomTypeIds($plan),
            $request->sourceFrom(),
            $request->sourceTo(),
            $request->until(),
            $request->reason(),
            $this->ifMatch($request),
        );

        return Bff::respond($result)->setEtag(trim($result->version, '"'));
    }

    private function ifMatch(Request $request): string
    {
        $value = trim((string) $request->header('If-Match', ''));

        if ($value === '') {
            throw new ProblemException(428, 'precondition_required', 'If-Match required',
                'Send the grid version as If-Match so changes made by others are not overwritten.');
        }

        // Accept the version with or without quotes, and weak validators.
        $value = preg_replace('/^W\//', '', $value) ?? $value;

        return '"'.trim($value, '"').'"';
    }
}
