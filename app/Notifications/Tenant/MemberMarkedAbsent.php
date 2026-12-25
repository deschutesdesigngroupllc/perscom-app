<?php

declare(strict_types=1);

namespace App\Notifications\Tenant;

use App\Contracts\NotificationCanBeManaged;
use App\Filament\App\Resources\AfterActionReports\AfterActionReportResource;
use App\Mail\Tenant\MemberMarkedAbsentMail;
use App\Models\AfterActionReport;
use App\Models\Enums\NotificationChannel;
use App\Models\Enums\NotificationGroup;
use App\Models\User;
use App\Services\TwilioService;
use App\Services\UserSettingsService;
use App\Support\Discord\DiscordEmbed;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;
use NotificationChannels\Discord\DiscordMessage;
use NotificationChannels\Twilio\TwilioMessage;
use NotificationChannels\Twilio\TwilioSmsMessage;

use function sprintf;

class MemberMarkedAbsent extends Notification implements NotificationCanBeManaged, ShouldBroadcast, ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public AfterActionReport $report)
    {
        //
    }

    public static function notificationGroup(): NotificationGroup
    {
        return NotificationGroup::EVENTS;
    }

    public static function notificationTitle(): string
    {
        return 'Absences';
    }

    public static function notificationDescription(): string
    {
        return 'Sent when you are marked Absent from an evolution.';
    }

    /**
     * @return string[]
     */
    public function via(User $notifiable): array
    {
        return collect(NotificationChannel::cases())
            ->reject(fn (NotificationChannel $channel): bool => $channel->isOrganizationWide())
            ->filter(fn (NotificationChannel $channel): bool => $channel->getEnabled($notifiable))
            ->map(fn (NotificationChannel $channel): string => $channel->getChannel())
            ->values()
            ->all();
    }

    public function toMail(User $notifiable): MemberMarkedAbsentMail
    {
        return new MemberMarkedAbsentMail($this->report, $this->date($notifiable), $this->url())
            ->to($notifiable->email);
    }

    public function toBroadcast(User $notifiable): BroadcastMessage
    {
        return $this->filamentNotification($notifiable)->getBroadcastMessage();
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(User $notifiable): array
    {
        return $this->filamentNotification($notifiable)->getDatabaseMessage();
    }

    public function toDiscord(User $notifiable): DiscordMessage
    {
        $starts = $this->report->evolution?->startsAt();

        $embed = DiscordEmbed::make()
            ->title($this->title())
            ->description($this->message($notifiable))
            ->url($this->url())
            ->color('#ef4444')
            ->field('Evolution', $this->report->evolution?->event?->name)
            ->field('Date', $starts instanceof CarbonInterface ? sprintf('<t:%d:F>', $starts->getTimestamp()) : null)
            ->field('Unit', $this->report->unit?->name)
            ->timestamp($this->report->submitted_at ?? now());

        return DiscordMessage::create(body: '', embed: $embed->toArray());
    }

    public function toTwilio(User $notifiable): TwilioSmsMessage|TwilioMessage|null
    {
        /** @var TwilioService $service */
        $service = resolve(TwilioService::class);

        if (! $channel = $service->toNotificationChannel(
            message: TwilioService::formatText($this->message($notifiable))
        )) {
            return null;
        }

        return $channel;
    }

    protected function filamentNotification(User $notifiable): FilamentNotification
    {
        return FilamentNotification::make()
            ->title($this->title())
            ->body($this->message($notifiable))
            ->actions([
                Action::make('Open Report')
                    ->button()
                    ->url($this->url()),
            ])
            ->warning();
    }

    protected function title(): string
    {
        return 'Marked Absent - '.$this->report->evolution?->event?->name;
    }

    protected function message(User $notifiable): string
    {
        return sprintf(
            'You were marked Absent from %s on %s. If this is a mistake or you had leave, contact your leadership.',
            $this->report->evolution?->event?->name,
            $this->date($notifiable),
        );
    }

    /**
     * Get the day the evolution was held, in the member's own timezone.
     */
    protected function date(User $notifiable): string
    {
        $starts = $this->report->evolution?->startsAt() ?? $this->report->submitted_at ?? now();

        return $starts->copy()->setTimezone(UserSettingsService::timezone($notifiable))->toFormattedDayDateString();
    }

    protected function url(): string
    {
        return AfterActionReportResource::getUrl('view', ['record' => $this->report], panel: 'app');
    }
}
