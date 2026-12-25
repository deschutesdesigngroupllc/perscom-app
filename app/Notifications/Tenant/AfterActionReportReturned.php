<?php

declare(strict_types=1);

namespace App\Notifications\Tenant;

use App\Contracts\NotificationCanBeManaged;
use App\Filament\App\Resources\AfterActionReports\AfterActionReportResource;
use App\Mail\Tenant\AfterActionReportReturnedMail;
use App\Models\AfterActionReport;
use App\Models\Enums\NotificationChannel;
use App\Models\Enums\NotificationGroup;
use App\Models\User;
use App\Services\TwilioService;
use App\Support\Discord\DiscordEmbed;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use NotificationChannels\Discord\DiscordMessage;
use NotificationChannels\Twilio\TwilioMessage;
use NotificationChannels\Twilio\TwilioSmsMessage;

use function sprintf;

class AfterActionReportReturned extends Notification implements NotificationCanBeManaged, ShouldBroadcast, ShouldQueue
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
        return 'Returned After-Action Reports';
    }

    public static function notificationDescription(): string
    {
        return 'Sent when an After-Action Report you wrote or submitted is returned for correction.';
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

    public function toMail(User $notifiable): AfterActionReportReturnedMail
    {
        return new AfterActionReportReturnedMail($this->report, $this->subject(), $this->url())
            ->to($notifiable->email);
    }

    public function toBroadcast(User $notifiable): BroadcastMessage
    {
        return $this->filamentNotification()->getBroadcastMessage();
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(User $notifiable): array
    {
        return $this->filamentNotification()->getDatabaseMessage();
    }

    public function toDiscord(User $notifiable): DiscordMessage
    {
        $embed = DiscordEmbed::make()
            ->title($this->title())
            ->description(Str::limit(strip_tags((string) $this->report->review_comment), 500))
            ->url($this->url())
            ->color('#f59e0b')
            ->field('Filed For', Str::ucfirst($this->subject()))
            ->field('Returned By', $this->report->returnedBy?->name)
            ->timestamp($this->report->returned_at ?? now());

        return DiscordMessage::create(body: '', embed: $embed->toArray());
    }

    public function toTwilio(User $notifiable): TwilioSmsMessage|TwilioMessage|null
    {
        /** @var TwilioService $service */
        $service = resolve(TwilioService::class);

        if (! $channel = $service->toNotificationChannel(
            message: TwilioService::formatText($this->message())
        )) {
            return null;
        }

        return $channel;
    }

    protected function filamentNotification(): FilamentNotification
    {
        return FilamentNotification::make()
            ->title($this->title())
            ->body($this->message())
            ->actions([
                Action::make('Open Report')
                    ->button()
                    ->url($this->url()),
            ])
            ->warning();
    }

    protected function title(): string
    {
        return 'After-Action Report Returned - '.$this->report->evolution?->event?->name;
    }

    protected function message(): string
    {
        return sprintf(
            '%s returned the After-Action Report for %s at %s for correction. Reason: %s',
            $this->report->returnedBy->name ?? 'A leader',
            $this->subject(),
            $this->report->evolution?->event?->name,
            $this->report->review_comment,
        );
    }

    /**
     * Get who the report accounts for: its unit, or the whole evolution.
     */
    protected function subject(): string
    {
        return $this->report->unit->name ?? 'the whole evolution';
    }

    protected function url(): string
    {
        return AfterActionReportResource::getUrl('view', ['record' => $this->report], panel: 'app');
    }
}
