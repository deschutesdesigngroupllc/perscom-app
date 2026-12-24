<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Models\Enums\EventRegistrationStatus;
use Illuminate\Validation\Rule;
use Orion\Http\Requests\Request;

class EventRegistrationRequest extends Request
{
    /**
     * @return array<string, mixed>
     */
    public function commonRules(): array
    {
        return [
            'user_id' => 'integer|exists:users,id',
            'status' => ['string', Rule::in(collect(EventRegistrationStatus::memberResponses())->map->value->all())],
            'occurrence' => 'nullable',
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
            'status' => ['required', 'string', Rule::in(collect(EventRegistrationStatus::memberResponses())->map->value->all())],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function updateRules(): array
    {
        return [
            'status' => ['required', 'string', Rule::in(collect(EventRegistrationStatus::memberResponses())->map->value->all())],
        ];
    }
}
