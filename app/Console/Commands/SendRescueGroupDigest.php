<?php

namespace App\Console\Commands;

use App\Services\RescueGroupNotifier;
use Illuminate\Console\Command;

class SendRescueGroupDigest extends Command
{
    protected $signature = 'rescue-groups:digest';

    protected $description = '把仍在展示的寻宠帖按城市汇总发到企业微信群';

    public function handle(RescueGroupNotifier $notifier): int
    {
        $result = $notifier->sendDigests();
        $this->info('已向 '.$result['sent'].' 个群发送汇总');
        foreach ($result['failed'] as $city) {
            $this->error($city.' 汇总失败');
        }

        return $result['failed'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
