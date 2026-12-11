<?php

namespace Tests\Feature;

use App\Enums\PostStatus;
use App\Filament\Resources\RescueGroupResource\Pages\CreateRescueGroup;
use App\Filament\Resources\RescueGroupResource\Pages\EditRescueGroup;
use App\Models\Post;
use App\Models\RescueGroup;
use App\Models\Setting;
use App\Services\PostService;
use App\Services\RescueGroupNotifier;
use App\Support\DebugUsers;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class RescueGroupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Setting::query()->where('key', 'max_active_posts')->update(['value' => '5']);
    }

    public function test_new_post_is_pushed_when_it_first_goes_public_and_again_in_the_morning_digest(): void
    {
        $this->fakeWechat();
        $this->group('寻宠队（杭州）', '杭州市', 'hangzhou-key');
        $this->group('寻宠队（北海）', '北海市', 'beihai-key', false);

        $id = $this->createPost(0, '奶糖');
        $this->assertSame([], $this->webhookBodies());

        Post::query()->whereKey($id)->update([
            'district' => '海城区',
            'lost_place' => '银滩路',
        ]);
        app(PostService::class)->approve(Post::query()->findOrFail($id));

        $bodies = $this->webhookBodies();
        $this->assertCount(1, $bodies);
        $this->assertStringContainsString('【寻宠队（杭州）】新寻宠', $bodies[0]);
        $this->assertStringContainsString('柯基「奶糖」', $bodies[0]);
        $this->assertStringContainsString('地点：海城区银滩路', $bodies[0]);
        $this->assertStringContainsString('酬谢：无', $bodies[0]);
        $this->assertStringContainsString('https://wxaurl.cn/id='.$id, $bodies[0]);
        $this->assertStringNotContainsString('13800000001', $bodies[0]);
        $this->assertStringNotContainsString('beihai-key', $this->webhookUrls()[0]);
        Http::assertSent(function ($request) use ($id) {
            if (! str_contains($request->url(), 'wxa/generate_urllink')) {
                return false;
            }
            $data = $request->data();

            return ($data['path'] ?? null) === 'pages/post/detail'
                && ($data['query'] ?? null) === 'id='.$id;
        });

        Post::query()->whereKey($id)->update([
            'status' => PostStatus::Frozen->value,
            'lit_until' => now()->subMinute(),
        ]);
        $this->asRole('owner')->postJson('/api/posts/'.$id.'/light')->assertOk();
        $this->assertCount(1, $this->webhookBodies());

        $second = $this->createPost(0, '昨天的');
        app(PostService::class)->approve(Post::query()->findOrFail($second));
        Post::query()->whereKey($second)->update([
            'status' => PostStatus::Handover->value,
        ]);
        $kept = $this->createPost(0, '还在找');
        app(PostService::class)->approve(Post::query()->findOrFail($kept));

        $this->artisan('rescue-groups:digest')->assertSuccessful();
        $bodies = $this->webhookBodies();
        $digest = $bodies[array_key_last($bodies)];
        $this->assertStringContainsString('【寻宠队（杭州）】今日在找 2 条', $digest);
        $this->assertStringContainsString('奶糖', $digest);
        $this->assertStringContainsString('还在找', $digest);
        $this->assertStringNotContainsString('昨天的', $digest);
        $this->assertSame(
            0,
            collect($this->webhookUrls())->filter(fn (string $url) => str_contains($url, 'beihai-key'))->count()
        );
    }

    public function test_reward_line_says_whether_the_money_is_held(): void
    {
        $this->fakeWechat();
        $this->group('寻宠队（杭州）', '杭州市', 'hangzhou-key');

        $heldId = $this->pay($this->createPost(50000, '托管'));
        $this->assertSame([], $this->webhookBodies());
        app(PostService::class)->approve(Post::query()->findOrFail($heldId));

        $openId = $this->createPost(50000, '私下', false);
        app(PostService::class)->approve(Post::query()->findOrFail($openId));

        $bodies = $this->webhookBodies();
        $this->assertCount(2, $bodies);
        $this->assertStringContainsString('酬谢：500 元，已托管', $bodies[0]);
        $this->assertStringContainsString('酬谢：500 元，未托管', $bodies[1]);
    }

    public function test_paid_post_is_pushed_when_review_is_off(): void
    {
        Setting::query()->where('key', 'post_review_enabled')->update(['value' => '0']);
        $this->fakeWechat();
        $this->group('寻宠队（杭州）', '杭州市', 'hangzhou-key');

        $id = $this->createPost(50000, '直接托管');
        $this->assertSame([], $this->webhookBodies());
        $this->pay($id);

        $bodies = $this->webhookBodies();
        $this->assertCount(1, $bodies);
        $this->assertStringContainsString('【寻宠队（杭州）】新寻宠', $bodies[0]);
        $this->assertStringContainsString('酬谢：500 元，已托管', $bodies[0]);
    }

    public function test_missing_group_or_failed_wechat_does_not_block_publish(): void
    {
        config([
            'services.wechat.mini_app_id' => 'wx-test',
            'services.wechat.mini_secret' => 'secret',
        ]);
        Http::fake(['*' => Http::response(['errcode' => 1], 500)]);

        $id = $this->createPost(0, '没群');
        app(PostService::class)->approve(Post::query()->findOrFail($id));
        $this->assertSame(PostStatus::Showing, Post::query()->findOrFail($id)->status);
        Http::assertNothingSent();

        $this->group('寻宠队（杭州）', '杭州市', 'hangzhou-key');
        $shown = $this->createPost(0, '发送失败');
        app(PostService::class)->approve(Post::query()->findOrFail($shown));
        $this->assertSame(PostStatus::Showing, Post::query()->findOrFail($shown)->status);

        $this->artisan('rescue-groups:digest')->assertFailed();
    }

    public function test_digest_splits_when_one_message_would_be_too_long(): void
    {
        $blocks = [];
        for ($i = 1; $i <= 8; $i++) {
            $blocks[] = $i.'. '.str_repeat('寻', 200);
        }

        $messages = app(RescueGroupNotifier::class)->packMessages('【寻宠队（北海）】今日在找 8 条', $blocks);

        $this->assertGreaterThan(1, count($messages));
        $this->assertStringContainsString('（1/', $messages[0]);
        $this->assertStringContainsString('8. ', $messages[array_key_last($messages)]);
        foreach ($messages as $message) {
            $this->assertLessThanOrEqual(1900, strlen($message));
        }
    }

    public function test_admin_can_add_a_group_without_deploying_code(): void
    {
        Livewire::actingAs(DebugUsers::operator())
            ->test(CreateRescueGroup::class)
            ->fillForm([
                'name' => '寻宠队（北海）',
                'province' => '广西壮族自治区',
                'city' => '东城区',
                'webhook_url' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=beihai-key',
                'is_enabled' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['city']);

        Livewire::actingAs(DebugUsers::operator())
            ->test(CreateRescueGroup::class)
            ->fillForm([
                'name' => '寻宠队（北海）',
                'province' => '广西壮族自治区',
                'city' => '北海市',
                'webhook_url' => 'https://example.com/hook?key=nope',
                'is_enabled' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['webhook_url']);

        $url = 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=beihai-key';
        Livewire::actingAs(DebugUsers::operator())
            ->test(CreateRescueGroup::class)
            ->fillForm([
                'name' => '寻宠队（北海）',
                'province' => '广西壮族自治区',
                'city' => '北海市',
                'webhook_url' => $url,
                'is_enabled' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $group = RescueGroup::query()->where('city', '北海市')->firstOrFail();
        $stored = DB::table('rescue_groups')->where('id', $group->id)->value('webhook_url');
        $this->assertIsString($stored);
        $this->assertStringNotContainsString('beihai-key', $stored);
        $this->assertSame($url, $group->webhook_url);

        Livewire::actingAs(DebugUsers::operator())
            ->test(EditRescueGroup::class, ['record' => $group->id])
            ->fillForm([
                'name' => '寻宠队（北海新）',
                'province' => '广西壮族自治区',
                'city' => '北海市',
                'is_enabled' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $group->refresh();
        $this->assertSame('寻宠队（北海新）', $group->name);
        $this->assertSame($url, $group->webhook_url);

        $this->expectException(InvalidArgumentException::class);
        RescueGroup::query()->create([
            'name' => '坏的',
            'city' => '南宁市',
            'webhook_url' => 'http://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=x',
            'is_enabled' => true,
        ]);
    }

    public function test_digest_runs_at_eight_in_shanghai(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'rescue-groups:digest'));

        $this->assertNotNull($event);
        $this->assertSame('0 8 * * *', $event->expression);
        $this->assertSame('Asia/Shanghai', $event->timezone);
    }

    private function group(string $name, string $city, string $key, bool $enabled = true): void
    {
        RescueGroup::query()->create([
            'name' => $name,
            'city' => $city,
            'webhook_url' => 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key='.$key,
            'is_enabled' => $enabled,
        ]);
    }

    private function fakeWechat(): void
    {
        config([
            'services.wechat.mini_app_id' => 'wx-test',
            'services.wechat.mini_secret' => 'secret',
        ]);
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'cgi-bin/token')) {
                return Http::response(['access_token' => 'token-1', 'expires_in' => 7200]);
            }
            if (str_contains($url, 'wxa/generate_urllink')) {
                $query = (string) ($request->data()['query'] ?? '');

                return Http::response(['errcode' => 0, 'url_link' => 'https://wxaurl.cn/'.$query]);
            }
            if (str_contains($url, 'qyapi.weixin.qq.com')) {
                return Http::response(['errcode' => 0, 'errmsg' => 'ok']);
            }

            return Http::response(['errcode' => 1], 500);
        });
    }

    /**
     * @return array<int, string>
     */
    private function webhookBodies(): array
    {
        $bodies = [];
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), 'qyapi.weixin.qq.com')) {
                $bodies[] = (string) ($request->data()['text']['content'] ?? '');
            }
        }

        return $bodies;
    }

    /**
     * @return array<int, string>
     */
    private function webhookUrls(): array
    {
        $urls = [];
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), 'qyapi.weixin.qq.com')) {
                $urls[] = $request->url();
            }
        }

        return $urls;
    }

    private function asRole(string $role): static
    {
        return $this->withHeader('X-Debug-User', $role);
    }

    private function upload(): string
    {
        return $this->asRole('owner')->post('/api/uploads', [
            'file' => UploadedFile::fake()->image('pet.jpg'),
        ])->assertOk()->json('data.path');
    }

    private function createPost(int $reward, string $name, bool $escrow = true): int
    {
        return $this->asRole('owner')->postJson('/api/posts', [
            'pet_name' => $name,
            'breed' => '柯基',
            'sex' => '公',
            'description' => '于小区走失',
            'province' => '广西壮族自治区',
            'city' => '杭州市',
            'lost_place' => '小区北门',
            'lost_at' => now()->subDay()->toDateTimeString(),
            'reward_amount' => $reward,
            'contact_name' => '宠主',
            'contact_phone' => '13800000001',
            'phone' => '13800000001',
            'escrow_to_platform' => $reward > 0 && $escrow,
            'images' => [$this->upload()],
        ])->assertOk()->json('data.id');
    }

    private function pay(int $postId): int
    {
        $this->asRole('owner')->postJson('/api/posts/'.$postId.'/pay')->assertOk();

        return $postId;
    }
}
