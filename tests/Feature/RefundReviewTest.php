<?php

namespace Tests\Feature;

use App\Contracts\PaymentGateway;
use App\Enums\EscrowStatus;
use App\Enums\PostStatus;
use App\Exceptions\BusinessException;
use App\Filament\Resources\EscrowOrderResource;
use App\Filament\Resources\EscrowOrderResource\Pages\ListEscrowOrders;
use App\Filament\Resources\PostResource\Pages\ListPosts;
use App\Models\EscrowOrder;
use App\Models\Notification;
use App\Models\Post;
use App\Models\Refund;
use App\Models\WechatPayment;
use App\Services\MockPaymentGateway;
use App\Services\WechatPayClient;
use App\Services\WechatPaymentGateway;
use App\Support\DebugUsers;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class RefundReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_withdraw_without_a_match_still_refunds_immediately(): void
    {
        $postId = $this->approve($this->pay($this->createPost('直接退')));
        $this->asRole('owner')->postJson('/api/posts/'.$postId.'/withdraw')
            ->assertOk();

        $order = EscrowOrder::query()->where('post_id', $postId)->firstOrFail();
        $this->assertSame(EscrowStatus::Refunded, $order->status);
        $text = '已退款，时间 '.$order->refunded_at->format('Y-m-d H:i');
        $this->asRole('owner')->getJson('/api/posts/'.$postId)
            ->assertOk()
            ->assertJsonPath('data.refund_text', $text);
        $this->assertNotNull(Notification::query()->where('post_id', $postId)->where('title', '已退款')->where('body', $text)->first());

        Livewire::actingAs(DebugUsers::operator())
            ->test(ListPosts::class)
            ->assertSee('已退款');
    }

    public function test_withdraw_leaves_the_homepage_when_the_refund_fails(): void
    {
        $postId = $this->approve($this->pay($this->createPost('退款失败仍下架')));
        $this->app->bind(PaymentGateway::class, fn () => new class implements PaymentGateway
        {
            public function usesWechat(): bool
            {
                return true;
            }

            public function charge(\App\Models\EscrowOrder $order): ?array
            {
                return null;
            }

            public function chargeTopup(\App\Models\EscrowOrder $order, int $addAmount): ?array
            {
                return null;
            }

            public function chargeSupport(\App\Models\SupportOrder $order): ?array
            {
                return null;
            }

            public function collectPaid(\App\Models\EscrowOrder $order): void {}

            public function refund(Refund $refund): void
            {
                throw new BusinessException('微信退款失败');
            }
        });

        $this->asRole('owner')->postJson('/api/posts/'.$postId.'/withdraw')
            ->assertStatus(422)
            ->assertJsonPath('message', '微信退款失败');

        $post = Post::query()->findOrFail($postId);
        $this->assertSame(PostStatus::Withdrawn, $post->status);
        $this->assertNull($post->lit_until);
        $this->asRole('clue')->getJson('/api/posts?'.http_build_query([
            'province' => '广西壮族自治区',
            'city' => '北海市',
        ]))->assertOk()->assertJsonMissing(['id' => $postId]);

        $this->app->bind(PaymentGateway::class, fn ($app) => $app->make(MockPaymentGateway::class));
        $this->asRole('owner')->postJson('/api/posts/'.$postId.'/withdraw')
            ->assertOk()
            ->assertJsonPath('data.status', PostStatus::Withdrawn->value)
            ->assertJsonPath('data.status_text', '已撤回');
        $this->assertSame(EscrowStatus::Refunded, EscrowOrder::query()->where('post_id', $postId)->first()->status);
    }

    public function test_withdraw_records_refund_when_wechat_says_the_order_was_already_refunded(): void
    {
        $postId = $this->approve($this->pay($this->createPost('已退过款')));
        $this->app->bind(PaymentGateway::class, fn () => new class implements PaymentGateway
        {
            public function usesWechat(): bool
            {
                return true;
            }

            public function charge(\App\Models\EscrowOrder $order): ?array
            {
                return null;
            }

            public function chargeTopup(\App\Models\EscrowOrder $order, int $addAmount): ?array
            {
                return null;
            }

            public function chargeSupport(\App\Models\SupportOrder $order): ?array
            {
                return null;
            }

            public function collectPaid(\App\Models\EscrowOrder $order): void {}

            public function refund(Refund $refund): void
            {
                throw new BusinessException('申请退款金额超过订单可退金额');
            }
        });

        $this->asRole('owner')->postJson('/api/posts/'.$postId.'/withdraw')
            ->assertOk()
            ->assertJsonPath('data.status', PostStatus::Withdrawn->value)
            ->assertJsonPath('data.status_text', '已撤回')
            ->assertJsonPath('data.refund_text', '已退款，时间 '.EscrowOrder::query()->where('post_id', $postId)->first()->refunded_at->format('Y-m-d H:i'));

        $this->assertSame(EscrowStatus::Refunded, EscrowOrder::query()->where('post_id', $postId)->first()->status);
        $this->assertSame(PostStatus::Withdrawn, Post::query()->findOrFail($postId)->status);
    }

    public function test_refund_notify_marks_a_withdrawn_post_refunded_without_a_local_refund(): void
    {
        $postId = $this->approve($this->pay($this->createPost('通知补记退款')));
        $order = EscrowOrder::query()->where('post_id', $postId)->firstOrFail();
        $payment = new \App\Models\WechatPayment;
        $payment->out_trade_no = 'W'.str()->ulid();
        $payment->amount = $order->amount;
        $payment->kind = \App\Models\WechatPayment::ESCROW;
        $payment->escrow_order_id = $order->id;
        $payment->paid_at = now();
        $payment->save();

        app(\App\Services\WechatPayService::class)->handle([
            'event_type' => 'REFUND.SUCCESS',
            'resource' => [
                'refund_status' => 'SUCCESS',
                'out_trade_no' => $payment->out_trade_no,
                'out_refund_no' => 'R'.str()->ulid(),
                'amount' => ['refund' => $order->amount],
            ],
        ]);

        $this->assertSame(EscrowStatus::Refunded, $order->refresh()->status);
        $this->assertSame(PostStatus::Withdrawn, Post::query()->findOrFail($postId)->status);
        $this->assertSame(1, $order->refunds()->count());
    }

    public function test_withdraw_after_a_match_waits_for_admin(): void
    {
        [$postId, $leadId] = $this->matchedPost('审批豆');
        $this->asRole('owner')->postJson('/api/leads/'.$leadId.'/not-mine')->assertOk();
        $this->asRole('owner')->getJson('/api/posts/'.$postId)
            ->assertOk()
            ->assertJsonPath('data.refund_route', 'review');

        $this->asRole('owner')->postJson('/api/posts/'.$postId.'/withdraw')
            ->assertOk()
            ->assertJsonPath('data.refund_text', '待退款。平台确认后原路退回，一般三个工作日内到账，请注意查收。');

        $order = EscrowOrder::query()->where('post_id', $postId)->firstOrFail();
        $this->assertSame(EscrowStatus::RefundReview, $order->status);
        $this->assertNotNull($order->refund_review_at);
        Livewire::actingAs(DebugUsers::operator())
            ->test(ListPosts::class)
            ->assertSee('待审批');
        $this->assertSame($leadId, $order->lead_id);
        $this->assertSame(PostStatus::Withdrawn, Post::query()->find($postId)->status);
        $this->assertNotNull(Notification::query()->where('dedupe_key', 'refund-review:'.$order->id)->first());
        $this->assertNotNull(Notification::query()->where('post_id', $postId)->where('title', '待退款')->first());
        $alert = DebugUsers::operator()->notifications()->where('data->dedupe', 'escrow-refund-review:'.$order->id)->first();
        $this->assertNotNull($alert);
        $this->assertSame('查看资金单', $alert->data['actions'][0]['label'] ?? null);
        $this->assertStringContainsString('/escrow-orders/'.$order->id, (string) ($alert->data['actions'][0]['url'] ?? ''));
        $this->assertSame('danger', EscrowOrderResource::getNavigationBadgeColor());
        $this->assertSame('待退款 1 笔', EscrowOrderResource::getNavigationBadgeTooltip());

        $this->asRole('clue')->getJson('/api/my/leads')
            ->assertOk()
            ->assertJsonPath('data.0.settlement_status', '宠主申请退款，待平台处理');

        Livewire::actingAs(DebugUsers::operator())
            ->test(ListEscrowOrders::class)
            ->assertSet('activeTab', 'refund')
            ->assertSee('审批豆')
            ->assertSee('刚刚')
            ->callTableAction('approveRefund', $order);

        $order->refresh();
        $this->assertSame(EscrowStatus::Refunded, $order->status);
        $this->asRole('owner')->getJson('/api/posts/'.$postId)
            ->assertOk()
            ->assertJsonPath('data.refund_text', '已退款，时间 '.$order->refunded_at->format('Y-m-d H:i'));
    }

    public function test_refusing_a_refund_pays_the_clue_instead(): void
    {
        [$postId, $leadId] = $this->matchedPost('驳回豆');
        $this->asRole('owner')->postJson('/api/leads/'.$leadId.'/not-mine')->assertOk();
        $this->asRole('owner')->postJson('/api/posts/'.$postId.'/withdraw')->assertOk();
        $order = EscrowOrder::query()->where('post_id', $postId)->firstOrFail();

        Livewire::actingAs(DebugUsers::operator())
            ->test(ListEscrowOrders::class)
            ->set('activeTab', 'refund')
            ->callTableAction('refuseRefund', $order);

        $order->refresh();
        $this->assertSame(EscrowStatus::PendingOffline, $order->status);
        $this->assertSame(8500, $order->payee_amount);
        $this->assertSame(PostStatus::Closed, Post::query()->find($postId)->status);
        $this->asRole('owner')->getJson('/api/posts/'.$postId)
            ->assertOk()
            ->assertJsonPath('data.refund_text', '酬谢已改付给线索人，不再退回。');
        $this->assertNotNull(Notification::query()->where('post_id', $postId)->where('title', '酬谢改付给线索人')->first());
        $this->asRole('clue')->getJson('/api/my/leads')
            ->assertJsonPath('data.0.settlement_status', '待平台线下打款');
    }

    public function test_handover_can_be_paid_to_the_clue_offline(): void
    {
        [$postId] = $this->matchedPost('交接豆');
        $order = EscrowOrder::query()->where('post_id', $postId)->firstOrFail();

        Livewire::actingAs(DebugUsers::operator())
            ->test(ListEscrowOrders::class)
            ->set('activeTab', 'handover')
            ->assertSee('交接豆')
            ->callTableAction('payClue', $order);

        $order->refresh();
        $this->assertSame(EscrowStatus::PendingOffline, $order->status);
        $this->assertSame(8500, $order->payee_amount);
        $this->assertSame(PostStatus::Closed, Post::query()->find($postId)->status);
        $this->asRole('clue')->getJson('/api/my/leads')
            ->assertJsonPath('data.0.settlement_status', '待平台线下打款');
    }

    public function test_force_close_of_held_funds_tells_the_operator_to_refund(): void
    {
        $postId = $this->approve($this->pay($this->createPost('不能结案')));

        Livewire::actingAs(DebugUsers::operator())
            ->test(ListPosts::class)
            ->callTableAction('forceClose', $postId)
            ->assertNotified('托管中的单据请使用协助退款');

        $this->assertSame(PostStatus::Showing, Post::query()->findOrFail($postId)->status);
        $this->assertSame(EscrowStatus::Held, EscrowOrder::query()->where('post_id', $postId)->first()->status);
    }

    public function test_assist_refund_returns_held_funds_and_withdraws_the_post(): void
    {
        $postId = $this->approve($this->pay($this->createPost('协助退')));

        Livewire::actingAs(DebugUsers::operator())
            ->test(ListPosts::class)
            ->callTableAction('assistRefund', $postId);

        $this->assertSame(PostStatus::Withdrawn, Post::query()->findOrFail($postId)->status);
        $this->assertSame(EscrowStatus::Refunded, EscrowOrder::query()->where('post_id', $postId)->first()->status);
    }

    public function test_assist_refund_failure_stays_on_the_list(): void
    {
        $postId = $this->approve($this->pay($this->createPost('退款失败')));
        $this->app->bind(PaymentGateway::class, fn () => new class implements PaymentGateway
        {
            public function usesWechat(): bool
            {
                return true;
            }

            public function charge(\App\Models\EscrowOrder $order): ?array
            {
                return null;
            }

            public function chargeTopup(\App\Models\EscrowOrder $order, int $addAmount): ?array
            {
                return null;
            }

            public function chargeSupport(\App\Models\SupportOrder $order): ?array
            {
                return null;
            }

            public function collectPaid(\App\Models\EscrowOrder $order): void {}

            public function refund(Refund $refund): void
            {
                throw new BusinessException('微信退款失败');
            }
        });

        Livewire::actingAs(DebugUsers::operator())
            ->test(ListPosts::class)
            ->callTableAction('assistRefund', $postId)
            ->assertNotified('微信退款失败');

        $this->assertSame(PostStatus::Showing, Post::query()->findOrFail($postId)->status);
        $this->assertSame(EscrowStatus::Held, EscrowOrder::query()->where('post_id', $postId)->first()->status);
    }

    public function test_assist_refund_returns_each_top_up_with_the_first_escrow(): void
    {
        $postId = $this->approve($this->pay($this->createPost('追加退')));
        $order = EscrowOrder::query()->where('post_id', $postId)->firstOrFail();
        $post = Post::query()->findOrFail($postId);
        $post->reward_amount = 15000;
        $post->reward_topped_up = true;
        $post->save();
        $order->amount = 15000;
        $order->save();
        $this->wechatPayment($order, 'W-ESCROW-1', 10000, WechatPayment::ESCROW, true);
        $this->wechatPayment($order, 'W-TOPUP-1', 5000, WechatPayment::TOPUP, true);

        $refunded = [];
        $client = \Mockery::mock(WechatPayClient::class);
        $client->shouldReceive('refund')->twice()->andReturnUsing(function ($no, $refundNo, $amount, $total) use (&$refunded) {
            $refunded[] = [$no, $amount, $total];

            return 'SUCCESS';
        });
        $this->useWechatRefunds($client);

        app(\App\Services\PostService::class)->assistRefund(Post::query()->findOrFail($postId));

        $this->assertEqualsCanonicalizing([
            ['W-ESCROW-1', 10000, 10000],
            ['W-TOPUP-1', 5000, 5000],
        ], $refunded);
        $this->assertSame(15000, $order->refresh()->refunds()->first()->amount);
        $this->assertSame(EscrowStatus::Refunded, $order->status);
    }

    public function test_assist_refund_collects_a_paid_top_up_that_was_not_booked(): void
    {
        $postId = $this->approve($this->pay($this->createPost('未入账追加')));
        $order = EscrowOrder::query()->where('post_id', $postId)->firstOrFail();
        $this->wechatPayment($order, 'W-ESCROW-2', 10000, WechatPayment::ESCROW, true);
        $this->wechatPayment($order, 'W-TOPUP-2', 5000, WechatPayment::TOPUP, false, 'prepay-topup');

        $refunded = [];
        $client = \Mockery::mock(WechatPayClient::class);
        $client->shouldReceive('query')->once()->with('W-TOPUP-2')->andReturn([
            'trade_state' => 'SUCCESS',
            'out_trade_no' => 'W-TOPUP-2',
            'transaction_id' => '4200000099',
            'amount' => ['total' => 5000],
        ]);
        $client->shouldReceive('refund')->twice()->andReturnUsing(function ($no, $refundNo, $amount, $total) use (&$refunded) {
            $refunded[] = [$no, $amount, $total];

            return 'SUCCESS';
        });
        $this->useWechatRefunds($client);

        app(\App\Services\PostService::class)->assistRefund(Post::query()->findOrFail($postId));

        $this->assertEqualsCanonicalizing([
            ['W-ESCROW-2', 10000, 10000],
            ['W-TOPUP-2', 5000, 5000],
        ], $refunded);
        $order->refresh();
        $this->assertSame(15000, $order->amount);
        $this->assertSame(15000, $order->refunds()->first()->amount);
        $this->assertSame(15000, Post::query()->findOrFail($postId)->reward_amount);
    }

    public function test_refund_notify_waits_until_every_top_up_is_refunded(): void
    {
        $postId = $this->approve($this->pay($this->createPost('分笔通知')));
        $order = EscrowOrder::query()->where('post_id', $postId)->firstOrFail();
        $order->amount = 15000;
        $order->save();
        $first = $this->wechatPayment($order, 'W-ESCROW-3', 10000, WechatPayment::ESCROW, true);
        $second = $this->wechatPayment($order, 'W-TOPUP-3', 5000, WechatPayment::TOPUP, true);

        $service = app(\App\Services\WechatPayService::class);
        $service->handle([
            'event_type' => 'REFUND.SUCCESS',
            'resource' => [
                'refund_status' => 'SUCCESS',
                'out_trade_no' => $first->out_trade_no,
                'out_refund_no' => 'R'.str()->ulid(),
                'amount' => ['refund' => 10000],
            ],
        ]);

        $this->assertSame(EscrowStatus::Held, $order->refresh()->status);
        $this->assertSame(PostStatus::Showing, Post::query()->findOrFail($postId)->status);
        $this->assertSame(0, $order->refunds()->count());

        $service->handle([
            'event_type' => 'REFUND.SUCCESS',
            'resource' => [
                'refund_status' => 'SUCCESS',
                'out_trade_no' => $second->out_trade_no,
                'out_refund_no' => 'R'.str()->ulid(),
                'amount' => ['refund' => 5000],
            ],
        ]);

        $this->assertSame(EscrowStatus::Refunded, $order->refresh()->status);
        $this->assertSame(15000, $order->refunds()->first()->amount);
        $this->assertSame(PostStatus::Withdrawn, Post::query()->findOrFail($postId)->status);
    }

    public function test_top_up_is_not_skipped_when_wechat_still_holds_that_payment(): void
    {
        $postId = $this->approve($this->pay($this->createPost('追加未退')));
        $order = EscrowOrder::query()->where('post_id', $postId)->firstOrFail();
        $order->amount = 15000;
        $order->save();
        $this->wechatPayment($order, 'W-ESCROW-4', 10000, WechatPayment::ESCROW, true);
        $this->wechatPayment($order, 'W-TOPUP-4', 5000, WechatPayment::TOPUP, true);

        $client = \Mockery::mock(WechatPayClient::class);
        $client->shouldReceive('refund')->once()->ordered()->with('W-ESCROW-4', \Mockery::type('string'), 10000, 10000)->andReturn('SUCCESS');
        $client->shouldReceive('refund')->once()->ordered()->with('W-TOPUP-4', \Mockery::type('string'), 5000, 5000)
            ->andThrow(new BusinessException('申请退款金额超过订单可退金额'));
        $client->shouldReceive('query')->once()->ordered()->with('W-TOPUP-4')->andReturn([
            'trade_state' => 'SUCCESS',
            'out_trade_no' => 'W-TOPUP-4',
        ]);
        $this->useWechatRefunds($client);

        try {
            app(\App\Services\PostService::class)->assistRefund(Post::query()->findOrFail($postId));
            $this->fail('追加未退完不应记成退款成功');
        } catch (BusinessException $e) {
            $this->assertSame('有一笔托管或追加没有退回', $e->getMessage());
        }

        $this->assertSame(EscrowStatus::Held, $order->refresh()->status);
        $this->assertSame(PostStatus::Showing, Post::query()->findOrFail($postId)->status);
    }

    public function test_retry_refunds_the_top_up_after_the_first_payment_is_already_back(): void
    {
        $postId = $this->approve($this->pay($this->createPost('补退追加')));
        $order = EscrowOrder::query()->where('post_id', $postId)->firstOrFail();
        $order->amount = 15000;
        $order->save();
        $this->wechatPayment($order, 'W-ESCROW-5', 10000, WechatPayment::ESCROW, true);
        $this->wechatPayment($order, 'W-TOPUP-5', 5000, WechatPayment::TOPUP, true);

        $client = \Mockery::mock(WechatPayClient::class);
        $client->shouldReceive('refund')->once()->ordered()->with('W-ESCROW-5', \Mockery::type('string'), 10000, 10000)
            ->andThrow(new BusinessException('申请退款金额超过订单可退金额'));
        $client->shouldReceive('query')->once()->ordered()->with('W-ESCROW-5')->andReturn([
            'trade_state' => 'REFUND',
            'out_trade_no' => 'W-ESCROW-5',
        ]);
        $client->shouldReceive('refund')->once()->ordered()->with('W-TOPUP-5', \Mockery::type('string'), 5000, 5000)->andReturn('SUCCESS');
        $this->useWechatRefunds($client);

        app(\App\Services\PostService::class)->assistRefund(Post::query()->findOrFail($postId));

        $this->assertSame(EscrowStatus::Refunded, $order->refresh()->status);
        $this->assertSame(15000, $order->refunds()->first()->amount);
        $this->assertNotNull(WechatPayment::query()->where('out_trade_no', 'W-TOPUP-5')->value('refunded_at'));
    }

    public function test_assist_refund_can_finish_a_top_up_after_the_order_was_marked_refunded(): void
    {
        $postId = $this->approve($this->pay($this->createPost('补退已记账')));
        $order = EscrowOrder::query()->where('post_id', $postId)->firstOrFail();
        $order->amount = 15000;
        $order->status = EscrowStatus::Refunded;
        $order->save();
        $post = Post::query()->findOrFail($postId);
        $post->status = PostStatus::Withdrawn;
        $post->save();
        $first = $this->wechatPayment($order, 'W-ESCROW-6', 10000, WechatPayment::ESCROW, true);
        $this->wechatPayment($order, 'W-TOPUP-6', 5000, WechatPayment::TOPUP, true);
        $first->refunded_at = now();
        $first->save();
        $refund = new Refund([
            'amount' => 10000,
            'out_refund_no' => 'R'.str()->ulid(),
        ]);
        $refund->escrow_order_id = $order->id;
        $refund->status = \App\Enums\RefundStatus::Refunded;
        $refund->save();

        $client = \Mockery::mock(WechatPayClient::class);
        $client->shouldReceive('refund')->once()->with('W-TOPUP-6', \Mockery::type('string'), 5000, 5000)->andReturn('SUCCESS');
        $this->useWechatRefunds($client);

        app(\App\Services\PostService::class)->assistRefund($post);

        $this->assertSame(15000, $refund->refresh()->amount);
        $this->assertSame(1, $order->refunds()->count());
        $this->assertNotNull(WechatPayment::query()->where('out_trade_no', 'W-TOPUP-6')->value('refunded_at'));
    }

    private function useWechatRefunds(WechatPayClient $client): void
    {
        $this->app->instance(WechatPayClient::class, $client);
        $this->app->bind(PaymentGateway::class, fn ($app) => $app->make(WechatPaymentGateway::class));
    }

    private function wechatPayment(EscrowOrder $order, string $no, int $amount, string $kind, bool $paid, ?string $prepay = null): WechatPayment
    {
        $payment = new WechatPayment;
        $payment->out_trade_no = $no;
        $payment->amount = $amount;
        $payment->kind = $kind;
        $payment->escrow_order_id = $order->id;
        $payment->prepay_id = $prepay;
        $payment->paid_at = $paid ? now() : null;
        $payment->save();

        return $payment;
    }

    private function matchedPost(string $name): array
    {
        $postId = $this->approve($this->pay($this->createPost($name)));
        $leadId = $this->asRole('clue')->postJson('/api/posts/'.$postId.'/leads', [
            'kind' => 'held',
            'content' => '狗在我这里',
            'contact_name' => '线索人',
            'contact_phone' => '13900000002',
            'phone' => '13900000002',
            'images' => [$this->upload('clue')],
        ])->assertOk()->json('data.id');
        $this->asRole('owner')->postJson('/api/leads/'.$leadId.'/match')->assertOk();

        return [$postId, $leadId];
    }

    private function asRole(string $role): static
    {
        return $this->withHeader('X-Debug-User', $role);
    }

    private function upload(string $role): string
    {
        return $this->asRole($role)->post('/api/uploads', [
            'file' => UploadedFile::fake()->image('pet.jpg'),
        ])->assertOk()->json('data.path');
    }

    private function createPost(string $name): int
    {
        return $this->asRole('owner')->postJson('/api/posts', [
            'pet_name' => $name,
            'breed' => '柯基',
            'sex' => '公',
            'description' => '于小区走失',
            'pet_traits' => '喜欢追球',
            'province' => '广西壮族自治区',
            'city' => '北海市',
            'lost_place' => '小区北门',
            'lost_story' => '出门后未归',
            'lost_at' => now()->subDay()->toDateTimeString(),
            'reward_amount' => 10000,
            'contact_name' => '宠主',
            'contact_phone' => '13800000001',
            'phone' => '13800000001',
            'escrow_to_platform' => true,
            'images' => [$this->upload('owner')],
        ])->assertOk()->json('data.id');
    }

    private function pay(int $postId): int
    {
        $this->asRole('owner')->postJson('/api/posts/'.$postId.'/pay')->assertOk();

        return $postId;
    }

    private function approve(int $postId): int
    {
        app(\App\Services\PostService::class)->approve(Post::query()->findOrFail($postId));

        return $postId;
    }
}
