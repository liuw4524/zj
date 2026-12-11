<?php

namespace App\Services;

use App\Enums\EscrowStatus;
use App\Enums\PostStatus;
use App\Models\Post;
use App\Models\RescueGroup;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RescueGroupNotifier
{
    private const MAX_BYTES = 1900;

    public function __construct(private WechatMiniLink $links) {}

    public function announceNew(Post $post): void
    {
        try {
            if (! $post->isPubliclyVisible()) {
                return;
            }
            $group = $this->groupFor($post->city);
            if (! $group) {
                return;
            }
            $post->loadMissing('escrow');
            $link = $this->links->forPost($post->id);
            if ($link === null) {
                return;
            }
            $this->deliver($group, ['【'.$group->name.'】新寻宠'."\n".$this->body($post, $link)]);
        } catch (\Throwable) {
            Log::warning('寻宠群新帖推送失败', ['post_id' => $post->id, 'city' => $post->city]);
        }
    }

    /**
     * @return array{sent: int, failed: array<int, string>}
     */
    public function sendDigests(): array
    {
        $sent = 0;
        $failed = [];
        $groups = RescueGroup::query()->where('is_enabled', true)->orderBy('id')->get();
        foreach ($groups as $group) {
            $result = $this->digestGroup($group);
            if ($result === null) {
                continue;
            }
            if ($result) {
                $sent++;
            } else {
                $failed[] = $group->city;
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * @param  array<int, string>  $blocks
     * @return array<int, string>
     */
    public function packMessages(string $title, array $blocks): array
    {
        $groups = [];
        $current = [];
        foreach ($blocks as $block) {
            $trial = array_merge($current, [$block]);
            if ($current !== [] && strlen($this->render($title, $trial, 99, 99)) > self::MAX_BYTES) {
                $groups[] = $current;
                $current = [$block];

                continue;
            }
            $current = $trial;
        }
        if ($current !== []) {
            $groups[] = $current;
        }

        $total = count($groups);
        $messages = [];
        foreach ($groups as $index => $groupBlocks) {
            $messages[] = $this->render($title, $groupBlocks, $index + 1, $total);
        }

        return $messages;
    }

    private function digestGroup(RescueGroup $group): ?bool
    {
        $posts = Post::query()
            ->with('escrow')
            ->where('city', $group->city)
            ->where('status', PostStatus::Showing->value)
            ->where('lit_until', '>', now())
            ->orderByDesc('id')
            ->get();
        if ($posts->isEmpty()) {
            return null;
        }

        $blocks = $this->blocks($posts);
        if ($blocks === []) {
            Log::warning('寻宠群汇总没有可用链接', ['group_id' => $group->id, 'city' => $group->city]);

            return false;
        }

        $title = '【'.$group->name.'】今日在找 '.count($blocks).' 条';

        return $this->deliver($group, $this->packMessages($title, $blocks));
    }

    /**
     * @param  Collection<int, Post>  $posts
     * @return array<int, string>
     */
    private function blocks(Collection $posts): array
    {
        $blocks = [];
        $number = 0;
        foreach ($posts as $post) {
            $link = $this->links->forPost($post->id);
            if ($link === null) {
                continue;
            }
            $number++;
            $blocks[] = $number.'. '.$this->body($post, $link);
        }

        return $blocks;
    }

    private function body(Post $post, string $link): string
    {
        $breed = trim((string) $post->breed);
        $who = $breed !== '' ? $breed.'「'.$post->pet_name.'」' : '「'.$post->pet_name.'」';
        $place = implode('', array_filter([
            trim((string) $post->district),
            trim((string) $post->town),
            trim((string) $post->lost_place),
        ], fn (string $part) => $part !== ''));
        if ($place === '') {
            $place = (string) $post->city;
        }
        $lost = $post->lost_at
            ? $post->lost_at->timezone(config('app.timezone'))->format('n月j日 H:i')
            : '未填';

        return $who."\n地点：".$place."\n丢失：".$lost."\n".$this->rewardLine($post)."\n查看：".$link;
    }

    private function rewardLine(Post $post): string
    {
        if ($post->reward_amount <= 0) {
            return '酬谢：无';
        }

        $yuan = $post->reward_amount % 100 === 0
            ? (string) intdiv($post->reward_amount, 100)
            : number_format($post->reward_amount / 100, 2);
        $held = $post->escrow !== null && $post->escrow->status === EscrowStatus::Held;

        return '酬谢：'.$yuan.' 元，'.($held ? '已托管' : '未托管');
    }

    /**
     * @param  array<int, string>  $blocks
     */
    private function render(string $title, array $blocks, int $page, int $total): string
    {
        $head = $total > 1 ? $title.'（'.$page.'/'.$total.'）' : $title;

        return $head."\n\n".implode("\n\n", $blocks);
    }

    /**
     * @param  array<int, string>  $messages
     */
    private function deliver(RescueGroup $group, array $messages): bool
    {
        if (! RescueGroup::validWebhook($group->webhook_url)) {
            Log::warning('寻宠群 Webhook 无效', ['group_id' => $group->id, 'city' => $group->city]);

            return false;
        }

        foreach ($messages as $message) {
            try {
                $response = Http::timeout(8)
                    ->acceptJson()
                    ->asJson()
                    ->post($group->webhook_url, [
                        'msgtype' => 'text',
                        'text' => ['content' => $message],
                    ]);
            } catch (\Throwable) {
                Log::warning('寻宠群发送失败', ['group_id' => $group->id, 'city' => $group->city]);

                return false;
            }

            $code = (int) $response->json('errcode');
            if (! $response->ok() || $code !== 0) {
                Log::warning('寻宠群发送失败', [
                    'group_id' => $group->id,
                    'city' => $group->city,
                    'errcode' => $code,
                ]);

                return false;
            }
        }

        return true;
    }

    private function groupFor(string $city): ?RescueGroup
    {
        return RescueGroup::query()
            ->where('city', $city)
            ->where('is_enabled', true)
            ->first();
    }
}
