<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('absence.notify_absent_member', false);
        $this->migrator->add('absence.consecutive_absence_threshold');
        $this->migrator->add('absence.notify_leadership', true);
        $this->migrator->add('absence.status_id');
    }

    public function down(): void
    {
        $this->migrator->delete('absence.notify_absent_member');
        $this->migrator->delete('absence.consecutive_absence_threshold');
        $this->migrator->delete('absence.notify_leadership');
        $this->migrator->delete('absence.status_id');
    }
};
