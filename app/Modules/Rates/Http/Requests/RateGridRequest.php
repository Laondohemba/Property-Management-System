<?php

declare(strict_types=1);

namespace App\Modules\Rates\Http\Requests;

use App\Support\PropertyContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** ?rate_plan_id=&from=&to= (at most 62 nights). Without a plan, the first one is shown. */
class RateGridRequest extends FormRequest
{
    public const MAX_NIGHTS = 62;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'rate_plan_id' => ['nullable', 'string', Rule::exists('rate_plans', 'public_id')
                ->where('property_id', app(PropertyContext::class)->require()->id)->whereNull('deleted_at')],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', function (string $attribute, mixed $value, Closure $fail): void {
                $from = $this->input('from');
                if (is_string($from) && is_string($value) && strtotime($from) !== false
                    && CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($value)) >= self::MAX_NIGHTS) {
                    $fail('Show at most '.self::MAX_NIGHTS.' nights at a time.');
                }
            }],
        ];
    }

    public function from(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $this->validated('from'));
    }

    public function to(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $this->validated('to'));
    }
}
