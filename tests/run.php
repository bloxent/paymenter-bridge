<?php
// tests/run.php: runs in a Paymenter with this extension in place, everything is rolled back at the end. The panel is played by this file; tests/live.php asks a real one.
chdir('/app');
require '/app/vendor/autoload.php';
require '/tmp/bx-assert.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Helpers\ExtensionHelper;
use App\Models\{Category, Extension, Invoice, InvoiceItem, Order, Product, Role as Team, Server, Service, User};
use Illuminate\Http\Client\{ConnectionException, Factory, Request as Sent};
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Auth, Cache, DB, Http, Mail, Queue, Schema};
use Illuminate\Support\Str;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\BloxentBridge\{Door, Keeper, Line, Mover, Refused, Silent};
use Paymenter\Extensions\Servers\BloxentBridge\Admin\Pages\MoveIn;
use Paymenter\Extensions\Servers\BloxentBridge\Admin\Resources\LinkResource;
use Paymenter\Extensions\Servers\BloxentBridge\Livewire\Panel;
use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;

$good = $bad = 0;
function is(string $what, mixed $want, mixed $got): void
{
    global $good, $bad;
    if ($want === $got) { $good++; return; }
    $bad++; echo "WRONG  $what: wanted ".json_encode($want, 256).', got '.Str::limit(json_encode($got, 256), 400)."\n";
}
function has(string $what, string $needle, string $in, bool $yes = true): void { is($what, $yes, str_contains($in, $needle)); }

/** The panel as it answers over the line: signed, or silent, or wrong. */
final class Far
{
    public ?string $from = null; public array $log = []; public array $said = []; public array $servers = []; public string $trouble = ''; public array $no = []; public string $secret; public array $strays = []; public ?string $door = null; public int $room = 5; public array $extra = [];
    public function __construct() { $this->secret = str_repeat('k', 64); }
    public static function sign(string $secret, string ...$parts): string { $parts[] = hash('sha256', array_pop($parts)); return hash_hmac('sha256', implode("\n", $parts), $secret); }
    public function code(string $url = 'https://panel.example.com'): string { return 'bridge1.'.rtrim(strtr(base64_encode(json_encode(['u' => $url, 's' => $this->secret])), '+/', '-_'), '='); }
    public function __invoke(Sent $q)
    {
        $word = basename(parse_url($q->url(), PHP_URL_PATH)); $this->log[] = $word; $d = json_decode($q->body(), true); $this->from = $d['from'] ?? null; unset($d['from']); $this->said[$word] = $d; $h = fn ($n) => $q->header("X-Bridge-$n")[0] ?? '';
        if ($h('Sign') !== self::sign($this->secret, 'POST', "/$word", $h('Time'), $h('Once'), $q->body())) { return Http::response('', 403); }
        if ($this->trouble === 'off') { throw new ConnectionException('off'); }
        if ($this->trouble === 'other') { return Http::response(['ok' => true, 'server' => ['state' => 'ready']]); }
        $body = json_encode(isset($this->no[$word]) ? ['ok' => false, 'word' => $this->no[$word], 'text' => 'because'] : ['ok' => true] + $this->answer($word, $d));
        if ($this->trouble === 'late') { throw new ConnectionException('timed out'); }

        return Http::response($body, 200, ['X-Bridge-Answer' => self::sign($this->secret, 'ANSWER', $h('Once'), $body)]);
    }
    private function answer(string $word, array $d): array
    {
        $id = $d['service'] ?? 0; $s = &$this->servers[$id];
        return match ($word) {
            'choices' => ['eggs' => [['id' => 5, 'name' => 'Paper', 'images' => [], 'values' => [['key' => 'VERSION', 'name' => 'Version', 'about' => 'Which one', 'start' => 'latest', 'rules' => 'required|string|between:3,15', 'open' => true], ['key' => 'SECRET', 'name' => 'Inner', 'about' => '', 'start' => '', 'rules' => '', 'open' => false]]], ['id' => 6, 'name' => 'Rust', 'images' => [], 'values' => [['key' => 'QUERY_PORT', 'name' => 'Query', 'about' => '', 'start' => '1', 'rules' => 'required|integer', 'open' => false]]]], 'nodes' => [['id' => 1, 'name' => 'One', 'location' => 1, 'public' => true]], 'locations' => [['id' => 1, 'name' => 'Vienna']]],
            'room' => ['room' => $this->room], 'hello' => ['look' => $this->extra['look'] ?? null],
            'make' => ['server' => $s ??= ['state' => 'installing', 'id' => count($this->servers) + 10, 'short' => 'abcd1234', 'name' => $d['name'], 'egg' => $d['egg'], 'address' => '203.0.113.5:25565', 'size' => array_intersect_key($d['size'], ['memory' => 1, 'disk' => 1, 'cpu' => 1]), 'work' => false]],
            'pause' => tap([], function () use (&$s) { $s['state'] = 'paused'; }), 'resume' => tap([], function () use (&$s) { $s['state'] = 'ready'; }), 'size' => tap([], function () use (&$s, $d) { $s['size'] = $d['size']; }), 'end' => tap([], function () use (&$s) { $s = ['state' => 'gone']; }),
            'look' => ['servers' => array_map(fn ($one) => $this->servers[$one] ?? ['state' => 'unknown'], array_combine($d['services'], $d['services']))],
            'live' => ['server' => $s, 'door' => $this->door, 'now' => ['state' => 'running', 'memory' => 1048576 * 100, 'cpu' => 12.5, 'disk' => 1048576, 'uptime' => 60000], 'lines' => $d['lines'] ? ["\x1b[32mhello <b>you</b>\x1b[0m"] : []],
            'strays' => ['servers' => $this->strays], 'adopt' => ['server' => $this->servers[$id] = ['state' => 'ready', 'id' => $d['server'], 'short' => 'x', 'name' => 'Old', 'address' => '203.0.113.9:1', 'egg' => 5, 'size' => []]],
            'enter' => ['url' => 'https://panel.example.com/extensions/bridge/in?k=1', 'why' => null], 'join' => ['url' => 'https://panel.example.com/extensions/bridge/join?k=1'], default => [],
        };
    }
}

if (! Schema::hasTable('ext_bxbridge_links')) { echo "Turn the extension on first.\n"; exit(1); }
$app->instance('db.transactions', $tm = new Illuminate\Foundation\Testing\DatabaseTransactionsManager([DB::getDefaultConnection()])); DB::connection()->setTransactionManager($tm);
DB::beginTransaction();
$end = fn () => (function () { [$all, $this->terminatingCallbacks] = [$this->terminatingCallbacks, []]; foreach ($all as $one) $this->call($one); })->call(app());
try {
    Mail::fake(); Cache::setDefaultDriver('array'); $app->instance(Illuminate\Cache\RateLimiter::class, new Illuminate\Cache\RateLimiter(Cache::driver('array'))); Illuminate\Support\Facades\Facade::clearResolvedInstance(Illuminate\Cache\RateLimiter::class); Queue::fake();
    app(Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function (Throwable $e) { if (! $e instanceof Refused && ! $e instanceof Silent && ! str_contains($e->getMessage(), 'waits for you')) { echo 'REPORTED ', get_class($e), ': ', $e->getMessage(), ' ', basename($e->getFile()), ':', $e->getLine(), "\n"; } });
    $app->instance(Illuminate\Foundation\Vite::class, new class { public function __invoke() { return new Illuminate\Support\HtmlString(''); } public function __call($name, $with) { return ''; } });
    Server::where('extension', 'BloxentBridge')->get()->each(fn ($one) => DB::table('extensions')->where('id', $one->id)->update(['extension' => 'Elsewhere'])); Link::query()->delete(); Carbon::setTestNow('2026-06-10 12:00');
    $far = new Far; Http::swap(new Factory); Http::preventStrayRequests(); Http::fake(fn (Sent $q) => $far($q));
    $person = fn (?int $role = null) => tap(User::withoutEvents(fn () => User::create(['first_name' => 'Anna', 'last_name' => 'Lang', 'email' => strtolower(Str::random(12)).'@example.com', 'password' => 'x'])), fn ($u) => $u->forceFill(['role_id' => $role, 'email_verified_at' => now()])->saveQuietly())->fresh();
    $server = function (string $name, array $set, string $kind = 'BloxentBridge'): Server { $s = new Server; $s->forceFill(['name' => $name, 'extension' => $kind, 'type' => 'server', 'enabled' => true])->save(); foreach ($set as $k => $v) { $s->settings()->create(['key' => $k, 'value' => $v]); } return Server::findOrFail($s->id); };
    $row = $server('Panel', ['code' => $far->code(), 'days' => 7]); $cat = Category::create(['name' => 'B', 'slug' => 'b-'.Str::random(6)]); $currency = App\Models\Currency::first()->code;
    $product = function (Server $s, array $set) use ($cat): Product { $p = Product::create(['name' => 'Box', 'slug' => 'b-'.Str::random(8), 'category_id' => $cat->id, 'server_id' => $s->id]); foreach ($set as $k => $v) { $p->settings()->create(['key' => $k, 'value' => is_array($v) ? json_encode($v) : $v, 'type' => is_array($v) ? 'array' : 'string']); } $p->plans()->create(['name' => 'M', 'type' => 'recurring', 'billing_period' => 1, 'billing_unit' => 'month']); return $p->fresh(); };
    $anna = $person();
    $buy = function (Product $p, array $props = [], ?User $who = null, string $status = 'active') use ($anna, $currency): Service { $o = Order::withoutEvents(fn () => Order::create(['user_id' => ($who ?? $anna)->id, 'currency_code' => $currency])); $s = Service::withoutEvents(fn () => Service::create(['order_id' => $o->id, 'user_id' => $o->user_id, 'product_id' => $p->id, 'plan_id' => $p->plans->first()->id, 'currency_code' => $currency, 'quantity' => 1, 'price' => 9, 'status' => $status, 'expires_at' => now()->addMonth()])); foreach ($props as $k => $v) { $s->properties()->create(['key' => $k, 'name' => $k, 'value' => $v]); } return $s->fresh(); };
    $set = ['eggs' => ['5'], 'nodes' => ['1'], 'memory' => 2048, 'disk' => 4096, 'cpu' => 100, 'values' => "SECRET=owner\nnot this\n lower=x\nMOTD = a b ", 'ask' => ['VERSION', 'SECRET']]; $p = $product($row, $set);
    $go = function (Service $s): Link { ExtensionHelper::createServer($s); $l = Link::of($s); Keeper::step($l); return $l->refresh(); };

    // ---- The code and the line
    $codes = fn (string $c) => rescue(fn () => Line::from(['code' => $c])->url, 'no', false); is('codes', ['https://panel.example.com', 'no', 'no', 'no', 'no', 'http://10.0.0.5:80/p'], array_map($codes, [' '.$far->code('https://panel.example.com/').' ', '', 'bridge1.zzz', substr($far->code(), 1), $far->code('javascript:alert(1)'), $far->code('http://10.0.0.5:80/p')]));
    $ext = fn () => ExtensionHelper::getExtension('server', 'BloxentBridge', $row->settings); is('test', true, $ext()->testConfig()); $far->trouble = 'off'; has('test, off', 'does not answer', $ext()->testConfig()); $far->trouble = 'other'; has('somebody else answers', 'no answer of its own', $ext()->testConfig()); $far->trouble = ''; $right = $far->secret; $far->secret = str_repeat('x', 64); has('other secret', 'does not accept', $ext()->testConfig()); $far->secret = $right;

    // ---- Settings and buying
    Cache::flush(); $f = collect($ext()->getProductConfig(['eggs' => ['5', 6]]))->keyBy('name'); is('games', [5 => 'Paper', 6 => 'Rust'], $f['eggs']['options']); is('asked only what is open', ['VERSION' => 'Version (VERSION)'], $f['ask']['options']); is('ports for', 3, count($f['ports_for']['options'])); Cache::flush(); $far->trouble = 'off'; $said = ''; try { $ext()->getProductConfig([]); } catch (Exception $e) { $said = $e->getMessage(); } has('settings while off', 'does not answer', $said); is('buying while off', ['server_name'], array_column($ext()->getCheckoutConfig($p, [], $set), 'name')); $far->trouble = '';
    $c = fn (array $more = []) => collect($ext()->getCheckoutConfig($p, [], $more + $set))->keyBy('name'); is('fields', ['server_name', 'VERSION'], $c()->keys()->all()); is('two games', [5 => 'Paper', 6 => 'Rust'], $c(['eggs' => ['5', '6']])['egg']['options']); has('whose value', 'Paper', $c(['eggs' => ['5', '6']])['VERSION']['label']);
    $v = fn (array $one, mixed $value) => Illuminate\Support\Facades\Validator::make(['v' => $value], ['v' => array_merge(($one['required'] ?? false) ? ['required'] : [], $one['validation'])])->errors()->isEmpty(); is('version', [true, false, true], [$v($c()['VERSION'], '1.21.4'), $v($c()['VERSION'], 'x'), $v($c()['VERSION'], '')]); is('names', [true, false, false], [$v($c()['server_name'], 'My world'), $v($c()['server_name'], " \n"), $v($c()['server_name'], str_repeat('a', 61))]); $far->room = 0; Cache::flush(); is('full', false, $v($c()['server_name'], 'My world')); $far->room = 5; Cache::flush();
    is('what is fixed', ['SECRET' => 'owner', 'MOTD' => 'a b'], Keeper::fixed($set['values'])); is('a customer cannot change it', ['owner', '1.21', null], (function () use ($buy, $p) { $w = Keeper::what(ExtensionHelper::settingsToArray($p->settings), ['SECRET' => 'mine', 'VERSION' => '1.21', 'lower' => 'x'], $buy($p)); return [$w['values']['SECRET'], $w['values']['VERSION'], $w['values']['lower'] ?? null]; })());
    is('paid options', [8192, 3], (function () { $s = Keeper::size(['memory' => 2048, 'backups' => 1], ['memory' => '8192', 'backups' => '3', 'disk' => 'abc']); return [$s['memory'], $s['backups']]; })()); foreach ([['egg' => 6], ['egg' => 'x']] as $i => $props) { $w = ''; try { Keeper::what(['eggs' => $i ? [] : ['5']], $props, $buy($p)); } catch (Exception $e) { $w = $e->getMessage(); } has('a game that is not sold', 'not offered', $w); }

    // ---- Making, and a panel that is silent
    $s = $buy($p, ['server_name' => 'World']); $far->trouble = 'off'; $l = $go($s); is('waits', [Link::MAKING, 1, null], [$l->state, $l->tries, $l->note]); is('later', true, $l->next_at->isFuture()); for ($i = 0; $i < 5; $i++) { Carbon::setTestNow(now()->addMinutes(11)); Keeper::sweep(); } is('says so', [Link::MAKING, 'silent'], [$l->refresh()->state, $l->note]); has('the customer reads', 'longer than usual', (function () use ($s, $anna) { Auth::login($anna); return Livewire::test(Panel::class, ['service' => $s])->html(); })());
    $far->trouble = 'late'; Carbon::setTestNow(now()->addMinutes(11)); Keeper::sweep(); is('made there, not heard here', [Link::MAKING, 1], [$l->refresh()->state, count(array_filter($far->servers))]); $far->trouble = ''; Carbon::setTestNow(now()->addMinutes(11)); Keeper::sweep(); is('still one', [Link::READY, 1, null], [$l->refresh()->state, count(array_filter($far->servers)), $l->note]);
    $q = $far->said['make']; is('what was ordered', [$s->id, 'World', 5, 2048, $anna->email, true, 'owner'], [$q['service'], $q['name'], $q['egg'], $q['size']['memory'], $q['person']['email'], $q['person']['sure'], $q['values']['SECRET']]); is('told what is paid', $s->id, $far->said['paid']['all'][0]['service']);
    $far->servers[$s->id]['state'] = 'ready'; Carbon::setTestNow(now()->addMinutes(1)); Keeper::sweep(); is('letter once', ['ready', true], [$l->refresh()->told, $l->settled]); $far->servers[$s->id]['state'] = 'failed'; Keeper::look($l->line(), collect([$l])); is('installation failed', 'install', $l->refresh()->note); $far->servers[$s->id]['state'] = 'ready'; Keeper::look($l->line(), collect([$l])); is('and well again', null, $l->refresh()->note);
    $two = $buy($p); $two->update(['quantity' => 2]); $w = ''; try { ExtensionHelper::createServer($two); } catch (Exception $e) { $w = $e->getMessage(); } has('two at once', 'One service', $w);
    foreach (['no_room' => Link::MAKING, 'node' => Link::MAKING, 'values' => Link::STUCK, 'egg' => Link::STUCK] as $why => $state) { $far->no = ['make' => $why]; $x = $go($buy($p)); is("no: $why", [$state, $why, $state === Link::MAKING], [$x->state, $x->note, $x->next_at !== null]); } $far->no = []; Keeper::again($x); is('again', Link::READY, $x->refresh()->state);

    // ---- Money
    $far->trouble = 'off'; ExtensionHelper::suspendServer($s); Keeper::step($l->refresh()); is('panel off: written down', [true, false, 'ready'], [$l->refresh()->held, $l->held_there, $far->servers[$s->id]['state']]); $far->trouble = ''; Carbon::setTestNow(now()->addMinutes(11)); Keeper::sweep(); is('done later', [true, 'paused'], [$l->refresh()->held_there, $far->servers[$s->id]['state']]);
    $far->servers[$s->id]['state'] = 'ready'; Keeper::look($l->line(), collect([$l->refresh()])); Keeper::sweep(); is('opened there although not paid', 'paused', $far->servers[$s->id]['state']);
    ExtensionHelper::unsuspendServer($s); $far->no = ['resume' => 'held']; Keeper::step($l->refresh()); is('an administrator paused it', [Link::READY, 'held', null], [$l->refresh()->state, $l->note, $l->next_at]); $far->no = []; $far->servers[$s->id]['state'] = 'ready'; Keeper::look($l->line(), collect([$l])); is('open again', null, $l->refresh()->note);
    $i = Invoice::create(['user_id' => $anna->id, 'currency_code' => $currency, 'status' => 'pending', 'due_at' => now()->addDays(3)]); InvoiceItem::create(['invoice_id' => $i->id, 'reference_id' => $s->id, 'reference_type' => Service::class, 'description' => 'x', 'price' => 9, 'quantity' => 1]); $paid = Keeper::paid($l->refresh()->load('service')); is('paid', [$s->id, 'active', $i->id, null, $s->expires_at->timestamp], [$paid['service'], $paid['state'], $paid['bill'], $paid['ends'], $paid['until']]); has('price', '9', $paid['price']);
    $l->update(['paid_at' => now()]); $s->fresh()->update(['expires_at' => now()->addMonths(2)]); is('a change is told', null, $l->refresh()->paid_at); $l->update(['paid_at' => now()]); $i->fresh()->update(['status' => 'paid']); is('a payment is told', null, $l->refresh()->paid_at); Keeper::sweep(); is('sent', null, collect($far->said['paid']['all'])->firstWhere('service', $s->id)['bill']);
    $p->settings()->where('key', 'memory')->update(['value' => 4096]); ExtensionHelper::upgradeServer($s->fresh()); Keeper::step($l->refresh()); is('bigger', [4096, true], [$far->servers[$s->id]['size']['memory'], $l->refresh()->sized]); $bob = $person(); $s->fresh()->update(['user_id' => $bob->id]); Keeper::step($l->refresh()); is('given away', $bob->id, $far->said['give']['person']['id']); $s->fresh()->update(['user_id' => $anna->id]); Keeper::step($l->refresh()); is('and back', $anna->id, $l->refresh()->owner);

    // ---- The page
    Auth::login($anna); $page = fn () => Livewire::test(Panel::class, ['service' => $s->fresh()]); $html = $page()->html(); has('address', '203.0.113.5:25565', $html); has('runs', 'Running', $html); has('no question', 'One sign-in', $html, false); $far->door = 'join'; Cache::flush(); has('question', 'One sign-in', $page()->html());
    $html = $page()->set('console', true)->html(); has('console', 'hello &lt;b&gt;you', $html); $page()->set('line', '  op Anna ')->call('send')->assertSet('line', ''); is('command', 'op Anna', $far->said['command']['line']); $n = count($far->log); $page()->set('line', "a\nb")->call('send'); is('two lines', false, in_array('command', array_slice($far->log, $n), true)); foreach (['start', 'stop', 'restart', 'kill'] as $one) { $page()->call('press', $one); is($one, $one, $far->said['power']['what']); } $n = count(array_keys($far->log, 'power')); $page()->call('press', 'reinstall'); is('no other', $n, count(array_keys($far->log, 'power'))); for ($k = 0; $k < 12; $k++) { $page()->call('press', 'start'); } is('not without end', 10, count(array_keys($far->log, 'power')));
    $row->settings()->create(['key' => 'console', 'value' => '0']); Cache::flush(); has('no console', 'aria-expanded', $page()->html(), false); $denied = false; try { $page()->set('line', 'x')->call('send')->assertStatus(403); $denied = true; } catch (Throwable) {} is('no command either', true, $denied); $row->settings()->where('key', 'console')->delete();
    Auth::login($bob); $denied = false; try { $page()->assertStatus(404); $denied = true; } catch (Throwable) {} is('not for others', true, $denied); Auth::login($anna); $l->update(['held' => true]); $denied = false; $was = count(array_keys($far->log, 'power')); try { $page()->call('press', 'stop')->assertStatus(403); $denied = true; } catch (Throwable) {} is('not while paused', [true, $was], [$denied, count(array_keys($far->log, 'power'))]); $l->update(['held' => false]);
    foreach (['ar', 'de', 'es', 'fr', 'ru', 'zh'] as $one) { app()->setLocale($one); has("words $one", 'bxbridge::', $page()->html(), false); } app()->setLocale('en');

    // ---- The end
    ExtensionHelper::terminateServer($s); $l->refresh(); is('waits', [Link::ENDING, 'ending', now()->addDays(7)->timestamp], [$l->state, $l->told, $l->ends_at->timestamp]); Keeper::step($l); is('paused, not deleted', ['paused', false], [$far->servers[$s->id]['state'], in_array('end', $far->log, true)]); is('the panel knows', $l->refresh()->ends_at->timestamp, Keeper::paid($l->load('service'))['ends']); ExtensionHelper::terminateServer($s); is('twice is once', now()->addDays(7)->timestamp, $l->refresh()->ends_at->timestamp);
    Carbon::setTestNow(now()->addDays(3)); ExtensionHelper::createServer($s); Keeper::step($l->refresh()); is('back in time', [Link::READY, 'ready'], [$l->refresh()->state, $far->servers[$s->id]['state']]); ExtensionHelper::terminateServer($s); Carbon::setTestNow(now()->addDays(8)); Keeper::sweep(); is('active again by hand: not deleted', [Link::STUCK, 'active', false], [$l->refresh()->state, $l->note, in_array('end', $far->log, true)]); Keeper::finish($l); $s->fresh()->update(['status' => 'cancelled']); $far->trouble = 'off'; Carbon::setTestNow(now()->addDays(8)); Keeper::sweep(); is('silent: still there', Link::ENDING, $l->refresh()->state); $far->trouble = ''; Carbon::setTestNow(now()->addMinutes(11)); Keeper::sweep(); is('deleted', [Link::ENDED, 'gone'], [$l->refresh()->state, $far->servers[$s->id]['state']]);
    unset($far->servers[$s->id]); $s->fresh()->update(['status' => 'active']); $l = $go($s->fresh()); is('anew, and said so', [Link::READY, true], [$l->state, $far->said['make']['again']]); $far->servers[$s->id]['state'] = 'gone'; Keeper::look($l->line(), collect([$l])); is('deleted there', [Link::GONE, 'gone'], [$l->refresh()->state, $l->note]); $far->servers[$s->id] = null; Keeper::again($l); is('a new one', Link::READY, $l->refresh()->state); $far->servers[$s->id]['state'] = 'moved'; Keeper::look($l->line(), collect([$l])); is('somebody else’s now', [Link::GONE, 'moved'], [$l->refresh()->state, $l->note]);
    $never = $buy($p); $far->trouble = 'off'; $x = $go($never); $far->trouble = ''; $far->no = ['end' => 'unknown']; ExtensionHelper::terminateServer($never); Keeper::step($x->refresh()); is('never made', Link::ENDED, $x->refresh()->state); $far->no = [];

    // ---- What the panel says
    $tell = function (string $word, array $d, ?string $secret = null, ?string $once = null, int $off = 0) use ($far) { $body = json_encode($d); $t = (string) (time() + $off); $once ??= bin2hex(random_bytes(16)); $r = Request::create("/bridge/shop/$word", 'POST', content: $body); foreach (['Time' => $t, 'Once' => $once, 'Sign' => Far::sign($secret ?? $far->secret, 'POST', "/$word", $t, $once, $body)] as $k => $v) { $r->headers->set("X-Bridge-$k", $v); } try { return (new Door)->shop($r, $word); } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { return $e->getStatusCode(); } };
    $w = $tell('hello', [], once: str_repeat('ab', 16)); is('signed', [true, true], [$w->getData(true)['ok'], hash_equals(Far::sign($far->secret, 'ANSWER', str_repeat('ab', 16), $w->getContent()), $w->headers->get('X-Bridge-Answer'))]); is('twice, old, wrong', [403, 403, 403], [$tell('hello', [], once: str_repeat('ab', 16)), $tell('hello', [], off: -301), $tell('hello', [], str_repeat('z', 64))]);
    $in = fn (User $u, string $path = '/dashboard') => $tell('enter', ['person' => $u->id, 'path' => $path])->getData(true)['url']; has('way in', '/bridge/in?k=', $in($anna, '/services/'.$s->id)); $boss = $person(Team::first()->id); $safe = $person(); $safe->forceFill(['tfa_secret' => 'x'])->saveQuietly(); is('not for the team, a second factor, nobody', [false, false, false], array_map(fn ($u) => str_contains($in($u), 'k='), [$boss, $safe, tap(new User, fn ($u) => $u->id = 999999999)])); is('only our pages', url('/dashboard'), $in($boss, '//evil.example')); $row->settings()->create(['key' => 'signin', 'value' => '0']); is('switched off', false, str_contains($in($anna), 'k=')); $row->settings()->where('key', 'signin')->delete();
    $far->servers[$s->id] = ['state' => 'ready', 'name' => 'World']; $l->update(['state' => Link::READY, 'there' => ['name' => 'World']]); $tell('told', ['service' => $s->id, 'what' => 'gone']); $end(); is('a word alone is not believed', Link::READY, $l->refresh()->state);

    // ---- Moving in
    $old = $server('Old', ['host' => 'x', 'api_key' => 'y'], 'Pterodactyl'); $op = $product($old, ['egg_id' => '5', 'node' => '1', 'location_ids' => ['1'], 'memory' => 1024, 'disk' => 2048, 'cpu' => 50, 'additional_allocations' => 2, 'cpu_pinning' => '0,1']); [$a, $b, $c1, $d1] = [$buy($op), $buy($op, [], $bob, 'suspended'), $buy($op), $buy($op, [], null, 'cancelled')]; $stray = fn (Service $o, string $mail, bool $off = false) => ['id' => $o->id + 1000, 'short' => 'x', 'name' => "Old $o->id", 'external' => (string) $o->id, 'email' => $mail, 'egg' => 5, 'memory' => 1024, 'disk' => 2048, 'cpu' => 50, 'paused' => $off]; $far->strays = [$stray($a, strtoupper($anna->email)), $stray($b, $bob->email, true), $stray($c1, 'other@example.com'), ['external' => null] + $stray($a, 'x')];
    $all = config('settings'); config(['settings' => null]); $no = null; try { Line::of($row)->ask('hello'); } catch (Silent $e) { $no = $e->getMessage(); } config(['settings' => $all]); is('without its settings the shop says nothing', 'The settings of the shop are not there.', $no);
    $is = Mover::look($op, Line::of($row)); is('found', [[$a->id, $b->id], [$c1->id]], [$is['fits']->pluck('service.id')->all(), $is['misses']->pluck('id')->all()]); is('left', ['CPU pinning'], Mover::left($op)); is('moved', 2, Mover::move($op, $row)); $op = $op->fresh(); $now = ExtensionHelper::settingsToArray($op->settings); is('product', [$row->id, ['5'], ['1'], '5'], [$op->server_id, (array) $now['eggs'], (array) $now['locations'], (string) $now['egg_id']]); is('both here', [[Link::READY, false, false], [Link::READY, true, true], null], [array_values(Link::of($a)->only(['state', 'held', 'held_there'])), array_values(Link::of($b)->only(['state', 'held', 'held_there'])), Link::of($c1)]); is('goes on here', 2, ExtensionHelper::unsuspendServer($b->fresh()) ? 2 : 0); Keeper::step(Link::of($b)); is('opened', 'ready', $far->servers[$b->id]['state']);

    // ---- The design
    $theme = Extension::where('extension', 'Roost')->first() ?? tap(new Extension, fn ($e) => $e->forceFill(['name' => 'Roost', 'extension' => 'Roost', 'type' => 'other', 'enabled' => true])->save()); $theme->forceFill(['enabled' => true])->saveQuietly(); $theme->settings()->where('key', 'panel')->delete(); $far->extra['look'] = 'roost1.abc'; Keeper::greet(Line::of($row->fresh())); is('joined', [true, 'roost1.abc'], [$far->said['hello']['look'], $theme->settings()->where('key', 'panel')->first()?->value]); $far->extra['look'] = 'roost1.new'; Keeper::greet(Line::of($row->fresh())); is('an own code stays', [false, 'roost1.abc'], [$far->said['hello']['look'], $theme->settings()->where('key', 'panel')->first()?->value]);

    // ---- The admin area
    $role = Team::create(['name' => 'r'.Str::random(5), 'permissions' => ['admin.services.viewAny', 'admin.services.update', 'admin.products.update']]); $read = Team::create(['name' => 'r'.Str::random(5), 'permissions' => ['admin.services.viewAny']]); Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin')); Auth::login($person($role->id)); $list = fn () => Livewire::test(LinkResource\Pages\ListLinks::class); $l->update(['state' => Link::STUCK, 'was' => Link::READY, 'note' => 'values', 'said' => 'because']); $html = $list()->assertCanSeeTableRecords([$l])->html(); has('says why', 'does not accept a value', $html); $list()->callTableAction('again', $l); is('again', Link::READY, $l->refresh()->state); $list()->callTableAction('look', $l); $list()->searchTable('World')->assertCanSeeTableRecords([$l]); $list()->searchTable('nothing like it')->assertCanNotSeeTableRecords([$l]);
    ExtensionHelper::terminateServer($s); $list()->callTableAction('spare', $l->refresh()); is('kept', Link::READY, $l->refresh()->state); ExtensionHelper::terminateServer($s); $s->fresh()->update(['status' => 'cancelled']); $list()->callTableAction('now', $l->refresh()); is('at once', Link::ENDED, $l->refresh()->state);
    $op->update(['server_id' => $old->id]); is('page', true, MoveIn::canAccess()); Livewire::test(MoveIn::class)->assertCanSeeTableRecords([$op])->mountAction(Filament\Actions\Testing\TestAction::make('move')->table($op)); $says = new ReflectionMethod(MoveIn::class, 'says'); has('says what was found', 'Not found, or in an account', $says->invoke(null, $op, $row->id)[2]); $far->trouble = 'off'; has('says that nobody answers', 'does not answer', $says->invoke(null, $op, $row->id)[2]); $far->trouble = ''; Auth::login($person($read->id)); is('reader', [true, false, false], [auth()->user()->can('viewAny', Link::class), auth()->user()->can('update', $l), MoveIn::canAccess()]);
} catch (Throwable $e) {
    $bad++; echo 'BROKE  '.$e::class.': '.Str::limit($e->getMessage(), 600).' at '.$e->getFile().':'.$e->getLine()."\n".Str::limit($e->getTraceAsString(), 1500)."\n";
} finally {
    while (DB::transactionLevel()) DB::rollBack();
}
echo "$good right, $bad wrong\n"; exit($bad ? 1 : 0);
