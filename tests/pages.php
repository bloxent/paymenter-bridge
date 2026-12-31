<?php
// tests/pages.php <service>: every button of the pages of a server, against a real panel. Only for test systems. What it makes on the server it takes away again; the shop's side is rolled back.
chdir('/app');
require '/app/vendor/autoload.php';
require '/tmp/bx-assert.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Helpers\ExtensionHelper;
use App\Models\{Role, Service, User};
use Illuminate\Support\Facades\{Auth, Cache, DB, Mail, Queue};
use Illuminate\Support\{Arr, Str};
use Livewire\Livewire;
use Paymenter\Extensions\Servers\BloxentBridge\{Keeper, Line, Refused, Silent};
use Paymenter\Extensions\Servers\BloxentBridge\Livewire\{Backups, Databases, Files, Helpers, Panel, Schedules, Settings};
use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;

$good = $bad = 0;
function is(string $what, mixed $want, mixed $got): void
{
    global $good, $bad;
    if ($want === $got) { $good++; return; }
    $bad++; echo "WRONG  $what: wanted ".json_encode($want, 256).', got '.Str::limit(json_encode($got, 256), 500)."\n";
}
function has(string $what, string $needle, string $in, bool $yes = true): void { is($what, $yes, str_contains($in, $needle)); }
function code(Closure $do): int { try { $is = $do(); return (int) (fn () => $this->lastState->getResponse()->getStatusCode())->call($is); } catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { return $e->getStatusCode(); } catch (Illuminate\Auth\Access\AuthorizationException) { return 403; } }
$wait = function (Closure $until, int $most = 60): bool { for ($i = 0; $i < $most * 2; $i++) { if ($until()) { return true; } usleep(500000); } return false; };

DB::beginTransaction(); $left = [];
try {
    Mail::fake(); Queue::fake(); Cache::setDefaultDriver('array');
    $calm = function () use ($app) { $app->instance(Illuminate\Cache\RateLimiter::class, new Illuminate\Cache\RateLimiter(Cache::driver('array'))); Cache::driver('array')->flush(); Illuminate\Support\Facades\Facade::clearResolvedInstance(Illuminate\Cache\RateLimiter::class); };
    $calm();
    $app->instance(Illuminate\Foundation\Vite::class, new class { public function __invoke() { return new Illuminate\Support\HtmlString(''); } public function __call($name, $with) { return ''; } });
    $s = Service::findOrFail((int) $argv[1]); $l = Link::of($s); $line = $l->line(); $n = $l->number; $me = $s->user; Auth::login($me);
    $ask = fn (string $what, array $with = [], ?User $who = null) => $line->ask('desk', ['service' => $n, 'what' => $what, 'with' => $with, 'person' => Line::person($who ?? $me)], 30);
    Keeper::look($line, collect([$l])); $l->refresh();
    is('the panel tells the limits', ['databases', 'backups'], array_keys($l->there['most'] ?? []));
    $tabs = fn () => array_column(ExtensionHelper::getActions($s->fresh()), 'name');
    is('all pages', ['server', 'files', 'databases', 'backups', 'schedules', 'helpers', 'settings'], $tabs());
    $on = function (string $page) use ($s, $calm) { $calm(); return Livewire::test($page, ['service' => $s->fresh()]); };

    // ---- Files
    foreach (['bx-test', 'bx-test.txt', 'bx-moved.txt'] as $one) { try { $ask('delete', ['root' => '/', 'files' => [$one]]); } catch (Refused) {} }
    $f = $on(Files::class)->call('want', 'folder')->set('name', 'bx-test')->call('named')->assertHasNoErrors(); is('a folder', true, collect($f->get('all'))->contains(fn ($o) => $o['name'] === 'bx-test' && ! $o['file']));
    is('folders first', true, $f->get('all')[0]['file'] === false);
    $f->call('go', '/bx-test'); is('empty', [], $f->get('all')); has('says so', e(__('bxbridge::t.folder_empty')), $f->html());
    $f->call('want', 'new')->set('name', 'a/b')->call('named')->assertHasErrors('name'); $f->set('name', '..')->call('named')->assertHasErrors('name'); $f->set('name', ' ')->call('named')->assertHasErrors('name');
    $odd = "ä 100%20 'x' <b>.txt"; $f->set('name', $odd)->call('named')->assertHasNoErrors(); is('a new file opens', "/bx-test/$odd", $f->get('file'));
    $text = "Größe: 5\n\tمرحبا <script>alert(1)</script>\n\n"; $f->set('text', $text)->call('save'); is('written as it is', $text, base64_decode($ask('read', ['file' => "/bx-test/$odd"])['text'])); is('no newer', false, $f->get('newer'));
    has('nothing runs in the page', '<script>alert(1)', $f->html(), false);
    $f->set('text', 'mine')->tap(fn () => $ask('write', ['file' => "/bx-test/$odd", 'text' => base64_encode('theirs')]))->call('save'); is('a newer one is not lost', [true, 'theirs'], [$f->get('newer'), base64_decode($ask('read', ['file' => "/bx-test/$odd"])['text'])]);
    has('and asked', e(__('bxbridge::t.newer')), $f->html()); $f->call('edit', $odd); is('take the newer one', ['theirs', false], [$f->get('text'), $f->get('newer')]);
    $f->set('text', 'mine')->tap(fn () => $ask('write', ['file' => "/bx-test/$odd", 'text' => base64_encode('theirs 2')]))->call('save')->call('save', true); is('or keep mine', 'mine', base64_decode($ask('read', ['file' => "/bx-test/$odd"])['text'])); $f->call('leave'); is('left', null, $f->get('file'));
    $ask('write', ['file' => '/bx-test/win.cfg', 'text' => base64_encode("a=1\r\nb=2\r\n")]); $f->call('again')->call('edit', 'win.cfg'); is('Windows lines are shown plainly', "a=1\nb=2\n", $f->get('text')); $f->set('text', "a=3\nb=2\n")->call('save')->call('leave'); is('and stay', "a=3\r\nb=2\r\n", base64_decode($ask('read', ['file' => '/bx-test/win.cfg'])['text']));
    $ask('write', ['file' => '/bx-test/raw.txt', 'text' => base64_encode("\x00\xff\xfe")]); $f->call('again')->call('edit', 'raw.txt'); is('not text is not opened', null, $f->get('file'));
    $f->call('copy', 'win.cfg'); is('a copy', 4, count($f->get('all')));
    $f->call('want', 'name', 'win.cfg')->set('name', 'raw.txt')->call('named')->assertHasErrors('name'); $f->set('name', 'linux.cfg')->call('named')->assertHasNoErrors(); is('renamed', true, collect($f->get('all'))->contains('name', 'linux.cfg'));
    $f->set('picked', ['linux.cfg', 'raw.txt', '../../etc'])->call('pack'); $pack = collect($f->get('all'))->first(fn ($o) => Files::packed($o)); is('packed', true, $pack !== null);
    $f->set('picked', ['linux.cfg', 'raw.txt'])->call('remove'); is('chosen ones deleted', [false, []], [collect($f->get('all'))->contains('name', 'linux.cfg'), $f->get('picked')]); $f->call('unpack', $pack['name']); is('unpacked', true, collect($f->get('all'))->contains('name', 'linux.cfg'));
    $f->set('find', 'LINUX'); has('found', 'linux.cfg', $f->html()); has('others not', 'raw.txt', $f->html(), false); $f->set('find', 'nothing here'); has('nothing found', e(__('bxbridge::t.find_none')), $f->html()); $f->set('find', '');
    $f->call('take', 'linux.cfg')->assertRedirectContains('/download/file?token='); is('a folder has no download', 404, code(fn () => $on(Files::class)->call('take', 'bx-test')));
    $url = $on(Files::class)->call('go', '/bx-test'); $url = $url->instance()->bring(); is('where to send', 1, preg_match('~/upload/file\?token=.+&directory=%2Fbx-test$~', (string) $url));
    $f->call('arrived', ['linux.cfg' => 10])->assertDispatched('notify', fn ($name, $with) => $with[0]['type'] === 'success'); $f->call('arrived', ['linux.cfg' => 11])->assertDispatched('notify', fn ($name, $with) => $with[0]['type'] === 'error');
    is('out of the server', 404, code(fn () => $on(Files::class)->call('go', '/../../etc'))); is('no such file', 404, code(fn () => $on(Files::class)->call('edit', 'nothing.txt'))); is('the panel stays inside too', true, (function () use ($ask) { try { $ask('read', ['file' => '/../../../../etc/passwd']); return false; } catch (Refused) { return true; } })());
    $f->call('way'); is('sftp', true, str_ends_with((string) $f->get('sftp')['user'], '.'.$l->there['short'])); $f->call('go', '/')->call('remove', 'bx-test'); is('folder deleted', false, collect($f->get('all'))->contains('name', 'bx-test'));

    // ---- Databases
    foreach ($ask('databases')['data']['data'] as $one) { str_contains($one['attributes']['name'], 'bxtest') && $ask('database_end', ['id' => $one['attributes']['id']]); }
    $d = $on(Databases::class)->set('makes', true)->set('name', 'a b')->call('make')->assertHasErrors('name')->set('name', 'bxtest')->call('make')->assertHasNoErrors(); $one = fn () => collect($ask('databases', ['include' => 'password'])['data']['data'])->pluck('attributes')->first(fn ($o) => str_ends_with($o['name'], 'bxtest'));
    is('a database', true, $one() !== null); $id = (string) $one()['id']; $word = $one()['relationships']['password']['attributes']['password']; has('shown', $one()['name'], $d->html()); has('without its password', e($word), $d->html(), false); has('not in the state either', $word, json_encode($d->snapshot), false);
    $d->call('show', $id); has('password when asked', e($word), $d->html()); $d->call('renew', $id); is('a new password', true, $one()['relationships']['password']['attributes']['password'] !== $word); $d->call('show', $id); has('hidden again', e($one()['relationships']['password']['attributes']['password']), $d->html(), false);
    $d->call('remove', $id); is('database gone', null, $one()); is('no path as a key', 404, code(fn () => $on(Databases::class)->call('remove', '../users')));

    // ---- Backups
    $find = fn (string $name) => collect($ask('backups', ['per_page' => 50])['data']['data'])->pluck('attributes')->firstWhere('name', $name);
    $b = $on(Backups::class)->set('name', 'bx test')->call('make')->assertHasNoErrors(); $one = $find('bx test'); is('a backup', true, $one !== null); $id = $one['uuid']; is('is made', true, $wait(fn () => ($find('bx test')['completed_at'] ?? null) !== null)); is('and good', true, $find('bx test')['is_successful']);
    $ask('write', ['file' => '/bx-test.txt', 'text' => base64_encode('later')]); $b = $on(Backups::class)->call('keep', $id); is('kept', true, $find('bx test')['is_locked']); has('cannot be deleted then', "remove('$id')", $b->html(), false); $b->call('keep', $id); $b->call('take', $id)->assertRedirectContains('token=');
    $b->call('choose', $id); has('asks first', e(__('bxbridge::t.restore_help')), $b->html()); $b->set('empty', true)->call('restore'); is('closed', '', $b->get('back')); is('put back', true, $wait(function () use ($line, $n) { return $line->ask('look', ['services' => [$n]])['servers'][$n]['state'] === 'ready'; }));
    is('newer files are gone', false, collect($ask('files', ['directory' => '/'])['data']['data'])->pluck('attributes.name')->contains('bx-test.txt')); $on(Backups::class)->call('remove', $id); is('backup deleted', null, $find('bx test'));

    // ---- Schedules
    foreach ($ask('schedules')['data']['data'] as $one) { str_starts_with($one['attributes']['name'], 'bx ') && $ask('schedule_end', ['id' => $one['attributes']['id']]); }
    $p = $on(Schedules::class)->call('want')->call('save')->assertHasErrors('name'); $p->set('name', 'bx night')->set('when', 'week')->set('day', '5')->set('time', '03:30')->set('does', 'command')->call('save')->assertHasErrors('line'); $p->set('line', 'say <b>hi</b>')->call('save')->assertHasNoErrors();
    $one = fn (string $name = 'bx night') => collect($p->get('all'))->firstWhere('name', $name); is('made', [['30', '3', '*', '*', '5'], true, 'command', 'say <b>hi</b>'], [$one()['cron'], $one()['on'], $one()['tasks'][0]['action'], $one()['tasks'][0]['payload']]); $id = $one()['id']; has('told as people say it', '03:30', $p->html());
    $p->call('more', $id)->set('does', 'backup')->set('wait', '901')->call('add')->assertHasErrors('wait')->set('wait', '60')->call('add')->assertHasNoErrors(); is('two steps', [['command', 0], ['backup', 60]], array_map(fn ($t) => [$t['action'], $t['wait']], $one()['tasks'])); $p->call('drop', $id, $one()['tasks'][0]['id']); is('one step', 1, count($one()['tasks']));
    $p->call('turn', $id); is('off', false, $one()['on']); $p->call('turn', $id); $p->call('want', $id); is('filled in', ['bx night', 'week', '5', '03:30'], [$p->get('name'), $p->get('when'), $p->get('day'), $p->get('time')]); $p->set('when', 'own')->set('own', 'rubbish')->call('save')->assertHasErrors('own')->set('own', '*/7 1-5 * * 1,3')->call('save')->assertHasNoErrors(); is('own times', [['*/7', '1-5', '*', '*', '1,3'], true, 1], [$one()['cron'], $one()['on'], count($one()['tasks'])]);
    foreach ([[['0', '4', '*', '*', '*'], 'day'], [['15', '*', '*', '*', '*'], 'hour'], [['*/10', '*', '*', '*', '*'], 'minutes'], [['*/7', '*', '*', '*', '*'], 'own'], [['0', '4', '1', '*', '*'], 'own'], [['0', '4', '*', '*', '7'], 'week'], [['0', '4', '*', '*', '1,2'], 'own']] as [$cron, $want]) { is('reads '.implode(' ', $cron), $want, Schedules::told($cron)[0]); }
    is('Sunday is 0 and 7', '0', Schedules::told(['0', '4', '*', '*', '7'])[1]['day']); $p->call('remove', $id); is('schedule gone', null, $one()); is('not one of another server', 404, code(fn () => $on(Schedules::class)->call('remove', 999999)));

    // Without the console in the shop there are no commands from it, by no way.
    $set = $s->product->server->settings(); $set->updateOrCreate(['key' => 'console'], ['value' => '0']);
    $p = $on(Schedules::class)->call('want'); has('no command to choose', 'value="command"', $p->html(), false); $p->set('name', 'bx night')->set('does', 'command')->set('line', 'op me')->call('save')->assertHasErrors('does'); is('nothing made', null, collect($p->get('all'))->firstWhere('name', 'bx night'));
    $id = (int) $ask('schedule_make', ['name' => 'bx old', 'is_active' => true, 'minute' => '0', 'hour' => '4', 'day_of_month' => '*', 'month' => '*', 'day_of_week' => '*', 'only_when_online' => true])['data']['attributes']['id']; $ask('task_make', ['id' => $id, 'action' => 'command', 'payload' => 'op me', 'time_offset' => 0]);
    is('an old one is not run', 403, code(fn () => $on(Schedules::class)->call('run', $id))); is('nor changed', 403, code(fn () => $on(Schedules::class)->call('want', $id)->set('time', '05:00')->call('save'))); $p = $on(Schedules::class)->call('turn', $id); is('but turned off', false, $p->get('all')[$id]['on']); is('and not on again', 403, code(fn () => $on(Schedules::class)->call('turn', $id)));
    $p = $on(Schedules::class)->call('more', $id)->set('does', 'command')->set('line', 'op me')->call('add')->assertHasErrors('does'); $on(Schedules::class)->call('remove', $id); $s->product->server->settings()->where('key', 'console')->delete();

    // ---- Helpers
    $mail = 'bx.'.strtolower(Str::random(8)).'@example.com'; $h = $on(Helpers::class)->call('want')->set('email', 'x')->call('save')->assertHasErrors('email')->set('email', $mail)->set('may', [])->call('save')->assertHasErrors('may')->set('may', ['everything'])->call('save')->assertHasErrors()->call('ready', 'run')->call('save')->assertHasNoErrors();
    $one = fn () => collect($h->get('all'))->firstWhere('email', $mail); $may = function () use ($one) { $m = array_values(array_diff($one()['may'], ['websocket.connect'])); sort($m); return $m; }; is('may run it', ['control.console', 'control.restart', 'control.start', 'control.stop'], $may()); $id = $one()['id']; $left[] = $id;
    $ask('helper_change', ['id' => $id, 'permissions' => ['control.console', 'file.read', 'allocation.read']]); $h->call('again'); is('in part', 'some', Helpers::has($one()['may'], 'files')); $h->call('want', $id); is('shown', ['console', 'files'], $h->get('may')); $h->set('may', ['console', 'files', 'backups'])->call('save')->assertHasNoErrors();
    is('single rights stay, also those we do not show', ['allocation.read', 'backup.create', 'backup.delete', 'backup.download', 'backup.read', 'backup.restore', 'control.console', 'file.read'], $may()); $h->call('remove', $id); is('helper gone', null, $one()); $left = [];

    // ---- Settings
    $g = $on(Settings::class); $was = $g->get('name'); $g->set('name', "Moon & <i>Sun</i>")->call('rename')->assertHasNoErrors(); is('renamed in the panel', 'Moon & <i>Sun</i>', $line->ask('look', ['services' => [$n]])['servers'][$n]['name']); is('and here at once', 'Moon & <i>Sun</i>', $l->refresh()->name()); $g->set('name', '')->call('rename')->assertHasErrors('name')->set('name', $was)->call('rename');
    is('kinds', [['switch', ['0', '1']], ['list', ['a', 'b c']], ['text', []]], [Settings::kind('required|boolean'), Settings::kind('required|string|in:a,b c'), Settings::kind('nullable|string|max:20')]);
    $vars = collect($g->get('all'))->keyBy('key'); if ($vars->has('MAX_PLAYERS')) {
        $g->set('values.MAX_PLAYERS', '33')->call('put', 'MAX_PLAYERS'); $real = fn () => collect($ask('startup')['data']['data'])->pluck('attributes')->firstWhere('env_variable', 'MAX_PLAYERS')['server_value']; is('a value', '33', (string) $real()); $g->set('values.MAX_PLAYERS', '5000')->call('put', 'MAX_PLAYERS')->assertDispatched('notify', fn ($name, $with) => $with[0]['type'] === 'error'); is('the rules of the game hold', '33', (string) $real()); $g->set('values.MAX_PLAYERS', $vars['MAX_PLAYERS']['is'])->call('put', 'MAX_PLAYERS');
        is('a fixed one', 403, code(fn () => $on(Settings::class)->set('values.HEAP', '9G')->call('put', 'HEAP'))); $names = array_keys($g->get('images')); $old = $g->get('image'); $g->set('image', $names[1]); is('other image', $g->get('images')[$names[1]], $ask('whole')['data']['attributes']['docker_image']); $g->set('image', $old); $g->set('image', '/bin/evil'); is('only one of the list', $old, $g->get('image'));
    }

    // ---- Who may, and when
    $other = User::withoutEvents(fn () => User::create(['first_name' => 'Bob', 'last_name' => 'Berg', 'email' => 'bob.'.Str::random(6).'@example.com', 'password' => 'x'])); Auth::login($other);
    foreach ([Files::class, Databases::class, Backups::class, Schedules::class, Helpers::class, Settings::class] as $page) { is('a stranger: '.class_basename($page), 404, code(fn () => $on($page))); }
    $role = Role::create(['name' => 'Reader', 'permissions' => ['admin.services.view']]); $other->forceFill(['role_id' => $role->id])->saveQuietly(); Auth::login($other->fresh()); is('who may only see services does not see files', 404, code(fn () => $on(Files::class))); is('nor passwords', 404, code(fn () => $on(Databases::class)));
    is('name of the account only for its owner', null, $ask('sftp', [], $other)['user']);
    Auth::login($me); $open = $on(Files::class); $s->withoutEvents(fn () => $s->update(['status' => 'suspended'])); is('no pages while paused', ['server'], $tabs()); is('an open page stops too', 403, code(fn () => $open->call('go', '/'))); $s->withoutEvents(fn () => $s->update(['status' => 'active']));
    $there = $l->there; $l->update(['there' => Arr::except($there, 'most')]); is('an older Bridge in the panel', ['server'], $tabs()); $l->update(['there' => ['most' => ['databases' => 0, 'backups' => 0]] + $there]); is('nothing to show without places', ['server', 'files', 'schedules', 'helpers', 'settings'], $tabs()); $l->update(['there' => $there]);
    $s->product->server->settings()->updateOrCreate(['key' => 'part_files'], ['value' => '0']); is('switched off by the owner of the shop', false, in_array('files', $tabs(), true)); is('really', 403, code(fn () => $on(Files::class))); $s->product->server->settings()->where('key', 'part_files')->delete();
    foreach (['../users' => [], 'read ' => [], 'schedule_end' => ['id' => '1/../../users'], 'nothing' => []] as $what => $with) { is("not asked: $what", true, (function () use ($ask, $what, $with) { try { $ask($what, $with); return false; } catch (Refused $e) { return $e->word === 'unknown'; } })()); }
    $calm(); $many = Livewire::test(Files::class, ['service' => $s->fresh()]); for ($i = 0; $i < 125; $i++) { Illuminate\Support\Facades\RateLimiter::hit('bxbridge:'.$me->id.":{$l->id}:reads", 60); } $many->call('again')->assertDispatched('notify', fn ($name, $with) => $with[0]['type'] === 'error');

    // ---- Seven languages, and a panel that says nothing
    foreach (['ar', 'de', 'es', 'fr', 'ru', 'zh', 'en'] as $lang) { app()->setLocale($lang); foreach ([Files::class, Databases::class, Backups::class, Schedules::class, Helpers::class, Settings::class] as $page) { has("$lang ".class_basename($page), 'bxbridge::', $on($page)->html(), false); } }
    Illuminate\Support\Facades\Http::fake(fn () => throw new Illuminate\Http\Client\ConnectionException('off'));
    foreach ([Files::class, Databases::class, Backups::class, Schedules::class, Helpers::class, Settings::class] as $page) { has('silent: '.class_basename($page), e(__('bxbridge::t.silent_page')), $on($page)->html()); }
} catch (Throwable $e) {
    $bad++; echo 'BROKE  '.$e::class.': '.Str::limit($e->getMessage(), 600).' at '.$e->getFile().':'.$e->getLine()."\n".Str::limit($e->getTraceAsString(), 1800)."\n";
} finally {
    foreach ($left as $id) { rescue(fn () => $ask('helper_end', ['id' => $id]), null, false); }
    while (DB::transactionLevel()) DB::rollBack();
}
echo "$good right, $bad wrong\n"; exit($bad ? 1 : 0);
