<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Models\Enums\EvolutionRecordType;
use App\Models\Enums\EvolutionReportMode;
use App\Models\Enums\NotificationChannel;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Orion\Http\Requests\Request;

class EvolutionRequest extends Request
{
    /**
     * @return array<string, string|array<int, string|Enum>>
     */
    public function commonRules(): array
    {
        return [
            'evolution_catalog_id' => 'nullable|integer|exists:evolution_catalog,id',
            'objective' => 'nullable|string|max:65535',
            'report_mode' => [Rule::enum(EvolutionReportMode::class)],
            'record_type' => [Rule::enum(EvolutionRecordType::class)],
            'record_text' => 'nullable|string|max:65535',
            'units' => 'array',
            'units.*' => 'integer|distinct|exists:units,id',
            'updated_at' => 'date',
            'created_at' => 'date',
        ];
    }

    /**
     * @return array<string, string|array<int, string|Enum>>
     */
    public function storeRules(): array
    {
        return [
            'name' => 'required_without:evolution_catalog_id|string|max:255',
            'calendar_id' => 'required|integer|exists:calendars,id',
            'starts' => 'required|date',
            'ends' => 'nullable|date|after_or_equal:starts',
            'description' => 'nullable|string|max:65535',
            'location' => 'nullable|string|max:65535',
            'registration_enabled' => 'boolean',
            'announcement_channels' => 'array',
            'announcement_channels.*' => [Rule::enum(NotificationChannel::class)],
        ];
    }
}
