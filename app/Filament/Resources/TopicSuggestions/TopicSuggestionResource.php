<?php

namespace App\Filament\Resources\TopicSuggestions;

use App\Filament\Resources\TopicSuggestions\Pages\ManageTopicSuggestions;
use App\Models\TopicSuggestion;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Topics users suggested on /community. Approving creates the topic; rejecting just closes it.
 */
class TopicSuggestionResource extends Resource
{
    protected static ?string $model = TopicSuggestion::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLightBulb;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 4;

    public static function getNavigationBadge(): ?string
    {
        $pending = TopicSuggestion::where('status', TopicSuggestion::PENDING)->count();

        return $pending ? (string) $pending : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['user', 'topic']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->weight('bold'),
                TextColumn::make('reason')->limit(80)->wrap()->color('gray'),
                TextColumn::make('user.email')->label('Suggested by')->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        TopicSuggestion::APPROVED => 'success',
                        TopicSuggestion::REJECTED => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('created_at')->label('Suggested')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        TopicSuggestion::PENDING => 'Pending',
                        TopicSuggestion::APPROVED => 'Approved',
                        TopicSuggestion::REJECTED => 'Rejected',
                    ])
                    ->default(TopicSuggestion::PENDING),
            ])
            ->recordActions([
                Action::make('approve')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->authorize('update')
                    ->requiresConfirmation()
                    ->modalDescription('Creates the topic (or links an existing one with the same name) so users can follow it.')
                    ->visible(fn (TopicSuggestion $record) => $record->status === TopicSuggestion::PENDING)
                    ->action(function (TopicSuggestion $record) {
                        $topic = $record->approve();
                        Notification::make()->success()->title("Topic “{$topic->name}” is live")->send();
                    }),
                Action::make('reject')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('danger')
                    ->authorize('update')
                    ->requiresConfirmation()
                    ->visible(fn (TopicSuggestion $record) => $record->status === TopicSuggestion::PENDING)
                    ->action(fn (TopicSuggestion $record) => $record->reject()),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageTopicSuggestions::route('/'),
        ];
    }
}
