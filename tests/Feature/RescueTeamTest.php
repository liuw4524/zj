<?php

namespace Tests\Feature;

use App\Filament\Resources\SettingResource;
use App\Filament\Resources\SettingResource\Pages\EditSetting;
use App\Filament\Resources\SettingResource\Pages\ListSettings;
use App\Models\Setting;
use App\Support\DebugUsers;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class RescueTeamTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');
    }

    public function test_rescue_team_image_is_empty_until_uploaded(): void
    {
        $this->getJson('/api/rescue-team')
            ->assertOk()
            ->assertJsonPath('data.url', null);

        Storage::disk('public')->put('rescue-team/wechat.png', 'qr');
        Setting::query()->where('key', 'rescue_team_image')->update(['value' => 'rescue-team/wechat.png']);

        $this->getJson('/api/rescue-team')
            ->assertOk()
            ->assertJsonPath('data.url', Storage::disk('public')->url('rescue-team/wechat.png'));
    }

    public function test_contact_platform_image_is_separate_from_rescue_team(): void
    {
        $this->getJson('/api/contact-platform')
            ->assertOk()
            ->assertJsonPath('data.url', null);

        Storage::disk('public')->put('contact-platform/wechat.png', 'qr');
        Setting::query()->where('key', 'contact_platform_image')->update(['value' => 'contact-platform/wechat.png']);

        $this->getJson('/api/contact-platform')
            ->assertOk()
            ->assertJsonPath('data.url', Storage::disk('public')->url('contact-platform/wechat.png'));
        $this->getJson('/api/rescue-team')
            ->assertOk()
            ->assertJsonPath('data.url', null);
    }

    public function test_settings_list_quotes_reserved_key_column(): void
    {
        $sql = SettingResource::getEloquentQuery()->toSql();

        $this->assertMatchesRegularExpression('/WHEN .+(`key`|"key") IN \(\?, \?, \?, \?\)/', $sql);
        $this->assertStringNotContainsString('WHEN key IN', $sql);
    }

    public function test_admin_shows_image_upload_entries(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs(DebugUsers::operator())
            ->test(ListSettings::class)
            ->assertSeeInOrder(['加入寻宠队', '联系平台', '技术支持', '首页广告'])
            ->assertSee('上传图片')
            ->assertSee('未上传');

        $rescue = Setting::query()->where('key', 'rescue_team_image')->firstOrFail();
        Livewire::actingAs(DebugUsers::operator())
            ->test(EditSetting::class, ['record' => $rescue->id])
            ->assertSee('加入寻宠队')
            ->assertSee('展示在「我的 - 加入寻宠队」');

        $contact = Setting::query()->where('key', 'contact_platform_image')->firstOrFail();
        Livewire::actingAs(DebugUsers::operator())
            ->test(EditSetting::class, ['record' => $contact->id])
            ->assertSee('联系平台')
            ->assertSee('展示在「我的 - 联系平台」');

        $support = Setting::query()->where('key', 'tech_support_image')->firstOrFail();
        Livewire::actingAs(DebugUsers::operator())
            ->test(EditSetting::class, ['record' => $support->id])
            ->assertSee('技术支持')
            ->assertSee('展示在「我的 - 技术支持」');

        $popup = Setting::query()->where('key', 'home_popup_image')->firstOrFail();
        Livewire::actingAs(DebugUsers::operator())
            ->test(EditSetting::class, ['record' => $popup->id])
            ->assertSee('首页广告')
            ->assertSee('打开小程序进入首页时居中弹出');
    }

    public function test_home_popup_image_is_empty_until_uploaded(): void
    {
        $this->getJson('/api/home-popup')
            ->assertOk()
            ->assertJsonPath('data.id', null)
            ->assertJsonPath('data.url', null);

        Storage::disk('public')->put('home-popup/ad.jpg', 'ad');
        Setting::query()->where('key', 'home_popup_image')->update(['value' => 'home-popup/ad.jpg']);

        $this->getJson('/api/home-popup')
            ->assertOk()
            ->assertJsonPath('data.id', 'home-popup/ad.jpg')
            ->assertJsonPath('data.url', Storage::disk('public')->url('home-popup/ad.jpg'));
    }

    public function test_tech_support_image_is_empty_until_uploaded(): void
    {
        $this->getJson('/api/tech-support')
            ->assertOk()
            ->assertJsonPath('data.url', null);

        Storage::disk('public')->put('tech-support/wechat.png', 'qr');
        Setting::query()->where('key', 'tech_support_image')->update(['value' => 'tech-support/wechat.png']);

        $this->getJson('/api/tech-support')
            ->assertOk()
            ->assertJsonPath('data.url', Storage::disk('public')->url('tech-support/wechat.png'));
        $this->getJson('/api/contact-platform')
            ->assertOk()
            ->assertJsonPath('data.url', null);
    }
}
