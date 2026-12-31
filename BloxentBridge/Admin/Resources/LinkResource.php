<?php

namespace Paymenter\Extensions\Servers\BloxentBridge\Admin\Resources;

use App\Admin\Resources\ServiceResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Paymenter\Extensions\Servers\BloxentBridge\Admin\Resources\LinkResource\Pages\ListLinks;
use Paymenter\Extensions\Servers\BloxentBridge\Keeper;
use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;

class LinkResource extends Resource
{
    private const array STATES = [Link::MAKING => 'Being made', Link::READY => 'In use', Link::STUCK => 'Needs you', Link::ENDING => 'Will be deleted', Link::ENDED => 'Deleted', Link::GONE => 'Not there any longer'];

    private const array NOTES = [
        'silent' => 'The panel does not answer. Nothing is lost, it is tried again by itself.', 'node' => 'The node does not answer. It is tried again by itself.', 'no_room' => 'No node has room for it. It is tried again every ten minutes.', 'no_port' => 'No node has a port left. It is tried again every ten minutes.',
        'egg' => 'The game is not in the panel any longer.', 'values' => 'The panel does not accept a value.', 'person' => 'The panel cannot make an account for this customer.', 'panel' => 'The panel could not do it. Its own log says why.', 'gone' => 'Somebody deleted it in the panel.', 'moved' => 'In the panel it belongs to somebody else now, so it was left alone.',
        'held' => 'An administrator paused it in the panel. A payment does not open it.', 'install' => 'The installation failed. Install it again in the panel.', 'active' => 'The service is active again. Nothing was deleted.', 'taken' => 'The server or the account belongs to another service already.', 'code' => 'The code of the panel is missing or wrong.', 'server' => 'The panel was removed from the shop.', 'lost' => 'The service was deleted before its server was made.',
    ];

    protected static ?string $model = Link::class;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-server-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Bridge';

    protected static ?string $modelLabel = 'server';

    protected static ?string $slug = 'bloxent-bridge';

    protected static ?int $navigationSort = 1;

    public static function getNavigationBadge(): ?string
    {
        return ((string) Link::where('state', Link::STUCK)->count()) ?: null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->emptyStateHeading('No server was sold yet')->modifyQueryUsing(fn (Builder $query) => $query->with(['service.user', 'server']))
            ->columns([
                TextColumn::make('number')->label('Server')->formatStateUsing(fn (Link $record): string => $record->name())->description(fn (Link $record): string => $record->service?->user?->email ?? 'The service was deleted')
                    ->url(fn (Link $record): ?string => $record->service_id ? ServiceResource::getUrl('edit', ['record' => $record->service_id]) : null)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn (Builder $q) => $q->where('number', $search)->orWhere('what->name', 'like', "%$search%")->orWhere('there->name', 'like', "%$search%")->orWhere('there->address', 'like', "%$search%")->orWhereHas('service.user', fn (Builder $q) => $q->where('email', 'like', "%$search%")))),
                TextColumn::make('state')->label('State')->formatStateUsing(fn (string $state, Link $record): string => (self::STATES[$state] ?? $state).($state === Link::READY && $record->held ? ', not paid' : ''))->color(fn (string $state): ?string => in_array($state, [Link::STUCK, Link::GONE], true) ? 'danger' : null)
                    ->description(fn (Link $record): ?string => implode(' ', array_filter([$record->note ? (self::NOTES[$record->note] ?? $record->note) : null, $record->said])) ?: null)->wrap(),
                TextColumn::make('there.address')->label('Address')->copyable()->placeholder('-'),
                TextColumn::make('ends_at')->label('Deleted on')->dateTime()->sortable()->placeholder('-'),
                TextColumn::make('server.name')->label('Panel')->placeholder('Gone')->toggleable(),
            ])
            ->filters([SelectFilter::make('state')->options(self::STATES)])
            ->recordActions([
                Action::make('look')->label('Look')->authorize('update')->visible(fn (Link $record): bool => in_array($record->state, [Link::READY, Link::MAKING], true))->action(fn (Link $record) => self::says($record, function () use ($record): void {
                    Keeper::step($record);
                    $record->there && rescue(fn () => Keeper::look($record->line(), collect([$record])), report: false);
                })),
                Action::make('again')->label(fn (Link $record): string => $record->state === Link::GONE ? 'Make a new one' : 'Try again')->authorize('update')->visible(fn (Link $record): bool => in_array($record->state, [Link::STUCK, Link::GONE], true) && $record->service_id !== null)->requiresConfirmation()
                    ->modalDescription(fn (Link $record): string => $record->state === Link::GONE ? 'The customer gets a new and empty server.' : 'It goes on where it stopped.')->action(fn (Link $record) => self::says($record, fn () => Keeper::again($record))),
                Action::make('finish')->label('Give it up')->color('danger')->authorize('update')->visible(fn (Link $record): bool => $record->state === Link::STUCK)->requiresConfirmation()->modalDescription('The server is paused and deleted after the days you have set. The service itself stays as it is.')->action(fn (Link $record) => self::says($record, fn () => Keeper::finish($record, true))),
                Action::make('spare')->label('Keep it')->authorize('update')->visible(fn (Link $record): bool => $record->state === Link::ENDING)->requiresConfirmation()->modalDescription('It is not deleted and runs again.')->action(fn (Link $record) => self::says($record, fn () => Keeper::step(Keeper::spare($record)))),
                Action::make('now')->label('Delete now')->color('danger')->authorize('update')->visible(fn (Link $record): bool => $record->state === Link::ENDING)->requiresConfirmation()->modalDescription('The server and everything on it is deleted at once. This cannot be undone.')->action(fn (Link $record) => self::says($record, fn () => Keeper::now($record))),
            ]);
    }

    private static function says(Link $record, callable $do): void
    {
        $do();
        $record->refresh();
        Notification::make()->title(self::STATES[$record->state] ?? $record->state)->body($record->note ? (self::NOTES[$record->note] ?? $record->note) : null)->status(in_array($record->state, [Link::STUCK, Link::GONE], true) ? 'danger' : 'success')->send();
    }

    public static function getPages(): array
    {
        return ['index' => ListLinks::route('/')];
    }
}
