<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\AfterActionReport;
use App\Models\AfterActionReportAmendment;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class AfterActionReportAmended
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public AfterActionReport $report,
        public AfterActionReportAmendment $amendment,
    ) {
        //
    }
}
