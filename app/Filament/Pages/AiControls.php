<?php

namespace App\Filament\Pages;

use App\AI\AiBudget;
use App\Settings\AiSettings;
use BackedEnum;
use Filament\Forms\Components\Toggle;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Number;
use UnitEnum;

/**
 * This month's OpenAI spend against the budget, and the switch that pauses all AI calls.
 */
class AiControls extends SettingsPage
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string $settings = AiSettings::class;

    protected static ?int $navigationSort = 3;

    public function getTitle(): string|Htmlable
    {
        return __('AI');
    }

    public static function getNavigationLabel(): string
    {
        return __('AI');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return __('Settings');
    }

    public function form(Schema $schema): Schema
    {
        $budget = app(AiBudget::class);
        $spend = 'Spent this month: '.Number::currency($budget->spent(), 'USD').' of '
            .($budget->limit() > 0 ? Number::currency($budget->limit(), 'USD').' budget (OPENAI_MONTHLY_BUDGET_USD)' : 'no budget set (OPENAI_MONTHLY_BUDGET_USD)')
            .($budget->reached() ? '. Budget reached: AI is off until next month.' : '.');

        return $schema
            ->components([
                Toggle::make('paused')
                    ->label(__('Pause AI'))
                    ->helperText(__('Stops post tagging, summaries and briefings. :spend', ['spend' => $spend]))
                    ->columnSpanFull(),
            ]);
    }
}
