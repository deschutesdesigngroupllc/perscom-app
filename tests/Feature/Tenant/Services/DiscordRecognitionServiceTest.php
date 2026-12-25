<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Services;

use App\Jobs\Tenant\PostDiscordRecognition;
use App\Models\Announcement;
use App\Models\Enums\DiscordPostType;
use App\Models\Enums\RankRecordType;
use App\Models\Rank;
use App\Models\RankRecord;
use App\Models\Unit;
use App\Models\User;
use App\Services\DiscordRecognitionService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Tenant\TenantTestCase;
use Tests\Traits\ConfiguresDiscord;

class DiscordRecognitionServiceTest extends TenantTestCase
{
    use ConfiguresDiscord;

    public function test_a_unit_channel_takes_news_from_the_units_beneath_it(): void
    {
        $battalion = Unit::factory()->createQuietly();
        $company = Unit::factory()->createQuietly(['parent_id' => $battalion->getKey()]);
        $other = Unit::factory()->createQuietly();
        $member = User::factory()->createQuietly(['unit_id' => $company->getKey()]);

        $this->connectDiscord(['channel_routes' => [
            ['channel' => 'everyone', 'types' => ['promotion'], 'unit_id' => null],
            ['channel' => 'battalion', 'types' => ['promotion'], 'unit_id' => $battalion->getKey()],
            ['channel' => 'other', 'types' => ['promotion'], 'unit_id' => $other->getKey()],
            ['channel' => 'awards', 'types' => ['award'], 'unit_id' => null],
        ]]);

        $this->assertSame(
            ['everyone', 'battalion'],
            DiscordRecognitionService::channelsFor(DiscordPostType::PROMOTION, $member)->all(),
        );
    }

    public function test_a_promotion_is_posted_and_mentions_only_the_member(): void
    {
        Http::fake(['discord.com/api/*' => Http::response(['id' => 'message-1'])]);
        $this->route('promotion');
        $member = User::factory()->createQuietly(['name' => 'Jane Doe', 'discord_user_id' => 'discord-jane']);
        $rank = Rank::factory()->createQuietly(['name' => 'Sergeant']);

        DiscordRecognitionService::post(RankRecord::factory()->createQuietly([
            'user_id' => $member->getKey(),
            'rank_id' => $rank->getKey(),
            'type' => RankRecordType::PROMOTION,
        ]));

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'channels/news-1/messages')
            && data_get($request->data(), 'embeds.0.title') === 'Jane Doe has been promoted to Sergeant'
            && $request['allowed_mentions'] === ['parse' => [], 'users' => ['discord-jane']]);
    }

    public function test_a_demotion_is_never_announced(): void
    {
        Queue::fake();
        $this->route('promotion');

        RankRecord::factory()->create(['type' => RankRecordType::DEMOTION]);

        Queue::assertNotPushed(PostDiscordRecognition::class);
    }

    public function test_a_new_announcement_is_queued(): void
    {
        Queue::fake();
        $this->route('announcement');

        Announcement::factory()->create(['enabled' => true]);

        Queue::assertPushed(PostDiscordRecognition::class);
    }

    public function test_a_member_is_welcomed_once_approved(): void
    {
        $this->route('new_member');
        $member = User::factory()->createQuietly(['approved' => false]);
        Queue::fake();

        $member->update(['approved' => true]);

        Queue::assertPushedTimes(PostDiscordRecognition::class, 1);
    }

    protected function route(string $type): void
    {
        $this->connectDiscord(['channel_routes' => [['channel' => 'news-1', 'types' => [$type], 'unit_id' => null]]]);
    }
}
