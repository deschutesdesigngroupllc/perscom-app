<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\AfterActionReports\Pages;

use App\Filament\App\Resources\AfterActionReports\AfterActionReportResource;
use Filament\Resources\Pages\ListRecords;

class ListAfterActionReports extends ListRecords
{
    protected static string $resource = AfterActionReportResource::class;

    protected ?string $subheading = 'What each unit reported after an evolution, with the roll of who was there.';
}
