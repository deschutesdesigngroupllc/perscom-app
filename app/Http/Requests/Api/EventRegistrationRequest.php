<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Models\Enums\EventRegistrationStatus;
use Closure;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Orion\Http\Requests\Request;
use Throwable;

use function in_array;
use function is_numeric;
use function is_string;

class EventRegistrationRequest extends Request
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();

        if (in_array($this->route()?->getActionMethod(), ['index', 'search'], true)) {
            return [
                'occurrence' => $this->occurrenceRules(),
            ];
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    public function commonRules(): array
    {
        return [
            'user_id' => 'integer|exists:users,id',
            'status' => ['string', $this->memberStatusRule()],
            'occurrence' => $this->occurrenceRules(),
            'whole_series' => 'boolean',
            'updated_at' => 'date',
            'created_at' => 'date',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function storeRules(): array
    {
        return [
            'user_id' => 'required|integer|exists:users,id',
            'status' => ['required', 'string', $this->memberStatusRule()],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function updateRules(): array
    {
        return [
            'status' => ['required', 'string', $this->memberStatusRule()],
        ];
    }

    protected function memberStatusRule(): Enum
    {
        return Rule::enum(EventRegistrationStatus::class)->only(EventRegistrationStatus::memberResponses());
    }

    /**
     * @return array<int, mixed>
     */
    protected function occurrenceRules(): array
    {
        return [
            'nullable',
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_numeric($value)) {
                    return;
                }

                if (! is_string($value)) {
                    $fail('The occurrence must be a unix timestamp or a date.');

                    return;
                }

                try {
                    Date::parse($value);
                } catch (Throwable) {
                    $fail('The occurrence must be a unix timestamp or a date.');
                }
            },
        ];
    }
}
