<?php

namespace Paymenter\Extensions\Servers\BloxentBridge\Admin\Pages;

use App\Models\Product;
use App\Models\Server;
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
use Paymenter\Extensions\Servers\BloxentBridge\Line;
use Paymenter\Extensions\Servers\BloxentBridge\Mover;

class MoveIn extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-login-box-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Bridge';

    protected static ?string $title = 'Move in';

    protected static ?string $slug = 'bloxent-bridge-move';

    protected static ?int $navigationSort = 2;

    protected ?string $subheading = 'Products that still use the link Paymenter brings along. Moving changes nothing on a server, and you can go back by choosing the old server for the product again.';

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
        return Product::query()->whereIn('server_id', Server::where('extension', 'Pterodactyl')->select('id'));
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    /** @return array{int, int, string} how many fit, how many do not, and what the owner reads */
    private static function says(Product $product, mixed $to): array
    {
        try {
            $is = Mover::look($product, Line::of(Server::where('extension', 'BloxentBridge')->find($to)));
        } catch (Exception $e) {
            return [0, 0, $e->getMessage()];
        }
        $text = $is['fits']->count().' of '.($is['fits']->count() + $is['misses']->count()).' running services were found in this panel and move with their servers.';
        if ($is['misses']->isNotEmpty()) {
            $text .= ' Not found, or in an account with another address: '.$is['misses']->take(12)->map(fn ($one): string => "#{$one->id}")->implode(', ').($is['misses']->count() > 12 ? ' and more.' : '.');
        }
        if ($left = Mover::left($product)) {
            $text .= ' Not taken over from the settings: '.implode(', ', $left).'.';
        }

        return [$is['fits']->count(), $is['misses']->count(), $text];
    }

    public function table(Table $table): Table
    {
        return $table->query(self::products()->withCount('services'))->emptyStateHeading('Nothing to move')->columns([
            TextColumn::make('name')->label('Product')->searchable(),
            TextColumn::make('services_count')->label('Services'),
            TextColumn::make('server.name')->label('Server now'),
        ])->recordActions([
            Action::make('move')->label('Move')->modalHeading(fn (Product $record): string => "Move {$record->name}")->modalSubmitActionLabel('Move')->schema([
                Select::make('to')->label('To the panel')->options(fn (): array => collect(Line::all())->mapWithKeys(fn (Line $one): array => [$one->id => Server::find($one->id)?->name ?? $one->url])->all())->default(fn (): ?int => Line::all()[0]->id ?? null)->required()->live(),
                Text::make(fn (Get $get, Product $record): string => $get('to') ? self::says($record, $get('to'))[2] : 'Connect a panel first, under Servers.'),
                Checkbox::make('leave')->label('Move although some were not found. They keep running, but the shop no longer steers them.')->visible(fn (Get $get, Product $record): bool => $get('to') && self::says($record, $get('to'))[1] > 0)->accepted(),
            ])->action(function (Product $record, array $data): void {
                try {
                    $many = Mover::move($record, Server::where('extension', 'BloxentBridge')->findOrFail($data['to']));
                    Notification::make()->title($many === 1 ? 'One service moved' : "$many services moved")->success()->send();
                } catch (Exception $e) {
                    Notification::make()->title('It stopped half-way. Nothing is lost, just do it again.')->body($e->getMessage())->danger()->send();
                }
            }),
        ]);
    }
}
