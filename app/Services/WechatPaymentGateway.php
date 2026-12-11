<?php

namespace App\Services;

use App\Contracts\PaymentGateway;
use App\Enums\RefundStatus;
use App\Exceptions\BusinessException;
use App\Models\EscrowOrder;
use App\Models\Refund;
use App\Models\SupportOrder;
use App\Models\User;
use App\Models\WechatPayment;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class WechatPaymentGateway implements PaymentGateway
{
    public function __construct(private WechatPayClient $client) {}

    public function usesWechat(): bool
    {
        return true;
    }

    public function charge(EscrowOrder $order): ?array
    {
        $payment = $this->reusable($order->id, WechatPayment::ESCROW, (int) $order->amount);
        if (! $payment) {
            $payment = $this->make(WechatPayment::ESCROW, (int) $order->amount, $order->id, null);
            $order->out_trade_no = $payment->out_trade_no;
            $order->save();
        }

        return $this->prepay($payment, $order->user, '爪迹酬谢托管');
    }

    public function chargeTopup(EscrowOrder $order, int $addAmount): ?array
    {
        $payment = $this->reusable($order->id, WechatPayment::TOPUP, $addAmount);
        if (! $payment) {
            $payment = $this->make(WechatPayment::TOPUP, $addAmount, $order->id, null);
        }

        return $this->prepay($payment, $order->user, '爪迹追加酬谢');
    }

    public function collectPaid(EscrowOrder $order): void
    {
        app(WechatPayService::class)->collectEscrow($order, $this->client);
    }

    public function chargeSupport(SupportOrder $order): ?array
    {
        $payment = WechatPayment::query()
            ->where('support_order_id', $order->id)
            ->where('kind', WechatPayment::SUPPORT)
            ->whereNull('paid_at')
            ->latest('id')
            ->first();
        if (! $payment || (int) $payment->amount !== (int) $order->amount) {
            $payment = $this->make(WechatPayment::SUPPORT, (int) $order->amount, null, $order->id);
            $order->out_trade_no = $payment->out_trade_no;
            $order->save();
        }

        return $this->prepay($payment, $order->user, '爪迹小爪印');
    }

    public function refund(Refund $refund): void
    {
        $order = $refund->escrowOrder()->firstOrFail();
        $this->collectPaid($order);
        $order->refresh();
        $payments = WechatPayment::query()
            ->where('escrow_order_id', $order->id)
            ->whereNotNull('paid_at')
            ->orderBy('id')
            ->get();
        $paid = (int) $payments->sum('amount');
        if ($payments->isEmpty() || $paid !== (int) $order->amount) {
            throw new BusinessException('退款金额与微信支付记录不一致');
        }
        if ((int) $refund->amount !== $paid) {
            $refund->amount = $paid;
            $refund->save();
        }

        foreach ($payments as $payment) {
            if ($payment->refunded_at !== null) {
                continue;
            }
            try {
                $this->client->refund(
                    $payment->out_trade_no,
                    $this->refundNo($refund, $payment),
                    (int) $payment->amount,
                    (int) $payment->amount,
                );
            } catch (BusinessException $e) {
                if (! self::alreadyRefunded($e->getMessage())) {
                    throw $e;
                }
                if (str_contains($e->getMessage(), '超过订单可退金额') && ! $this->movedToRefund($payment)) {
                    throw new BusinessException('有一笔托管或追加没有退回');
                }
            }
            $payment->refunded_at = now();
            $payment->save();
        }

        $refund->status = RefundStatus::Refunded;
        $refund->save();
    }

    private function reusable(int $escrowId, string $kind, int $amount): ?WechatPayment
    {
        return WechatPayment::query()
            ->where('escrow_order_id', $escrowId)
            ->where('kind', $kind)
            ->where('amount', $amount)
            ->whereNull('paid_at')
            ->where('created_at', '>=', now()->subMinutes(30))
            ->latest('id')
            ->first();
    }

    private function make(string $kind, int $amount, ?int $escrowId, ?int $supportId): WechatPayment
    {
        $payment = new WechatPayment;
        $payment->out_trade_no = 'W'.Str::ulid();
        $payment->amount = $amount;
        $payment->kind = $kind;
        $payment->escrow_order_id = $escrowId;
        $payment->support_order_id = $supportId;
        $payment->save();

        return $payment;
    }

    private function prepay(WechatPayment $payment, User $user, string $description): array
    {
        $params = $this->client->jsapi($payment->out_trade_no, (int) $payment->amount, $description, $this->payer($user));
        $package = (string) ($params['package'] ?? '');
        $payment->prepay_id = str_starts_with($package, 'prepay_id=') ? substr($package, 10) : null;
        $payment->save();
        $params['out_trade_no'] = $payment->out_trade_no;

        return $params;
    }

    private function payer(User $user): User
    {
        if (trim((string) $user->wechat_openid) !== '') {
            return $user;
        }

        return $this->payerFromCode() ?? $this->payerFromToken() ?? $user;
    }

    private function payerFromCode(): ?User
    {
        $code = trim((string) request()->header('X-Wechat-Code', ''));
        if ($code === '' || strlen($code) > 128 || preg_match('/^[A-Za-z0-9_-]+$/', $code) !== 1) {
            return null;
        }

        $account = app(WechatAuthService::class)->login($code)['user'] ?? null;
        if (! $account instanceof User || trim((string) $account->wechat_openid) === '') {
            return null;
        }

        return $account;
    }

    private function payerFromToken(): ?User
    {
        $plain = request()->bearerToken();
        if (! is_string($plain) || $plain === '') {
            return null;
        }

        $account = PersonalAccessToken::findToken($plain)?->tokenable;
        if (! $account instanceof User || trim((string) $account->wechat_openid) === '') {
            return null;
        }

        return $account;
    }

    public static function alreadyRefunded(string $message): bool
    {
        return str_contains($message, '已全额退款')
            || str_contains($message, '超过订单可退金额');
    }

    private function movedToRefund(WechatPayment $payment): bool
    {
        try {
            $resource = $this->client->query($payment->out_trade_no);
        } catch (BusinessException) {
            return false;
        }

        return (string) ($resource['trade_state'] ?? '') === 'REFUND';
    }

    private function refundNo(Refund $refund, WechatPayment $payment): string
    {
        return substr($refund->out_refund_no, 0, 20).$payment->id;
    }
}
