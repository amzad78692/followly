<?php

namespace App\Filament\Resources\SmartFeeds;

use App\Filament\Resources\SmartFeeds\Pages\ManageSmartFeeds;
use App\Models\SmartFeed;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Users' Smart Feeds, so an admin can feature public ones at the top of /feeds.
 */
class SmartFeedResource extends Resource
{
    protected static ?string $model = SmartFeed::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRss;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'name';

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user:id,name'))
            ->defaultSort('followers_count', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('user.name')->label('Owner')->searchable(),
                IconColumn::make('is_public')->label('Public')->boolean(),
                TextColumn::make('followers_count')->label('Followers')->numeric()->sortable(),
                TextColumn::make('featured_at')->dateTime()->sortable()->placeholder('Not featured'),
            ])
            ->filters([
                TernaryFilter::make('is_public')->label('Public'),
                TernaryFilter::make('featured_at')->label('Featured')->nullable(),
            ])
            ->recordActions([
                Action::make('feature')
                    ->label(fn (SmartFeed $record) => $record->featured_at ? 'Unfeature' : 'Feature')
                    ->icon(fn (SmartFeed $record) => $record->featured_at ? Heroicon::OutlinedStar : Heroicon::Star)
                    ->visible(fn (SmartFeed $record) => $record->featured_at || $record->is_public)
                    ->action(fn (SmartFeed $record) => $record->update(['featured_at' => $record->featured_at ? null : now()])),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageSmartFeeds::route('/'),
        ];
    }
}
