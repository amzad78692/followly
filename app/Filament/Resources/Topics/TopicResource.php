<?php

namespace App\Filament\Resources\Topics;

use App\Filament\Resources\Topics\Pages\ManageTopics;
use App\Models\Topic;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Topics AI tags posts with. Featured ones are offered first on /for-you and /community.
 */
class TopicResource extends Resource
{
    protected static ?string $model = Topic::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHashtag;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->required()->maxLength(255),
                TextInput::make('slug')->required()->alphaDash()->maxLength(255)->unique(ignoreRecord: true),
                TextInput::make('icon')->label('Emoji')->maxLength(16),
                Toggle::make('is_featured')->label('Featured'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount(['posts', 'followers']))
            ->defaultSort('followers_count', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable()
                    ->prefix(fn (Topic $record) => $record->icon ? $record->icon.'  ' : null),
                TextColumn::make('slug')->color('gray'),
                IconColumn::make('is_featured')->label('Featured')->boolean(),
                TextColumn::make('posts_count')->label('Posts')->numeric()->sortable(),
                TextColumn::make('followers_count')->label('Followers')->numeric()->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_featured')->label('Featured'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()->modalDescription('Removes the topic from every post, creator and follower.'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageTopics::route('/'),
        ];
    }
}
