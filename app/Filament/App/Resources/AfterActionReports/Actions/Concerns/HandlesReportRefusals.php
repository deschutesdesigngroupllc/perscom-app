<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\AfterActionReports\Actions\Concerns;

use App\Exceptions\AfterActionReportException;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Auth;
use Throwable;

trait HandlesReportRefusals
{
    /**
     * Run the callback, telling the member why a report was refused.
     *
     * @param  callable(): void  $callback
     *
     * @throws Halt when the report is refused
     * @throws Throwable when the report cannot be saved
     */
    protected static function run(string $title, callable $callback): void
    {
        try {
            $callback();
        } catch (AfterActionReportException $exception) {
            Notification::make()
                ->title($title)
                ->body($exception->getMessage())
                ->danger()
                ->send();

            throw new Halt;
        }
    }

    /**
     * @throws Halt when nobody is signed in
     */
    protected static function user(): User
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            throw new Halt;
        }

        return $user;
    }
}
