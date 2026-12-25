<?php

declare(strict_types=1);

namespace App\Models\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum AfterActionReportStatus: string implements HasColor, HasLabel
{
    case DRAFT = 'draft';
    case SUBMITTED = 'submitted';
    case REVIEWED = 'reviewed';
    case RETURNED = 'returned';

    public function getLabel(): string
    {
        return match ($this) {
            AfterActionReportStatus::DRAFT => 'Draft',
            AfterActionReportStatus::SUBMITTED => 'Submitted',
            AfterActionReportStatus::REVIEWED => 'Reviewed',
            AfterActionReportStatus::RETURNED => 'Returned',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            AfterActionReportStatus::DRAFT => 'gray',
            AfterActionReportStatus::SUBMITTED => 'info',
            AfterActionReportStatus::REVIEWED => 'success',
            AfterActionReportStatus::RETURNED => 'warning',
        };
    }
}
