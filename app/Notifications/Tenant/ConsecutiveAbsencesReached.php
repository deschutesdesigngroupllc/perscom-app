<?php

declare(strict_types=1);

namespace App\Notifications\Tenant;

use App\Contracts\NotificationCanBeManaged;
use App\Filament\App\Resources\UserResource;
use App\Mail\Tenant\ConsecutiveAbsencesReachedMail;
use App\Models\AbsenceEscalation;
use App\Models\Enums\NotificationChannel;
use App\Models\Enums\NotificationGroup;
use App\Models\Evolution;
use App\Models\User;
use App\Services\AbsenceFollowUpService;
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

class ConsecutiveAbsencesReached extends Notification implements NotificationCanBeManaged, ShouldBroadcast, ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public AbsenceEscalation $escalation)
    {
        //
    }

    public static function notificationGroup(): NotificationGroup
    {
        return NotificationGroup::EVENTS;
    }

    public static function notificationTitle(): string
    {
        return 'Consecutive Absences';
    }

    public static function notificationDescription(): string
    {
        return 'Sent when a member you lead reaches the limit of consecutive unexcused absences.';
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

    public function toMail(User $notifiable): ConsecutiveAbsencesReachedMail
    {
        return new ConsecutiveAbsencesReachedMail($this->escalation, $this->missed($notifiable), $this->url())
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
            ->description($this->message())
            ->url($this->url())
            ->color('#ef4444')
            ->field('Member', $this->escalation->user?->name)
            ->field('Unit', $this->escalation->user?->unit?->name)
            ->field('Consecutive Absences', (string) $this->escalation->consecutive_absences)
            ->field('Status Applied', $this->escalation->status?->name)
            ->field('Missed Evolutions', implode("\n", $this->missed($notifiable)), inline: false)
            ->timestamp($this->escalation->created_at ?? now());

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
                Action::make('Open Profile')
                    ->button()
                    ->url($this->url()),
            ])
            ->danger();
    }

    protected function title(): string
    {
        return 'Consecutive Absences Reached - '.$this->escalation->user?->name;
    }

    protected function message(): string
    {
        $member = $this->escalation->user;
        $unit = $member?->unit?->name;

        return sprintf(
            '%s%s has %d consecutive unexcused absences.',
            $member->name ?? 'A member',
            filled($unit) ? ' of '.$unit : '',
            $this->escalation->consecutive_absences,
        );
    }

    /**
     * List the evolutions the member missed, newest first.
     *
     * Dates are in the timezone of the leader being told.
     *
     * @return list<string>
     */
    protected function missed(User $notifiable): array
    {
        $member = $this->escalation->user;

        if (! $member instanceof User) {
            return [];
        }

        $timezone = UserSettingsService::timezone($notifiable);

        return AbsenceFollowUpService::missedEvolutions($member)
            ->map(function (Evolution $evolution) use ($timezone): string {
                $starts = $evolution->startsAt();
                $name = (string) $evolution->event?->name;

                return $starts instanceof CarbonInterface
                    ? sprintf('%s on %s', $name, $starts->copy()->setTimezone($timezone)->toFormattedDayDateString())
                    : $name;
            })
            ->values()
            ->all();
    }

    protected function url(): string
    {
        return UserResource::getUrl('view', ['record' => $this->escalation->user_id], panel: 'app');
    }
}
