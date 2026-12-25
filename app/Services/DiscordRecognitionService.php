<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\Tenant\PostDiscordRecognition;
use App\Models\Announcement;
use App\Models\AwardRecord;
use App\Models\Enums\DiscordPostType;
use App\Models\Enums\RankRecordType;
use App\Models\QualificationRecord;
use App\Models\RankRecord;
use App\Models\Unit;
use App\Models\User;
use App\Settings\IntegrationSettings;
use App\Settings\OrganizationSettings;
use App\Support\Brand;
use App\Support\Discord\DiscordEmbed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

use function in_array;
use function sprintf;

class DiscordRecognitionService
{
    /**
     * Queue a post about the record, new member, or announcement.
     */
    public static function queue(RankRecord|AwardRecord|QualificationRecord|User|Announcement $model): void
    {
        $type = self::typeFor($model);

        if (! $type instanceof DiscordPostType || self::routes($type)->isEmpty()) {
            return;
        }

        if (! $model instanceof User && $model->created_at?->lessThan(now()->subDay())) {
            return;
        }

        dispatch(new PostDiscordRecognition($model));
    }

    /**
     * Post to every channel that takes this news.
     *
     * @throws ConnectionException
     */
    public static function post(RankRecord|AwardRecord|QualificationRecord|User|Announcement $model): void
    {
        $type = self::typeFor($model);

        if (! $type instanceof DiscordPostType) {
            return;
        }

        $member = match (true) {
            $model instanceof User => $model,
            $model instanceof Announcement => null,
            default => User::query()->find($model->user_id),
        };

        if (! $member instanceof User && ! $model instanceof Announcement) {
            return;
        }

        $message = self::message($model, $member);

        self::channelsFor($type, $member)->each(
            fn (string $channel): ?string => DiscordService::postMessage($channel, $message),
        );
    }

    /**
     * Get the channels that take news about the member's unit.
     *
     * An announcement is for everyone, so it goes to every channel that takes announcements.
     *
     * @return Collection<int, string>
     */
    public static function channelsFor(DiscordPostType $type, ?User $member): Collection
    {
        $unitIds = self::unitIds($member);

        return self::routes($type)
            ->filter(fn (array $route): bool => $type === DiscordPostType::ANNOUNCEMENT
                || blank(data_get($route, 'unit_id'))
                || in_array((int) data_get($route, 'unit_id'), $unitIds, true))
            ->map(fn (array $route): string => (string) data_get($route, 'channel'))
            ->unique()
            ->values();
    }

    protected static function typeFor(
        RankRecord|AwardRecord|QualificationRecord|User|Announcement $model,
    ): ?DiscordPostType {
        return match (true) {
            $model instanceof RankRecord => $model->type === RankRecordType::PROMOTION
? DiscordPostType::PROMOTION
: null,
            $model instanceof AwardRecord => DiscordPostType::AWARD,
            $model instanceof QualificationRecord => DiscordPostType::QUALIFICATION,
            $model instanceof User => $model->approved ? DiscordPostType::NEW_MEMBER : null,
            $model instanceof Announcement => $model->enabled ? DiscordPostType::ANNOUNCEMENT : null,
        };
    }

    /**
     * Build the post celebrating the member or sharing the news.
     *
     * @return array<string, mixed>
     */
    protected static function message(
        RankRecord|AwardRecord|QualificationRecord|User|Announcement $model,
        ?User $member,
    ): array {
        $organization = (string) SettingsService::get(OrganizationSettings::class, 'name', config('app.name'));
        $name = $member?->name;

        [$title, $color, $image] = match (true) {
            $model instanceof RankRecord => [
                sprintf('%s has been promoted to %s', $name, $model->rank?->name),
                Brand::ACCENT_HEX,
                $model->rank?->image?->image_url,
            ],
            $model instanceof AwardRecord => [
                sprintf('%s has received the %s', $name, $model->award?->name),
                Brand::ACCENT_HEX,
                $model->award?->image?->image_url,
            ],
            $model instanceof QualificationRecord => [
                sprintf('%s has earned %s', $name, $model->qualification?->name),
                Brand::ACCENT_HEX,
                $model->qualification?->image?->image_url,
            ],
            $model instanceof User => [sprintf('Welcome %s to %s', $name, $organization), Brand::PRIMARY_HEX, null],
            $model instanceof Announcement => [$model->title, $model->color, null],
        };

        $text = match (true) {
            $model instanceof User => null,
            $model instanceof Announcement => $model->content,
            default => $model->text,
        };

        $embed = DiscordEmbed::make()
            ->title($title)
            ->url(
                $member instanceof User && ServiceProfileService::isPublic($member)
? ServiceProfileService::url($member)
: null,
            )
            ->color($color)
            ->description(Str::limit(DiscordEmbed::markdown($text), 1500))
            ->thumbnail($image)
            ->field('Unit', $member?->unit?->name)
            ->footer($organization);

        $discordId = $member?->discord_user_id;

        return [
            'content' => filled($discordId) ? sprintf('<@%s>', $discordId) : '',
            'embeds' => [$embed->toArray()],
            'allowed_mentions' => ['parse' => [], 'users' => filled($discordId) ? [(string) $discordId] : []],
        ];
    }

    /**
     * Get the ids of the member's unit and every unit above it.
     *
     * @return array<int, int>
     */
    protected static function unitIds(?User $member): array
    {
        $ids = [];
        $unit = $member?->unit;

        while ($unit instanceof Unit && ! in_array((int) $unit->getKey(), $ids, true)) {
            $ids[] = (int) $unit->getKey();
            $unit = $unit->parent;
        }

        return $ids;
    }

    /**
     * Get the channels set up to take the type of post.
     *
     * @return Collection<int, array<string, mixed>>
     */
    protected static function routes(DiscordPostType $type): Collection
    {
        /** @var IntegrationSettings $settings */
        $settings = resolve(IntegrationSettings::class);

        if (! data_get($settings->discord_settings, 'discord_enabled')
|| blank(data_get($settings->discord_settings, 'discord_server'))) {
            return collect();
        }

        return collect((array) data_get($settings->discord_settings, 'channel_routes'))
            ->filter(fn (array $route): bool => filled(data_get($route, 'channel'))
                && in_array($type->value, (array) data_get($route, 'types'), true))
            ->values();
    }
}
