<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\ClearsApiCache;
use App\Traits\ClearsResponseCache;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'after_action_report_id',
    'status_id',
    'previous_status_id',
    'consecutive_absences',
    'created_at',
    'updated_at',
])]
class AbsenceEscalation extends Model
{
    use ClearsApiCache;
    use ClearsResponseCache;
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'consecutive_absences' => 'integer',
        ];
    }

    /**
     * Get the member whose absences were escalated.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the report whose roll brought the member to the threshold.
     *
     * @return BelongsTo<AfterActionReport, $this>
     */
    public function report(): BelongsTo
    {
        return $this->belongsTo(AfterActionReport::class, 'after_action_report_id');
    }

    /**
     * Get the status the escalation gave the member, if it gave one.
     *
     * @return BelongsTo<Status, $this>
     */
    public function status(): BelongsTo
    {
        return $this->belongsTo(Status::class);
    }

    /**
     * Get the status the member held before the escalation.
     *
     * @return BelongsTo<Status, $this>
     */
    public function previousStatus(): BelongsTo
    {
        return $this->belongsTo(Status::class, 'previous_status_id');
    }
}
