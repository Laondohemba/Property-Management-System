<?php

declare(strict_types=1);

namespace App\Modules\Rates\Http\Requests;

use App\Modules\Rates\Http\Requests\Concerns\ResolvesRateCalendar;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Bulk change on a range of nights (RTE-02, RTE-03). Only the keys present in `changes` are
 * applied: `price_minor` sets an override (null clears it); restriction fields set or clear
 * that restriction. `weekdays` limits the change to some days of the week.
 */
class RateGridUpdateRequest extends FormRequest
{
    use ResolvesRateCalendar;

    public const MAX_NIGHTS = 366;

    public const CHANGE_KEYS = ['price_minor', 'closed', 'closed_to_arrival', 'closed_to_departure', 'min_stay', 'max_stay', 'min_advance_days', 'max_advance_days'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $first = $this->firstDate()->toDateString();
        $last = $this->lastDate()->toDateString();

        return [
            ...$this->planRules(),
            'from' => ['required', 'date_format:Y-m-d', "after_or_equal:{$first}", "before_or_equal:{$last}"],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', "before_or_equal:{$last}", function (string $attribute, mixed $value, Closure $fail): void {
                $from = $this->input('from');
                if (is_string($from) && is_string($value) && strtotime($from) !== false && strtotime($value) !== false
                    && CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($value)) >= self::MAX_NIGHTS) {
                    $fail('A change can cover at most '.self::MAX_NIGHTS.' nights.');
                }
            }],
            'weekdays' => ['nullable', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'between:1,7', 'distinct'],
            'changes' => ['required', 'array', 'min:1', 'array:'.implode(',', self::CHANGE_KEYS)],
            'changes.price_minor' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'changes.closed' => ['sometimes', 'boolean'],
            'changes.closed_to_arrival' => ['sometimes', 'boolean'],
            'changes.closed_to_departure' => ['sometimes', 'boolean'],
            'changes.min_stay' => ['nullable', 'integer', 'min:1', 'max:99'],
            'changes.max_stay' => ['nullable', 'integer', 'min:1', 'max:365'],
            'changes.min_advance_days' => ['nullable', 'integer', 'min:0', 'max:730'],
            'changes.max_advance_days' => ['nullable', 'integer', 'min:0', 'max:730'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'from.after_or_equal' => 'Past nights cannot be changed: start on or after the business date.',
            'from.before_or_equal' => 'That date is beyond the pricing horizon.',
            'to.before_or_equal' => 'That date is beyond the pricing horizon.',
            'changes.required' => 'Choose at least one thing to change.',
            'changes.min' => 'Choose at least one thing to change.',
        ];
    }

    public function from(): CarbonImmutable
    {
        return $this->validatedDate('from');
    }

    public function to(): CarbonImmutable
    {
        return $this->validatedDate('to');
    }

    /**
     * @return list<int>|null
     */
    public function weekdays(): ?array
    {
        $weekdays = $this->validated('weekdays');

        return is_array($weekdays) && count($weekdays) < 7 ? array_values(array_map('intval', $weekdays)) : null;
    }

    /**
     * Only the keys the client sent, typed.
     *
     * @return array<string, int|bool|null>
     */
    public function changes(): array
    {
        /** @var array<string, mixed> $changes */
        $changes = $this->validated('changes');
        $typed = [];

        foreach ($changes as $key => $value) {
            $typed[$key] = match ($key) {
                'closed', 'closed_to_arrival', 'closed_to_departure' => (bool) $value,
                default => $value === null ? null : (int) $value,
            };
        }

        return $typed;
    }
}
