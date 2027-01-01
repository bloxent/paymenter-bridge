<?php

namespace Paymenter\Extensions\Servers\BloxentBridge;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Server;
use App\Events\Invoice as InvoiceEvent;
use App\Events\Service as ServiceEvent;
use App\Helpers\ExtensionHelper;
use App\Livewire\Products\{Checkout, Show};
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use Closure;
use Exception;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\BloxentBridge\Livewire\{Backups, Databases, Files, Helpers, Panel, Schedules, Settings};
use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;

use function Livewire\on;

#[ExtensionMeta(
    name: 'Bridge',
    description: 'Your shop and your Pterodactyl panel as one: buying makes the server, one sign-in for both, and customers run their server from the shop.',
    version: '1.2.0',
    author: 'Bloxent by Zrzur',
    url: 'https://github.com/bloxent/paymenter-bridge',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMjggMTI4IiBmaWxsPSJub25lIj48cGF0aCBkPSJNMTQgODRDMzAgMjYgOTggMjYgMTE0IDg0IiBzdHJva2U9IiNGMkFCNjIiIHN0cm9rZS13aWR0aD0iMTAiIHN0cm9rZS1saW5lY2FwPSJyb3VuZCIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCIgZmlsbD0ibm9uZSIvPjxwYXRoIGQ9Ik00MCA1MlY4MiIgc3Ryb2tlPSIjRkZEOEFFIiBzdHJva2Utd2lkdGg9IjYiIHN0cm9rZS1saW5lY2FwPSJyb3VuZCIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCIgZmlsbD0ibm9uZSIvPjxwYXRoIGQ9Ik02NCA0NFY4MiIgc3Ryb2tlPSIjRkZEOEFFIiBzdHJva2Utd2lkdGg9IjYiIHN0cm9rZS1saW5lY2FwPSJyb3VuZCIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCIgZmlsbD0ibm9uZSIvPjxwYXRoIGQ9Ik04OCA1MlY4MiIgc3Ryb2tlPSIjRkZEOEFFIiBzdHJva2Utd2lkdGg9IjYiIHN0cm9rZS1saW5lY2FwPSJyb3VuZCIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCIgZmlsbD0ibm9uZSIvPjxyZWN0IHg9IjQiIHk9IjgyIiB3aWR0aD0iMTIwIiBoZWlnaHQ9IjE0IiByeD0iNyIgZmlsbD0iIzhFODdFMCIvPjxyZWN0IHg9IjE2IiB5PSIxMDAiIHdpZHRoPSIxOCIgaGVpZ2h0PSIxOCIgcng9IjUiIGZpbGw9IiM1NzUxOTkiLz48cmVjdCB4PSI5NCIgeT0iMTAwIiB3aWR0aD0iMTgiIGhlaWdodD0iMTgiIHJ4PSI1IiBmaWxsPSIjNTc1MTk5Ii8+PC9zdmc+',
)]
class BloxentBridge extends Server
{
    private const string PATH = 'extensions/Servers/BloxentBridge/database/migrations';

    public function getConfig($values = []): array
    {
        // All fields are always returned: what is not returned is not kept.
        return [
            ['name' => 'way', 'type' => 'select', 'label' => 'Your panel', 'options' => ['code' => 'Pterodactyl 2 with Bridge', 'keys' => 'Pterodactyl 1 or Pelican, with keys'], 'default' => 'code', 'required' => true, 'live' => true, 'description' => 'With Bridge in the panel people also sign in only once for both, and shop and panel can wear one design.'],
            ['name' => 'url', 'type' => 'text', 'label' => 'Address of the panel', 'required' => false, 'placeholder' => 'https://panel.example.com', 'description' => 'Only for keys.'],
            ['name' => 'app_key', 'type' => 'password', 'label' => 'Application key', 'required' => false, 'encrypted' => true, 'description' => 'Only for keys. In the admin area of the panel under Application API: read and write for servers and users, read for everything else.'],
            ['name' => 'client_key', 'type' => 'password', 'label' => 'Key of an administrator', 'required' => false, 'encrypted' => true, 'description' => 'Only for keys. From the account of an administrator under API Credentials. With it the shop shows files, backups, console and the rest. Give it to nobody.'],
            ['name' => 'code', 'type' => 'password', 'label' => 'Code of the panel', 'required' => false, 'encrypted' => true, 'description' => 'In your panel, install the extension Bridge, open it in the admin area and make a code. It can make and delete servers: give it to nobody.'],
            ['name' => 'days', 'type' => 'number', 'label' => 'Days before a server is deleted', 'default' => 7, 'required' => false, 'min_value' => 0, 'max_value' => 90, 'description' => 'When a service ends, its server is switched off, the customer gets a letter, and after these days it is deleted.'],
            ['name' => 'signin', 'type' => 'checkbox', 'label' => 'Come from the panel without signing in again', 'default' => true, 'required' => false, 'description' => 'Only for people who connected both accounts, never for your team or for accounts with a second factor.'],
            ['name' => 'console', 'type' => 'checkbox', 'label' => 'Customers see the console in the shop', 'default' => true, 'required' => false],
            ...array_map(fn (string $one, string $label): array => ['name' => "part_$one", 'type' => 'checkbox', 'label' => $label, 'default' => true, 'required' => false], Link::PARTS, ['Customers manage files in the shop', 'Customers manage databases in the shop', 'Customers manage backups in the shop', 'Customers manage schedules in the shop', 'Customers let others help on their server in the shop', 'Customers change name and start values in the shop']),
            ['name' => 'design', 'type' => 'checkbox', 'label' => 'The shop wears the design of the panel', 'default' => true, 'required' => false, 'description' => 'When both have our theme Roost. It is joined by itself, as long as the theme has no code of its own in the shop.'],
            ['name' => 'by', 'type' => 'placeholder', 'label' => new HtmlString('Bloxent by Zrzur. How it works stands in the <a class="text-primary-600" href="https://github.com/bloxent/paymenter-bridge" target="_blank" rel="noopener">description</a>.')],
        ];
    }

    public function testConfig(): bool|string
    {
        try {
            $line = Line::from((array) $this->config);
            $line->forget();
            Keeper::greet($line);

            return true;
        } catch (Refused|Silent $e) {
            return $e->getMessage();
        }
    }

    public function boot(): void
    {
        View::addNamespace('bxbridge', __DIR__.'/resources/views');
        Lang::addNamespace('bxbridge', __DIR__.'/lang');
        foreach (['panel' => Panel::class, 'files' => Files::class, 'databases' => Databases::class, 'backups' => Backups::class, 'schedules' => Schedules::class, 'helpers' => Helpers::class, 'settings' => Settings::class] as $name => $class) {
            Livewire::component("bxbridge.$name", $class);
        }
        Gate::policy(Link::class, Policy::class);
        RateLimiter::for('bxbridge', fn (Request $request): Limit => Limit::perMinute(40)->by('bxbridge|'.($request->user()?->id ?? $request->ip())));
        require __DIR__.'/routes/web.php';
        on('render', fn ($component) => $component instanceof Show || $component instanceof Checkout ? function (string $html, callable $replace) use ($component): void {
            $free = rescue(fn (): ?int => $this->places($component->product), null);
            if ($free !== null && ($at = strrpos($html, '</')) !== false) {
                $replace(substr($html, 0, $at).view('bxbridge::places', ['free' => $free])->render().substr($html, $at));
            }
        } : null);
        // What is paid changed: the panel hears it within a minute.
        Event::listen(function (ServiceEvent\Updated $event): void {
            $service = $event->service;
            if ($service->wasChanged(['status', 'expires_at', 'price', 'user_id'])) {
                $given = $service->wasChanged('user_id');
                DB::afterCommit(fn () => rescue(function () use ($service, $given): void {
                    Link::where('number', $service->id)->update(['paid_at' => null]);
                    $given && ($link = Link::of($service)) && Keeper::owner($link);
                }));
            }
        });
        Event::listen([InvoiceEvent\Finalized::class, InvoiceEvent\Paid::class, InvoiceEvent\Updated::class], function (object $event): void {
            $invoice = $event->invoice;
            DB::afterCommit(fn () => rescue(fn () => $invoice instanceof Invoice && Link::whereIn('number', $invoice->items()->where('reference_type', Service::class)->pluck('reference_id'))->update(['paid_at' => null])));
        });
        if (app()->runningInConsole()) {
            Schedule::call(fn () => Keeper::sweep())->name('bxbridge-keeper')->everyMinute()->withoutOverlapping(5)->onOneServer();
        }
    }

    public function installed(): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function upgraded($old = null): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function getProductConfig($values = []): array
    {
        try {
            $has = Line::from((array) $this->config)->choices();
        } catch (Refused|Silent $e) {
            throw new Exception($e->getMessage(), previous: $e);
        }
        $names = array_column($has['eggs'], 'name', 'id');
        $chosen = array_filter($has['eggs'], fn (array $one): bool => in_array((string) $one['id'], array_map(strval(...), (array) ($values['eggs'] ?? [])), true));
        $keys = $open = [];
        foreach ($chosen as $egg) {
            foreach ($egg['values'] as $one) {
                $keys[$one['key']] = "{$one['name']} ({$one['key']})";
                $one['open'] && $open[$one['key']] = $keys[$one['key']];
            }
        }
        $many = fn (string $name, string $label, array $options, string $about, array $more = []): array => $more + ['name' => $name, 'type' => 'select', 'label' => $label, 'options' => $options, 'multiple' => true, 'database_type' => 'array', 'required' => false, 'description' => $about];
        $number = fn (string $name, string $label, int $default, string $unit, string $about = '', int $least = 0): array => ['name' => $name, 'type' => 'number', 'label' => $label, 'default' => $default, 'suffix' => $unit, 'required' => true, 'min_value' => $least, 'description' => $about];

        return [
            $many('eggs', 'Games', $names, 'With more than one, the customer chooses when buying.', ['required' => true, 'live' => true]),
            $number('memory', 'Memory', 4096, 'MiB', '0 is without a limit.'),
            $number('disk', 'Disk', 20480, 'MiB', '0 is without a limit.'),
            $number('cpu', 'Processor', 200, '%', '100 is one core, 0 is without a limit.'),
            $number('swap', 'Swap', 0, 'MiB', '-1 is without a limit.', -1),
            $number('io', 'Weight on the disk', 500, '', 'Between 10 and 1000.', 10),
            $number('databases', 'Databases', 0, ''),
            $number('backups', 'Backups', 1, ''),
            $number('ports', 'Ports the customer may add', 0, ''),
            $many('locations', 'Locations', array_column($has['locations'], 'name', 'id'), 'None: everywhere.'),
            $many('nodes', 'Nodes', array_column($has['nodes'], 'name', 'id'), 'None: wherever there is room.'),
            $many('ask', 'What the customer fills in', $open, 'Asked when buying. The rules of the game in the panel are checked at once.'),
            $many('ports_for', 'Values that need a port of their own', $keys, 'For games with more than one port, like the query port. Each gets a port that is not in use.'),
            ['name' => 'values', 'type' => 'textarea', 'label' => 'Values you fix', 'required' => false, 'placeholder' => 'MINECRAFT_VERSION=latest', 'description' => 'One in a line, KEY=value. The customer cannot change them when buying.'],
            $number('tell', 'Say how many places are left from this number on', 0, ''),
            ['name' => 'start', 'type' => 'checkbox', 'label' => 'Start the server when it is installed', 'default' => true, 'required' => false],
        ];
    }

    public function getCheckoutConfig(Product $product, $values = [], $settings = []): array
    {
        try {
            $line = Line::from((array) $this->config);
            $eggs = array_column($line->choices()['eggs'], null, 'id');
        } catch (Refused|Silent $e) {
            report($e);
            [$line, $eggs] = [null, []];
        }
        $mine = array_map(intval(...), (array) ($settings['eggs'] ?? []));
        $offered = array_intersect_key($eggs, array_flip($mine));
        $out = [];
        if (count($mine) > 1) {
            $out[] = ['name' => 'egg', 'type' => 'select', 'label' => __('bxbridge::t.game'), 'required' => true, 'options' => array_column($offered, 'name', 'id')];
        }
        $out[] = ['name' => 'server_name', 'type' => 'text', 'label' => __('bxbridge::t.name'), 'required' => true, 'default' => mb_substr((string) $product->name, 0, 60), 'validation' => ['max:60', function (string $field, mixed $value, Closure $fail) use ($line, $settings, $mine): void {
            if (Keeper::name($value) === null) {
                $fail(__('bxbridge::t.name_wrong'));
            } elseif ($line && $this->full($line, $settings, $mine[0] ?? 0)) {
                $fail(__('bxbridge::t.full'));
            }
        }]];
        foreach (array_unique((array) ($settings['ask'] ?? [])) as $key) {
            $of = array_filter($offered, fn (array $egg): bool => in_array($key, array_column($egg['values'], 'key'), true));
            $one = collect(reset($of)['values'] ?? [])->firstWhere('key', $key);
            if (! $one || ! $one['open'] || array_key_exists($key, Keeper::fixed($settings['values'] ?? null))) {
                continue;
            }
            $only = count($of) < count($offered) ? ' ('.implode(', ', array_column($of, 'name')).')' : '';
            $out[] = ['name' => $key, 'type' => 'text', 'label' => $one['name'].$only, 'required' => false, 'default' => $one['start'], 'description' => $one['about'], 'validation' => ['nullable', 'max:1000', function (string $field, mixed $value, Closure $fail) use ($one): void {
                // The rules come from the panel. One that this shop does not know is left to the panel.
                $wrong = rescue(fn () => Validator::make(['value' => $value], ['value' => explode('|', (string) $one['rules'])], [], ['value' => $one['name']])->errors()->first('value'), '', false);
                $wrong !== '' && $fail($wrong);
            }]];
        }

        return $out;
    }

    /** Nothing is sold that has no place. When the panel does not answer, the order waits for it. */
    private function full(Line $line, array $settings, int $egg): bool
    {
        return $this->room($line, $settings, $egg, 20) < 1;
    }

    /** What the page of a product says about room. Null: nothing. A number of pieces set by hand that is smaller goes first, and the shop shows that one itself. */
    private function places(?Product $product): ?int
    {
        if (! $product?->server_id || $product->server?->extension !== 'BloxentBridge') {
            return null;
        }
        $settings = ExtensionHelper::settingsToArray($product->settings);
        $from = (int) ($settings['tell'] ?? 0);
        if ($from < 1) {
            return null;
        }
        $free = $this->room(Line::of($product->server), $settings, (int) (((array) ($settings['eggs'] ?? []))[0] ?? 0), 120);

        return $free > $from || $product->stock !== null && $product->stock <= $free ? null : max(0, $free);
    }

    /** How many of these servers still fit. A panel that does not answer counts as "enough": the order waits for it. */
    private function room(Line $line, array $settings, int $egg, int $seconds): int
    {
        $ask = ['egg' => $egg, 'size' => Keeper::size($settings, [])] + array_filter(['ports' => array_values((array) ($settings['ports_for'] ?? [])), 'nodes' => array_map(intval(...), array_values((array) ($settings['nodes'] ?? []))), 'locations' => array_map(intval(...), array_values((array) ($settings['locations'] ?? [])))]);

        return Cache::remember("bxbridge-room-$seconds:".md5(serialize([$line->url, $ask])), $seconds, fn (): int => (int) rescue(fn () => $line->ask('room', $ask, $seconds > 60 ? 3 : 6)['room'], 10_000, false));
    }

    public function createServer(Service $service, $settings, $properties): array
    {
        Keeper::order($service, $settings, $properties);

        return [];
    }

    public function suspendServer(Service $service, $settings, $properties): bool
    {
        Keeper::hold($this->link($service), true);

        return true;
    }

    public function unsuspendServer(Service $service, $settings, $properties): bool
    {
        Keeper::hold($this->link($service), false);

        return true;
    }

    public function terminateServer(Service $service, $settings, $properties): bool
    {
        ($link = Link::of($service)) && Keeper::finish($link);

        return true;
    }

    /** Another product or other options: the size follows. The game and its files stay. */
    public function upgradeServer(Service $service, $settings, $properties): bool
    {
        Keeper::resize($this->link($service), Keeper::size($settings, $properties));

        return true;
    }

    public function getActions(Service $service, $settings = [], $properties = []): array
    {
        $link = Link::of($service);

        return $link ? array_map(fn (string $one): array => ['type' => 'view', 'name' => $one, 'label' => __("bxbridge::t.$one")], ['server', ...$link->parts()]) : [];
    }

    public function getView(Service $service, $settings, $properties, $view)
    {
        return view('bxbridge::view', ['service' => $service, 'part' => in_array($view, Link::PARTS, true) ? $view : 'panel']);
    }

    private function link(Service $service): Link
    {
        return Link::of($service) ?? throw new Exception('This service has no server yet.');
    }
}
