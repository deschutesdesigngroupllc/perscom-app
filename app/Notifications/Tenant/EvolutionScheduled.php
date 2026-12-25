<?php

declare(strict_types=1);

namespace App\Notifications\Tenant;

use App\Contracts\NotificationCanBeManaged;
use App\Filament\App\Resources\EventResource;
use App\Mail\Tenant\EvolutionScheduledMail;
use App\Models\Enums\NotificationChannel;
use App\Models\Enums\NotificationGroup;
use App\Models\Event;
use App\Models\Evolution;
use App\Models\Unit;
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
use Illuminate\Support\Str;
use NotificationChannels\Discord\DiscordMessage;
use NotificationChannels\Twilio\TwilioMessage;
use NotificationChannels\Twilio\TwilioSmsMessage;

use function sprintf;

class EvolutionScheduled extends Notification implements NotificationCanBeManaged, ShouldBroadcast, ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Evolution $evolution)
    {
        //
    }

    public static function notificationGroup(): NotificationGroup
    {
        return NotificationGroup::EVENTS;
    }

    public static function notificationTitle(): string
    {
        return 'Scheduled Evolutions';
    }

    public static function notificationDescription(): string
    {
        return 'Sent when an evolution is scheduled for your unit.';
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

    public function toMail(User $notifiable): EvolutionScheduledMail
    {
        return new EvolutionScheduledMail($this->evolution, $this->date($notifiable), $this->url())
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
        $event = $this->event();
        $ends = $this->evolution->endsAt();

        $embed = DiscordEmbed::make()
            ->title('Evolution Scheduled - '.$event->name)
            ->description(Str::limit(strip_tags((string) $this->evolution->objective), 500))
            ->url($this->url())
            ->color('#8b5cf6')
            ->field('Starts', sprintf('<t:%d:F>', $this->starts()->getTimestamp()))
            ->field('Ends', $ends instanceof CarbonInterface ? sprintf('<t:%d:F>', $ends->getTimestamp()) : null)
            ->field('Location', $event->location)
            ->field('Units', $this->evolution->units->map(fn (Unit $unit): string => $unit->name)->implode(', '))
            ->field('Calendar', $event->calendar?->name)
            ->timestamp($this->starts());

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

    protected function event(): Event
    {
        /** @var Event $event */
        $event = $this->evolution->event;

        return $event;
    }

    protected function filamentNotification(User $notifiable): FilamentNotification
    {
        return FilamentNotification::make()
            ->title('Evolution Scheduled - '.$this->event()->name)
            ->body($this->message($notifiable))
            ->actions([
                Action::make('Open event')
                    ->button()
                    ->url($this->url()),
            ])
            ->info();
    }

    protected function message(User $notifiable): string
    {
        return sprintf(
            '%s is scheduled for %s. Open the event to RSVP.',
            $this->event()->name,
            $this->date($notifiable),
        );
    }

    protected function date(User $notifiable): string
    {
        $starts = $this->starts()->copy()->setTimezone(UserSettingsService::timezone($notifiable));

        return sprintf('%s at %s', $starts->toFormattedDayDateString(), $starts->format('g:i A'));
    }

    /**
     * Get when the evolution starts: its own date, or the event's.
     */
    protected function starts(): CarbonInterface
    {
        return $this->evolution->startsAt() ?? $this->event()->starts;
    }

    protected function url(): string
    {
        return EventResource::getUrl('view', [
            'record' => $this->event(),
            ...(filled($this->evolution->event_occurrence_id)
                ? ['occurrence' => $this->starts()->getTimestamp()]
                : []),
        ], panel: 'app');
    }
}
