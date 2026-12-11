<?php

namespace App\Services;

use App\Support\DebugUsers;
use Filament\Notifications\Actions\Action;
use Illuminate\Support\Str;

class OpsAlert
{
    public function once(string $dedupe, string $title, string $body, ?string $url = null): void
    {
        $ops = DebugUsers::operator();
        $exists = $ops->notifications()->where('data->dedupe', $dedupe)->exists();
        if ($exists) {
            return;
        }

        $data = [
            'title' => $title,
            'body' => $body,
            'format' => 'filament',
            'duration' => 'persistent',
            'icon' => 'heroicon-o-bell-alert',
            'dedupe' => $dedupe,
        ];
        if ($url) {
            $data['actions'] = [
                Action::make('open')->label('查看资金单')->url($url)->markAsRead()->toArray(),
            ];
        }

        $ops->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'ops.escrow',
            'data' => $data,
        ]);
    }
}
