<?php

namespace Paymenter\Extensions\Servers\BloxentBridge\Admin\Pages;

use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as Tables;
use Paymenter\Extensions\Servers\BloxentBridge\Line;
use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;
use Paymenter\Extensions\Servers\BloxentBridge\Mover;

class MoveIn extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-login-box-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Bridge';

    protected static ?string $title = 'Move in';

    protected static ?string $slug = 'bloxent-bridge-move';

    protected static ?int $navigationSort = 2;

    protected ?string $subheading = 'Products that still use the link Paymenter brings along, products that came with Move from an older shop, and services here that have no server yet. Moving changes nothing on a server, and you can go back by choosing the old server for the product again.';

    public static function canAccess(): bool
    {
        $me = auth()->user();

        return (bool) $me?->hasPermission('admin.services.update') && $me->hasPermission('admin.products.update');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::products()->exists();
    }

    private static function products(): Builder
    {
        $runs = fn (Builder $query) => $query->whereIn('status', [Service::STATUS_ACTIVE, Service::STATUS_SUSPENDED])->whereNotIn('id', Link::whereNotIn('state', [Link::ENDED, Link::GONE])->select('number'));

        return Product::query()->where(fn (Builder $query) => $query->whereIn('server_id', Server::where('extension', 'Pterodactyl')->select('id'))
            ->orWhere(fn (Builder $query) => $query->whereIn('server_id', Server::where('extension', 'BloxentBridge')->select('id'))->whereHas('services', $runs))
            ->when(Tables::hasTable('ext_bxmove_links'), fn (Builder $query) => $query->orWhere(fn (Builder $query) => $query->whereNull('server_id')->whereHas('services', fn (Builder $query) => $runs($query)->whereIn('id', DB::table('ext_bxmove_links')->where('kind', 'services')->where('made', true)->selectRaw('cast(new as unsigned)'))))));
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    /** @return array{int, int, string, int} how many fit, how many do not, what the owner reads, and how many fit by address alone */
    private static function says(Product $product, mixed $to): array
    {
        try {
            $is = once(fn (): array => Mover::look($product, Line::of(Server::where('extension', 'BloxentBridge')->find($to))));
        } catch (Exception $e) {
            return [0, 0, $e->getMessage(), 0];
        }
        $text = $is['fits']->count().' of '.($is['fits']->count() + $is['guess']->count() + $is['misses']->count()).' running services were found in this panel and move with their servers.';
        if ($is['guess']->isNotEmpty()) {
            $text .= ' Without a number in the panel, but the customer has one service and one server: '.$is['guess']->take(12)->map(fn (array $one): string => "#{$one['service']->id} and \"{$one['there']['name']}\"")->implode(', ').($is['guess']->count() > 12 ? ' and more.' : '.');
        }
        if ($is['misses']->isNotEmpty()) {
            $text .= ' Not found, or in an account with another address: '.$is['misses']->take(12)->map(fn ($one): string => "#{$one->id}")->implode(', ').($is['misses']->count() > 12 ? ' and more.' : '.');
        }
        if ($left = Mover::left($product)) {
            $text .= ' Not taken over from the settings: '.implode(', ', $left).'.';
        }

        return [$is['fits']->count(), $is['misses']->count(), $text, $is['guess']->count()];
    }

    public function table(Table $table): Table
    {
        return $table->query(self::products()->withCount('services'))->emptyStateHeading('Nothing to move')->columns([
            TextColumn::make('name')->label('Product')->searchable(),
            TextColumn::make('services_count')->label('Services'),
            TextColumn::make('server.name')->label('Server now')->placeholder('None'),
        ])->recordActions([
            Action::make('move')->label('Move')->modalHeading(fn (Product $record): string => "Move {$record->name}")->modalSubmitActionLabel('Move')->schema([
                Select::make('to')->label('To the panel')->options(fn (): array => collect(Line::all())->mapWithKeys(fn (Line $one): array => [$one->id => Server::find($one->id)?->name ?? $one->url])->all())->default(fn (): ?int => Line::all()[0]->id ?? null)->required()->live(),
                Text::make(fn (Get $get, Product $record): string => $get('to') ? self::says($record, $get('to'))[2] : 'Connect a panel first, under Servers.'),
                Checkbox::make('guess')->label('Take these over too')->visible(fn (Get $get, Product $record): bool => $get('to') && self::says($record, $get('to'))[3] > 0),
                Checkbox::make('leave')->label('Move although some were not found. They keep running, but the shop no longer steers them.')->visible(fn (Get $get, Product $record): bool => $get('to') && self::says($record, $get('to'))[1] > 0)->accepted(),
            ])->action(function (Product $record, array $data): void {
                try {
                    $many = Mover::move($record, Server::where('extension', 'BloxentBridge')->findOrFail($data['to']), (bool) ($data['guess'] ?? false));
                    Notification::make()->title($many === 1 ? 'One service moved' : "$many services moved")->success()->send();
                } catch (Exception $e) {
                    Notification::make()->title('It stopped half-way. Nothing is lost, just do it again.')->body($e->getMessage())->danger()->send();
                }
            }),
        ]);
    }
}
