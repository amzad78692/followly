<?php

namespace App\Filament\Resources\Users\Tables;

use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('image')
                    ->circular()
                    ->defaultImageUrl(fn ($record) => $record->image_url),
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('email')
                    ->searchable(),
                TextColumn::make('mobile')
                    ->searchable(),
                TextColumn::make('suspended_at')
                    ->label('Suspended')
                    ->since()
                    ->badge()
                    ->color('danger')
                    ->placeholder('—'),
            ])
            ->filters([
                TernaryFilter::make('suspended_at')->label('Suspended')->nullable(),
            ])
            ->recordActions([
                Action::make('suspend')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->authorize('update')
                    ->requiresConfirmation()
                    ->modalDescription('Signs the user out everywhere, refuses sign-in, and hides their profile and collections from everyone.')
                    ->visible(fn (User $record) => ! $record->isSuspended())
                    ->action(fn (User $record) => $record->suspend()),
                Action::make('unsuspend')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->authorize('update')
                    ->requiresConfirmation()
                    ->visible(fn (User $record) => $record->isSuspended())
                    ->action(fn (User $record) => $record->unsuspend()),
                ViewAction::make(),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
