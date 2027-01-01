<?php
// tests/live.php: the shop and a real panel, joined with a code. Makes, pauses and deletes real test servers. The shop's side is rolled back, the panel's side is cleared.
chdir('/app');
require '/app/vendor/autoload.php';
require '/tmp/bx-assert.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Helpers\ExtensionHelper;
use App\Models\{Category, Order, Product, Server, Service, User};
use Illuminate\Support\Facades\{Auth, Cache, DB, Mail, Queue, Schema};
use Illuminate\Support\Str;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\BloxentBridge\{Keeper, Line, Refused, Silent};
use Paymenter\Extensions\Servers\BloxentBridge\Livewire\Panel;
use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;

$good = $bad = 0;
function is(string $what, mixed $want, mixed $got): void
{
    global $good, $bad;
    if ($want === $got) { $good++; return; }
    $bad++; echo "WRONG  $what: wanted ".json_encode($want, 256).', got '.Str::limit(json_encode($got, 256), 400)."\n";
}
function no(string $what, string $why, Closure $do): void { try { $do(); is($what, $why, 'nothing stopped it'); } catch (Refused $e) { is($what, $why, $e->word); } catch (Silent $e) { is($what, $why, 'silent'); } }
$wait = function (Closure $until, int $most = 60): bool { for ($i = 0; $i < $most * 2; $i++) { if ($until()) { return true; } usleep(500000); } return false; };

// A new table ends a transaction, so it comes before.
    Schema::hasTable('ext_bxbridge_keys') || ExtensionHelper::runMigrations('extensions/Servers/BloxentBridge/database/migrations');
    DB::beginTransaction(); $links = [];
try {
    Mail::fake(); Queue::fake(); Cache::setDefaultDriver('array'); $app->instance(Illuminate\Cache\RateLimiter::class, new Illuminate\Cache\RateLimiter(Cache::driver('array'))); Illuminate\Support\Facades\Facade::clearResolvedInstance(Illuminate\Cache\RateLimiter::class);
    $app->instance(Illuminate\Foundation\Vite::class, new class { public function __invoke() { return new Illuminate\Support\HtmlString(''); } public function __call($name, $with) { return ''; } });
    // With keys in KEYS a panel without our half is asked: Pterodactyl 1 or Pelican. {"url": …, "app_key": …, "client_key": …}
    $keys = json_decode((string) getenv('KEYS'), true); if ($keys) { Server::where('extension', 'BloxentBridge')->get()->each(fn ($one) => $one->update(['enabled' => false])); $old = Server::create(['name' => 'Old panel', 'extension' => 'BloxentBridge', 'type' => 'server', 'enabled' => true]); foreach (['way' => 'keys'] + $keys as $k => $v) { $old->settings()->create(['key' => $k, 'value' => $v, 'type' => 'string', 'encrypted' => $k !== 'way' && $k !== 'url']); } }
    $line = $keys ? Line::of($old->fresh()) : Line::all()[0]; $row = Server::findOrFail($line->id); $ext = ExtensionHelper::getExtension('server', 'BloxentBridge', $row->settings); $has = $line->choices();
    $egg = (int) $argv[1]; $node = (int) $argv[2];
    $person = fn (bool $sure = true) => tap(User::withoutEvents(fn () => User::create(['first_name' => 'Anna', 'last_name' => 'Lang', 'email' => strtolower(Str::random(12)).'@example.com', 'password' => 'x'])), fn ($u) => $u->forceFill(['email_verified_at' => $sure ? now() : null])->saveQuietly())->fresh();
    $cat = Category::create(['name' => 'Bridge', 'slug' => 'b-'.Str::random(6)]);
    $product = function (array $set) use ($cat, $row): Product { $p = Product::create(['name' => 'Box', 'slug' => 'b-'.Str::random(8), 'category_id' => $cat->id, 'server_id' => $row->id]); foreach ($set as $k => $v) { $p->settings()->create(['key' => $k, 'value' => is_array($v) ? json_encode($v) : $v, 'type' => is_array($v) ? 'array' : 'string']); } $p->plans()->create(['name' => 'M', 'type' => 'recurring', 'billing_period' => 1, 'billing_unit' => 'month']); return $p->fresh(); };
    $currency = App\Models\Currency::first()->code;
    $buy = function (Product $p, User $u, array $props = []) use ($currency): Service { $o = Order::withoutEvents(fn () => Order::create(['user_id' => $u->id, 'currency_code' => $currency])); $s = Service::withoutEvents(fn () => Service::create(['order_id' => $o->id, 'user_id' => $u->id, 'product_id' => $p->id, 'plan_id' => $p->plans->first()->id, 'currency_code' => $currency, 'quantity' => 1, 'price' => 9, 'status' => 'active', 'expires_at' => now()->addMonth()])); foreach ($props as $k => $v) { $s->properties()->create(['key' => $k, 'name' => $k, 'value' => $v]); } return $s->fresh(); };
    $set = ['eggs' => [$egg], 'nodes' => [$node], 'memory' => 128, 'disk' => 256, 'cpu' => 50, 'swap' => 0, 'io' => 500, 'databases' => 1, 'backups' => 1, 'ports' => 0];
    $p = $product($set); $anna = $person();
    $make = function (Service $s) use (&$links): Link { ExtensionHelper::createServer($s); $l = Link::of($s); $links[] = $l; Keeper::step($l); return $l->refresh(); };

    // ---- Settings and buying
    $f = collect($ext->getProductConfig(['eggs' => array_column($has['eggs'], 'id')]))->keyBy('name'); is('games', count($has['eggs']), count($f['eggs']['options'])); is('variables of the games', true, count($f['ports_for']['options']) > 5);
    $c = collect($ext->getCheckoutConfig($p, [], ExtensionHelper::settingsToArray($p->settings)))->keyBy('name'); is('one game is not asked', ['server_name'], $c->keys()->all());
    $try = fn (array $fields, array $with) => collect($fields)->mapWithKeys(fn ($one) => [$one['name'] => Illuminate\Support\Facades\Validator::make(['v' => $with[$one['name']] ?? null], ['v' => $one['validation'] ?? []])->errors()->first('v')])->filter()->all();
    is('fits', [], $try($c->all(), ['server_name' => 'Anna’s world']));
    $big = $ext->getCheckoutConfig($p, [], ['eggs' => [$egg], 'nodes' => [$node], 'memory' => 128, 'disk' => 256, 'cpu' => 1, 'ports_for' => array_fill(0, 1, 'NOT_THERE')]); is('ports of nobody count too', [], $try($big, ['server_name' => 'x']));

    // ---- Making
    $s = $buy($p, $anna, ['server_name' => "Anna’s\n world"]); $l = $make($s);
    is('made', [Link::READY, null, 'Anna’s world'], [$l->state, $l->note, $l->name()]); is('address', 1, preg_match('/^[\w.:-]+:\d+$/', (string) ($l->there['address'] ?? ''))); is('size', ['memory' => 128, 'disk' => 256, 'cpu' => 50], $l->there['size'] ?? null);
    $id = $l->there['id']; $again = $line->ask('make', ['service' => $s->id, 'person' => Line::person($anna)] + array_filter($l->what, fn ($one) => $one !== []), 60); is('an order that comes twice makes one', $id, $again['server']['id']);
    ExtensionHelper::createServer($s); Keeper::step($l->refresh()); is('ordered twice', $id, $l->refresh()->there['id']);
    is('installed', true, $wait(function () use ($line, $l) { Keeper::look($line, collect([$l->refresh()])); return $l->refresh()->settled; })); is('letter', 'ready', $l->told);

    // ---- The page
    Auth::login($anna); $page = fn () => Livewire::test(Panel::class, ['service' => $s->fresh()]);
    $live = fn (bool $lines = false) => $line->ask('live', ['service' => $s->id, 'person' => Line::person($anna), 'lines' => $lines]);
    is('door', $keys ? 'plain' : null, $live()['door']); is('runs', true, $wait(fn () => ($live()['now']['state'] ?? '') === 'running', 40));
    $html = $page()->html(); is('page', [true, true, true], [str_contains($html, 'Running'), str_contains($html, $l->there['address']), str_contains($html, route('bxbridge.open', $s->id))]);
    is('console', true, $wait(fn () => count($live(true)['lines']) > 0, 15));
    $page()->set('console', true)->set('line', 'say hello from the shop')->call('send')->assertSet('line', ''); is('command arrives', true, $wait(fn () => str_contains(implode("\n", $live(true)['lines']), 'hello from the shop'), 15));
    $page()->call('press', 'stop'); is('stops', true, $wait(fn () => ($live()['now']['state'] ?? '') === 'offline', 40)); $page()->call('press', 'reinstall'); $page()->call('press', 'start'); is('starts', true, $wait(fn () => ($live()['now']['state'] ?? '') === 'running', 40));
    no('two lines', 'values', fn () => $line->ask('command', ['service' => $s->id, 'line' => "a\nb"])); no('other power', 'values', fn () => $line->ask('power', ['service' => $s->id, 'what' => 'reinstall']));
    $bob = $person(); Auth::login($bob); try { $page()->assertStatus(404); is('not for others', 1, 1); } catch (Throwable $e) { is('not for others', 403, $e->getMessage()); } is('nobody is known there', $keys ? 'plain' : 'join', $line->ask('live', ['service' => $s->id, 'person' => Line::person($bob), 'lines' => false])['door']); Auth::login($anna);

    // ---- Money
    ExtensionHelper::suspendServer($s); Keeper::step($l->refresh()); Keeper::look($line, collect([$l->refresh()])); is('paused', ['paused', true], [$l->refresh()->there['state'], $l->held_there]); $s->update(['status' => 'suspended']); is('page while paused', true, str_contains($page()->html(), 'Paused')); no('no button while paused', 'busy', fn () => $line->ask('power', ['service' => $s->id, 'what' => 'start']));
    $s->update(['status' => 'active']); ExtensionHelper::unsuspendServer($s); Keeper::step($l->refresh()); Keeper::look($line, collect([$l->refresh()])); is('open again', 'ready', $l->refresh()->there['state']);
    $line->ask('paid', ['all' => [Keeper::paid($l)]]); $line->ask('paid', ['all' => [['at' => 5, 'state' => 'cancelled'] + Keeper::paid($l)]]); is('sweep pays', null, $l->refresh()->update(['paid_at' => null]) ? null : 1); Keeper::sweep(); is('told what is paid', true, $l->refresh()->paid_at !== null);
    $p->settings()->where('key', 'memory')->update(['value' => 256]); $s = $s->fresh(); ExtensionHelper::upgradeServer($s); Keeper::step($l->refresh()); Keeper::look($line, collect([$l->refresh()])); is('bigger', 256, $l->refresh()->there['size']['memory']);

    // ---- People
    if ($keys) {
        is('a plain link', ["{$line->url}/server/{$l->there['short']}", null], array_values(array_intersect_key($line->ask('enter', ['person' => Line::person($anna), 'service' => $s->id]), ['url' => 1, 'why' => 1])));
        $s2 = $buy($p, $bob); $l2 = $make($s2); $wait(function () use ($line, $l2) { Keeper::look($line, collect([$l2->refresh()])); return $l2->refresh()->settled; }); $s2->update(['user_id' => $anna->id]); Keeper::owner($l2->refresh()); Keeper::step($l2->refresh()); is('given away', null, $l2->refresh()->note); is('still ours', 'ready', $line->ask('look', ['services' => [$s2->id]])['servers'][$s2->id]['state']);
        require '/tmp/bridge-keys.php';
    } else {
    $in = $line->ask('enter', ['person' => Line::person($anna), 'service' => $s->id]); is('comes in', [null, 1], [$in['why'], preg_match('~/extensions/bridge/in\?k=[0-9a-f]{64}$~', $in['url'])]); is('stranger does not', 'join', $line->ask('enter', ['person' => Line::person($bob), 'service' => $s->id])['why']);
    $eve = $person(false); $s2 = $buy($p, $eve); $l2 = $make($s2); is('address not confirmed: a server, but no way in', [Link::READY, 'join'], [$l2->state, $line->ask('enter', ['person' => Line::person($eve)])['why']]); $eve->forceFill(['email_verified_at' => now()])->saveQuietly(); is('confirmed later', null, $line->ask('enter', ['person' => Line::person($eve)])['why']);
    $fake = $person(); $fake->forceFill(['email' => $anna->email.'x'])->saveQuietly(); $twin = ['id' => $fake->id, 'email' => $anna->email, 'sure' => true]; $s3 = $buy($p, $fake); $t = $line->ask('make', ['service' => $s3->id, 'person' => $twin] + array_filter(Keeper::what($set, [], $s3), fn ($one) => $one !== []), 60); is('same address is no proof', 'join', $line->ask('enter', ['person' => $twin])['why']); $links[] = Link::create(['number' => $s3->id, 'service_id' => $s3->id, 'server_id' => $row->id, 'state' => Link::READY, 'what' => [], 'there' => $t['server']]);
    $wait(function () use ($line, $l2) { Keeper::look($line, collect([$l2->refresh()])); return $l2->refresh()->settled; }); $s2->update(['user_id' => $bob->id]); $l2->refresh(); Keeper::owner($l2); Keeper::step($l2->refresh()); is('given away', [null, null], [$l2->refresh()->note, $line->ask('enter', ['person' => Line::person($bob), 'service' => $s2->id])['why']]); is('still ours', 'ready', $line->ask('look', ['services' => [$s2->id]])['servers'][$s2->id]['state']);
    }

    // ---- No
    $what = fn (array $more, ?Service $of = null) => ['service' => ($of ?? $s)->id + 5_000_000, 'person' => Line::person($anna)] + $more + array_filter(Keeper::what($set, [], $s), fn ($one) => $one !== []);
    no('no such game', 'egg', fn () => $line->ask('make', $what(['egg' => 99999]))); no('too big', 'no_room', fn () => $line->ask('make', $what(['nodes' => [99999]]))); no('nonsense', 'values', fn () => $line->ask('make', $what(['size' => ['memory' => -5, 'disk' => 1, 'cpu' => 1]]))); no('unknown service', 'unknown', fn () => $line->ask('live', ['service' => 999999999, 'person' => Line::person($anna)])); no('no such word', $keys ? 'unknown' : 'silent', fn () => $line->ask('drop'));
    no('not a server of the shop', 'unknown', fn () => $line->ask('end', ['service' => 2]));

    // ---- The end
    ExtensionHelper::terminateServer($s); $l->refresh(); is('waits a week', [Link::ENDING, 7, 'ending'], [$l->state, (int) round(now()->diffInDays($l->ends_at)), $l->told]); Keeper::step($l); is('paused at once', true, $l->refresh()->held_there); is('still there', 'paused', $line->ask('look', ['services' => [$s->id]])['servers'][$s->id]['state']);
    ExtensionHelper::createServer($s); Keeper::step($l->refresh()); is('back in time', [Link::READY, false, $id], [$l->refresh()->state, $l->held_there, $l->there['id']]);
    ExtensionHelper::terminateServer($s); $s->update(['status' => 'cancelled']); Keeper::now($l->refresh()); is('deleted', Link::ENDED, $l->refresh()->state); is('gone there', 'gone', $line->ask('look', ['services' => [$s->id]])['servers'][$s->id]['state']);
    no('an old order does not make it again', 'gone', fn () => $line->ask('make', ['service' => $s->id, 'person' => Line::person($anna)] + array_filter(['again' => false] + $l->what, fn ($one) => $one !== [])));
    $s->update(['status' => 'active']); $l = $make($s); is('ordered anew', [Link::READY, true], [$l->state, ($l->there['id'] ?? $id) !== $id]);
} catch (Throwable $e) {
    $bad++; echo 'BROKE  '.$e::class.': '.Str::limit($e->getMessage(), 600).' at '.$e->getFile().':'.$e->getLine()."\n".Str::limit($e->getTraceAsString(), 1500)."\n";
} finally {
    foreach ($links as $one) { for ($i = 0; $i < 60; $i++) { try { $line->ask('end', ['service' => $one->number], 40); break; } catch (Refused $e) { if ($e->word !== 'busy') { in_array($e->word, ['gone', 'unknown']) || print("LEFT $one->number: $e->word $e->said\n"); break; } sleep(1); } catch (Silent $e) { echo "LEFT $one->number\n"; break; } } }
    while (DB::transactionLevel()) DB::rollBack();
}
echo "$good right, $bad wrong\n"; exit($bad ? 1 : 0);
