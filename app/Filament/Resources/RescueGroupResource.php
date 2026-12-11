<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RescueGroupResource\Pages;
use App\Models\RescueGroup;
use App\Support\Regions;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class RescueGroupResource extends Resource
{
    protected static ?string $model = RescueGroup::class;

    protected static ?string $navigationLabel = '寻宠群';

    protected static ?string $modelLabel = '寻宠群';

    protected static ?string $pluralModelLabel = '寻宠群';

    protected static ?string $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?int $navigationSort = 22;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')
                ->label('群名')
                ->required()
                ->maxLength(40)
                ->helperText('例如寻宠队（北海）。显示在群消息开头。'),
            Forms\Components\Select::make('province')
                ->label('省')
                ->options(fn (): array => Regions::provinces())
                ->searchable()
                ->native(false)
                ->live()
                ->dehydrated(false)
                ->required()
                ->afterStateHydrated(function (Forms\Components\Select $component, ?RescueGroup $record): void {
                    if ($record?->city) {
                        $component->state(Regions::provinceOf($record->city));
                    }
                })
                ->afterStateUpdated(function (Set $set, ?string $state, ?string $old): void {
                    if ($old !== null && $state !== $old) {
                        $set('city', null);
                    }
                }),
            Forms\Components\Select::make('city')
                ->label('城市')
                ->options(fn (Get $get): array => Regions::cities($get('province')))
                ->searchable()
                ->native(false)
                ->required()
                ->unique(ignoreRecord: true)
                ->validationMessages([
                    'unique' => '这个城市已经有寻宠群',
                ])
                ->helperText('和首页一样，先选省，再选市。')
                ->rule(function (Get $get) {
                    $cities = Regions::cities($get('province'));

                    return function (string $attribute, mixed $value, \Closure $fail) use ($cities) {
                        if (! is_string($value) || ! array_key_exists($value, $cities)) {
                            $fail('请选择城市');
                        }
                    };
                }),
            Forms\Components\TextInput::make('webhook_url')
                ->label('Webhook')
                ->password()
                ->revealable()
                ->required(fn (string $operation): bool => $operation === 'create')
                ->dehydrated(fn (?string $state): bool => filled($state))
                ->maxLength(500)
                ->columnSpanFull()
                ->helperText('企业微信外部群里添加群机器人后，粘贴完整 Webhook。修改群名或城市时可以留空，表示不改 Webhook。保存后新帖会立刻推送，每天 8:00 再汇总仍在展示的帖子。')
                ->rule(function () {
                    return function (string $attribute, mixed $value, \Closure $fail) {
                        if (! is_string($value) || $value === '') {
                            return;
                        }
                        if (! RescueGroup::validWebhook($value)) {
                            $fail('请粘贴企业微信群机器人的完整 Webhook');
                        }
                    };
                }),
            Forms\Components\Toggle::make('is_enabled')
                ->label('启用')
                ->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('群名')->searchable(),
                Tables\Columns\TextColumn::make('city')->label('城市')->searchable(),
                Tables\Columns\IconColumn::make('is_enabled')->label('启用')->boolean(),
                Tables\Columns\TextColumn::make('updated_at')->label('更新时间')->dateTime('Y-m-d H:i'),
            ])
            ->defaultSort('id', 'desc')
            ->actions([
                Tables\Actions\EditAction::make()->label('修改'),
                Tables\Actions\DeleteAction::make()->label('删除'),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRescueGroups::route('/'),
            'create' => Pages\CreateRescueGroup::route('/create'),
            'edit' => Pages\EditRescueGroup::route('/{record}/edit'),
        ];
    }
}
