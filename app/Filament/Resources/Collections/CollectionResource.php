<?php

namespace App\Filament\Resources\Collections;

use App\Filament\Resources\Collections\Pages\ManageCollections;
use App\Models\Collection;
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
 * Users' collections, so an admin can feature public ones on Explore Collections.
 */
class CollectionResource extends Resource
{
    protected static ?string $model = Collection::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'name';

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user:id,name')->withCount('influencers'))
            ->defaultSort('followers_count', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('user.name')->label('Owner')->searchable(),
                IconColumn::make('is_public')->label('Public')->boolean(),
                TextColumn::make('influencers_count')->label('Creators')->numeric(),
                TextColumn::make('followers_count')->label('Followers')->numeric()->sortable(),
                TextColumn::make('featured_at')->dateTime()->sortable()->placeholder('Not featured'),
                TextColumn::make('hidden_at')->label('Hidden')->since()->badge()->color('danger')->placeholder('—'),
            ])
            ->filters([
                TernaryFilter::make('is_public')->label('Public'),
                TernaryFilter::make('featured_at')->label('Featured')->nullable(),
                TernaryFilter::make('hidden_at')->label('Hidden')->nullable(),
            ])
            ->recordActions([
                Action::make('feature')
                    ->label(fn (Collection $record) => $record->featured_at ? 'Unfeature' : 'Feature')
                    ->icon(fn (Collection $record) => $record->featured_at ? Heroicon::OutlinedStar : Heroicon::Star)
                    ->visible(fn (Collection $record) => $record->featured_at || ($record->is_public && $record->share_token))
                    ->action(fn (Collection $record) => $record->update(['featured_at' => $record->featured_at ? null : now()])),
                Action::make('hide')
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Makes the collection private and turns its share link off. The owner can\'t share it again until it is un-hidden.')
                    ->visible(fn (Collection $record) => ! $record->hidden_at)
                    ->action(fn (Collection $record) => $record->hide()),
                Action::make('unhide')
                    ->label('Un-hide')
                    ->icon(Heroicon::OutlinedEye)
                    ->requiresConfirmation()
                    ->modalDescription('The owner can share it and make it public again. It stays private until they do.')
                    ->visible(fn (Collection $record) => (bool) $record->hidden_at)
                    ->action(fn (Collection $record) => $record->unhide()),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCollections::route('/'),
        ];
    }
}
