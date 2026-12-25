<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Enums\RollState;
use App\Traits\ClearsApiCache;
use App\Traits\ClearsResponseCache;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'after_action_report_id',
    'user_id',
    'state',
    'created_at',
    'updated_at',
])]
class AfterActionReportRoll extends Model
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
            'state' => RollState::class,
        ];
    }

    /**
     * Get the report the roll entry belongs to.
     *
     * @return BelongsTo<AfterActionReport, $this>
     */
    public function report(): BelongsTo
    {
        return $this->belongsTo(AfterActionReport::class, 'after_action_report_id');
    }

    /**
     * Get the member the roll entry accounts for.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
