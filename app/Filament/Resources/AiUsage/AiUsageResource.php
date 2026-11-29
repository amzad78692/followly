<?php

namespace App\Filament\Resources\AiUsage;

use App\Filament\Resources\AiUsage\Pages\ListAiUsage;
use App\Models\AiUsage;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * OpenAI tokens and spend per day and model. Read only: App\AI\OpenAI writes it.
 */
class AiUsageResource extends Resource
{
    protected static ?string $model = AiUsage::class;

    protected static ?string $slug = 'ai-usage';

    protected static ?string $modelLabel = 'AI usage';

    protected static ?string $pluralModelLabel = 'AI usage';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 4;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('date', 'desc')
            ->columns([
                TextColumn::make('date')->date()->sortable(),
                TextColumn::make('model')->badge(),
                TextColumn::make('input_tokens')->numeric()->sortable()->summarize(Sum::make()->label('Total')),
                TextColumn::make('output_tokens')->numeric()->sortable()->summarize(Sum::make()->label('Total')),
                TextColumn::make('cost_usd')->label('Cost')->money('USD')->sortable()
                    ->summarize(Sum::make()->label('Total')->money('USD')),
            ])
            ->filters([
                SelectFilter::make('model')->options(fn () => AiUsage::distinct()->orderBy('model')->pluck('model', 'model')->all()),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAiUsage::route('/'),
        ];
    }
}
