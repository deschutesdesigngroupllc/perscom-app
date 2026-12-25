<?php

declare(strict_types=1);

namespace App\Notifications\Tenant;

use App\Contracts\NotificationCanBeManaged;
use App\Filament\App\Resources\AfterActionReports\AfterActionReportResource;
use App\Mail\Tenant\AfterActionReportSubmittedMail;
use App\Models\AfterActionReport;
use App\Models\AfterActionReportRoll;
use App\Models\Enums\NotificationChannel;
use App\Models\Enums\NotificationGroup;
use App\Models\Enums\RollState;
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

class AfterActionReportSubmitted extends Notification implements NotificationCanBeManaged, ShouldBroadcast, ShouldQueue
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
        return 'Submitted After-Action Reports';
    }

    public static function notificationDescription(): string
    {
        return 'Sent when a unit below you submits an After-Action Report.';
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

    public function toMail(User $notifiable): AfterActionReportSubmittedMail
    {
        return new AfterActionReportSubmittedMail($this->report, $this->subject(), $this->url())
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
            ->description(Str::limit(strip_tags((string) $this->report->summary), 500))
            ->url($this->url())
            ->color('#8b5cf6')
            ->field('Filed For', Str::ucfirst($this->subject()))
            ->field('Submitted By', $this->report->submittedBy?->name)
            ->field('Present', (string) $this->marked(RollState::PRESENT))
            ->field('Excused', (string) $this->marked(RollState::EXCUSED))
            ->field('Absent', (string) $this->marked(RollState::ABSENT))
            ->timestamp($this->report->submitted_at ?? now());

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
            ->info();
    }

    protected function title(): string
    {
        return 'After-Action Report Submitted - '.$this->report->evolution?->event?->name;
    }

    protected function message(): string
    {
        return sprintf(
            '%s submitted the After-Action Report for %s at %s.',
            $this->report->submittedBy->name ?? 'A leader',
            $this->subject(),
            $this->report->evolution?->event?->name,
        );
    }

    /**
     * Get who the report accounts for: its unit, or the whole evolution.
     */
    protected function subject(): string
    {
        return $this->report->unit->name ?? 'the whole evolution';
    }

    protected function marked(RollState $state): int
    {
        return $this->report->roll
            ->filter(fn (AfterActionReportRoll $entry): bool => $entry->state === $state)
            ->count();
    }

    protected function url(): string
    {
        return AfterActionReportResource::getUrl('view', ['record' => $this->report], panel: 'app');
    }
}
