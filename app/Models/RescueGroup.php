<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class RescueGroup extends Model
{
    protected $fillable = [
        'name',
        'city',
        'webhook_url',
        'is_enabled',
    ];

    protected $hidden = [
        'webhook_url',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'webhook_url' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (RescueGroup $group) {
            $group->name = trim((string) $group->name);
            $group->city = trim((string) $group->city);
            $group->webhook_url = trim((string) $group->webhook_url);
            if (! static::validWebhook($group->webhook_url)) {
                throw new InvalidArgumentException('请粘贴企业微信群机器人的完整 Webhook');
            }
        });
    }

    public static function validWebhook(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return false;
        }
        if (($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'qyapi.weixin.qq.com') {
            return false;
        }
        if (($parts['path'] ?? '') !== '/cgi-bin/webhook/send') {
            return false;
        }
        parse_str($parts['query'] ?? '', $query);
        $key = $query['key'] ?? '';

        return is_string($key) && $key !== '';
    }
}
