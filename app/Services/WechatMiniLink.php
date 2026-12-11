<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WechatMiniLink
{
    public function forPost(int $postId): ?string
    {
        if (! $this->configured()) {
            Log::warning('寻宠群未生成链接', ['post_id' => $postId]);

            return null;
        }

        $payload = $this->post('wxa/generate_urllink', [
            'path' => 'pages/post/detail',
            'query' => 'id='.$postId,
            'expire_type' => 1,
            'expire_interval' => 30,
            'env_version' => 'release',
        ]);
        $link = trim((string) ($payload['url_link'] ?? ''));
        if ($link === '') {
            Log::warning('寻宠群未生成链接', ['post_id' => $postId]);

            return null;
        }

        return $link;
    }

    private function configured(): bool
    {
        return filled(config('services.wechat.mini_app_id'))
            && filled(config('services.wechat.mini_secret'));
    }

    private function post(string $path, array $body): ?array
    {
        return $this->send($path, $body, true);
    }

    private function send(string $path, array $body, bool $retry): ?array
    {
        $token = $this->accessToken();
        if ($token === null) {
            return null;
        }

        try {
            $response = Http::timeout(8)
                ->acceptJson()
                ->asJson()
                ->post('https://api.weixin.qq.com/'.$path.'?access_token='.urlencode($token), $body);
        } catch (\Throwable) {
            return null;
        }

        $payload = $response->json();
        $code = is_array($payload) ? (int) ($payload['errcode'] ?? 0) : -1;
        if (in_array($code, [40001, 40014, 42001], true) && $retry) {
            Cache::forget(WechatContentSecurity::TOKEN_KEY);

            return $this->send($path, $body, false);
        }
        if (! is_array($payload) || ! $response->ok() || $code !== 0) {
            return null;
        }

        return $payload;
    }

    private function accessToken(): ?string
    {
        $cached = Cache::get(WechatContentSecurity::TOKEN_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $response = Http::timeout(5)->acceptJson()->get('https://api.weixin.qq.com/cgi-bin/token', [
                'grant_type' => 'client_credential',
                'appid' => config('services.wechat.mini_app_id'),
                'secret' => config('services.wechat.mini_secret'),
            ]);
        } catch (\Throwable) {
            return null;
        }

        $token = trim((string) $response->json('access_token'));
        $ttl = (int) $response->json('expires_in') - 120;
        if (! $response->ok() || $token === '' || $ttl < 60) {
            return null;
        }
        Cache::put(WechatContentSecurity::TOKEN_KEY, $token, $ttl);

        return $token;
    }
}
