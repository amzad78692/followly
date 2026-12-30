<?php

namespace App\Filament\Resources\Reports;

use App\Enums\ReportReason;
use App\Filament\Resources\Reports\Pages\ManageReports;
use App\Models\Collection;
use App\Models\Report;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use UnitEnum;

/**
 * Profiles and collections users reported from the app (Google Play's User Generated Content
 * policy). Each action closes every open report of the same profile or collection.
 */
class ReportResource extends Resource
{
    protected static ?string $model = Report::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static string|UnitEnum|null $navigationGroup = 'Moderation';

    protected static ?int $navigationSort = 1;

    public static function getNavigationBadge(): ?string
    {
        $pending = Report::pending()->count();

        return $pending ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with([
                'reporter:id,name,email',
                'reportable' => fn (MorphTo $morph) => $morph->morphWith([Collection::class => ['user']]),
            ]))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('reportable_type')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => class_basename($state) === 'User' ? 'Profile' : class_basename($state)),
                TextColumn::make('subject')
                    ->label('Reported')
                    ->state(fn (Report $record) => $record->subjectLabel())
                    ->description(fn (Report $record) => static::preview($record))
                    ->wrap(),
                TextColumn::make('reason')
                    ->formatStateUsing(fn (ReportReason $state) => $state->label())
                    ->description(fn (Report $record) => $record->details)
                    ->wrap(),
                TextColumn::make('reporter.email')->label('Reported by')->placeholder('Deleted user')->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        Report::RESOLVED => 'success',
                        Report::DISMISSED => 'gray',
                        default => 'warning',
                    })
                    ->description(fn (Report $record) => $record->resolution),
                TextColumn::make('created_at')->label('Reported')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        Report::PENDING => 'Pending',
                        Report::RESOLVED => 'Resolved',
                        Report::DISMISSED => 'Dismissed',
                    ])
                    ->default(Report::PENDING),
                SelectFilter::make('reportable_type')
                    ->label('Type')
                    ->options([
                        (new User)->getMorphClass() => 'Profile',
                        (new Collection)->getMorphClass() => 'Collection',
                    ]),
                SelectFilter::make('reason')->options(ReportReason::options()),
            ])
            ->recordActions([
                ActionGroup::make([
                    static::moderate('hideCollection', 'Hide collection', Heroicon::OutlinedEyeSlash)
                        ->modalDescription('Makes the collection private and turns its share link off. The owner can\'t share it again until it is un-hidden under Content → Collections.')
                        ->visible(fn (Report $record) => $record->reportable instanceof Collection && ! $record->reportable->hidden_at)
                        ->action(fn (Report $record) => static::resolve($record, 'Collection hidden', fn () => $record->reportable->hide())),
                    static::moderate('clearBio', 'Clear bio', Heroicon::OutlinedDocumentMinus)
                        ->modalDescription('Removes the bio from the profile.')
                        ->visible(fn (Report $record) => $record->reportedUser()?->bio !== null && $record->reportable instanceof User)
                        ->action(fn (Report $record) => static::resolve($record, 'Bio cleared', fn () => $record->reportedUser()->clearBio())),
                    static::moderate('removePhotos', 'Remove photo and cover', Heroicon::OutlinedPhoto)
                        ->modalDescription('Removes the profile photo and cover picture.')
                        ->visible(fn (Report $record) => $record->reportable instanceof User)
                        ->action(fn (Report $record) => static::resolve($record, 'Photo and cover removed', fn () => $record->reportedUser()->removePhotos())),
                    static::moderate('suspendUser', 'Suspend user', Heroicon::OutlinedNoSymbol)
                        ->color('danger')
                        ->modalDescription('Signs the user out everywhere, refuses sign-in, and hides their profile and collections from everyone. Undo it on the Users page.')
                        ->visible(fn (Report $record) => $record->reportedUser() && ! $record->reportedUser()->isSuspended())
                        ->action(fn (Report $record) => static::resolve($record, 'User suspended', fn () => $record->reportedUser()->suspend())),
                    static::moderate('dismiss', 'Dismiss', Heroicon::OutlinedXMark)
                        ->color('gray')
                        ->modalDescription('Closes the report without changing anything.')
                        ->action(fn (Report $record) => $record->dismiss(static::admin())),
                ])->visible(fn (Report $record) => $record->status === Report::PENDING),
                DeleteAction::make(),
            ]);
    }

    protected static function moderate(string $name, string $label, Heroicon $icon): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->authorize('update')
            ->requiresConfirmation();
    }

    protected static function resolve(Report $record, string $resolution, callable $apply): void
    {
        $apply();
        $record->resolve($resolution, static::admin());

        Notification::make()->success()->title($resolution)->send();
    }

    protected static function admin(): mixed
    {
        return Filament::auth()->user();
    }

    /** The reported text, so it can be judged without leaving the list. */
    protected static function preview(Report $record): ?string
    {
        return match (true) {
            $record->reportable instanceof User => $record->reportable->bio,
            $record->reportable instanceof Collection => $record->reportable->description,
            default => null,
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageReports::route('/'),
        ];
    }
}
