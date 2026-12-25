<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Models\Enums\EvolutionRecordType;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Orion\Http\Requests\Request;

class EvolutionCatalogRequest extends Request
{
    /**
     * @return array<string, string|array<int, string|Enum>>
     */
    public function commonRules(): array
    {
        return [
            'name' => 'string|max:255',
            'description' => 'nullable|string|max:65535',
            'objective' => 'nullable|string|max:65535',
            'default_duration_minutes' => 'nullable|integer|min:1',
            'record_type' => [Rule::enum(EvolutionRecordType::class)],
            'record_text' => 'nullable|string|max:65535',
            'order' => 'integer',
            'updated_at' => 'date',
            'created_at' => 'date',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function storeRules(): array
    {
        return [
            'name' => 'required|string|max:255',
        ];
    }
}
