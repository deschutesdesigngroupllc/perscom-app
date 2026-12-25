<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Models\Enums\RollState;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Orion\Http\Requests\Request;

class AfterActionReportRequest extends Request
{
    /**
     * @return array<string, string|array<int, string|Enum>>
     */
    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'review' => ['comment' => 'nullable|string|max:65535'],
            'returnForCorrection' => ['reason' => 'required|string|max:65535'],
            default => parent::rules(),
        };
    }

    /**
     * @return array<string, string|array<int, string|Enum>>
     */
    public function commonRules(): array
    {
        return [
            'objective' => 'nullable|string|max:65535',
            'summary' => 'nullable|string|max:65535',
            'sustain' => 'nullable|string|max:65535',
            'improve' => 'nullable|string|max:65535',
            'roll' => 'array',
            'roll.*.user_id' => 'required|integer|distinct|exists:users,id',
            'roll.*.state' => ['nullable', Rule::enum(RollState::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function storeRules(): array
    {
        return [
            'evolution_id' => 'required|integer|exists:evolutions,id',
            'unit_id' => 'nullable|integer|exists:units,id',
        ];
    }
}
