<?php

declare(strict_types=1);

namespace App\Modules\Rates\Http\Requests;

use App\Modules\Rates\Http\Requests\Concerns\ResolvesRateCalendar;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Copy forward (RTE-02): repeat the nights from source_from to source_to (up to 31) on every
 * following night until `until` (up to 366 nights ahead).
 */
class RateGridCopyRequest extends FormRequest
{
    use ResolvesRateCalendar;

    public const MAX_SOURCE_NIGHTS = 31;

    public const MAX_TARGET_NIGHTS = 366;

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
            'source_from' => ['required', 'date_format:Y-m-d', "after_or_equal:{$first}"],
            'source_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:source_from', function (string $attribute, mixed $value, Closure $fail): void {
                if ($this->nightsBetween('source_from', $value) >= self::MAX_SOURCE_NIGHTS) {
                    $fail('Copy a pattern of at most '.self::MAX_SOURCE_NIGHTS.' nights.');
                }
            }],
            'until' => ['required', 'date_format:Y-m-d', 'after:source_to', "before_or_equal:{$last}", function (string $attribute, mixed $value, Closure $fail): void {
                if ($this->nightsBetween('source_to', $value) > self::MAX_TARGET_NIGHTS) {
                    $fail('Copy forward at most '.self::MAX_TARGET_NIGHTS.' nights at a time.');
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'source_from.after_or_equal' => 'Past nights cannot be copied: start on or after the business date.',
            'until.after' => 'Copy until a date after the pattern ends.',
            'until.before_or_equal' => 'That date is beyond the pricing horizon.',
        ];
    }

    public function sourceFrom(): CarbonImmutable
    {
        return $this->validatedDate('source_from');
    }

    public function sourceTo(): CarbonImmutable
    {
        return $this->validatedDate('source_to');
    }

    public function until(): CarbonImmutable
    {
        return $this->validatedDate('until');
    }

    private function nightsBetween(string $fromField, mixed $to): int
    {
        $from = $this->input($fromField);
        if (! is_string($from) || ! is_string($to) || strtotime($from) === false || strtotime($to) === false) {
            return 0;
        }

        return (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to));
    }
}
