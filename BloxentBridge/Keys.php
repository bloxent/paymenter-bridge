<?php

namespace Paymenter\Extensions\Servers\BloxentBridge;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * A panel without our half in it: Pterodactyl 1 and Pelican. It is asked over the two interfaces every panel has, with two keys of an
 * administrator, and answers the same words as Bridge in the panel does. What belongs to whom is written down here in the shop.
 */
final class Keys
{
    private const string TABLE = 'ext_bxbridge_keys';

    /** The biggest text that is opened in the shop. */
    private const int TEXT = 1_048_576;

    /** What the pages of a server may ask. Nothing else gets through. */
    private const array WAYS = [
        'files' => ['GET', 'files/list', ['directory']], 'read' => ['GET', 'files/contents', ['file']], 'write' => ['POST', 'files/write', ['file']], 'folder' => ['POST', 'files/create-folder', ['root', 'name']],
        'rename' => ['PUT', 'files/rename', ['root', 'files']], 'copy' => ['POST', 'files/copy', ['location']], 'delete' => ['POST', 'files/delete', ['root', 'files']], 'pack' => ['POST', 'files/compress', ['root', 'files']],
        'unpack' => ['POST', 'files/decompress', ['root', 'file']], 'fetch' => ['GET', 'files/download', ['file']], 'bring' => ['GET', 'files/upload', []],
        'databases' => ['GET', 'databases', ['include']], 'database_make' => ['POST', 'databases', ['database', 'remote']], 'database_word' => ['POST', 'databases/{id}/rotate-password', []], 'database_end' => ['DELETE', 'databases/{id}', []],
        'backups' => ['GET', 'backups', ['page', 'per_page']], 'backup_make' => ['POST', 'backups', ['name', 'ignored', 'is_locked']], 'backup_lock' => ['POST', 'backups/{id}/lock', []], 'backup_back' => ['POST', 'backups/{id}/restore', ['truncate']],
        'backup_fetch' => ['GET', 'backups/{id}/download', []], 'backup_end' => ['DELETE', 'backups/{id}', []],
        'schedules' => ['GET', 'schedules', []], 'schedule_make' => ['POST', 'schedules', ['name', 'is_active', 'minute', 'hour', 'day_of_month', 'month', 'day_of_week', 'only_when_online']],
        'schedule_change' => ['POST', 'schedules/{id}', ['name', 'is_active', 'minute', 'hour', 'day_of_month', 'month', 'day_of_week', 'only_when_online']], 'schedule_run' => ['POST', 'schedules/{id}/execute', []], 'schedule_end' => ['DELETE', 'schedules/{id}', []],
        'task_make' => ['POST', 'schedules/{id}/tasks', ['action', 'payload', 'time_offset', 'continue_on_failure']], 'task_end' => ['DELETE', 'schedules/{id}/tasks/{task}', []],
        'helpers' => ['GET', 'users', []], 'helper_make' => ['POST', 'users', ['email', 'permissions']], 'helper_change' => ['POST', 'users/{id}', ['permissions']], 'helper_end' => ['DELETE', 'users/{id}', []],
        'whole' => ['GET', '', []], 'image' => ['PUT', 'settings/docker-image', ['docker_image']], 'startup' => ['GET', 'startup', []], 'startup_set' => ['PUT', 'startup/variable', ['key', 'value']],
        'name' => ['POST', 'settings/rename', ['name', 'description']], 'again' => ['POST', 'settings/reinstall', []],
    ];

    public function __construct(private readonly string $url, private readonly string $app, private readonly string $client, private readonly ?int $line) {}

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function ask(string $word, array $data, int $seconds): array
    {
        return match ($word) {
            'hello' => $this->hello(),
            'choices' => $this->choices(),
            'room' => ['room' => $this->room($data)],
            'make' => $this->make($data),
            'look' => ['servers' => $this->look($data['services'])],
            'live' => $this->live($data),
            'power' => $this->power($data['service'], $data['what']),
            'command' => $this->command($data['service'], $data['line']),
            'desk' => $this->desk($data, $seconds),
            'pause' => $this->pause($data['service']),
            'resume' => $this->resume($data['service']),
            'size' => $this->size($data['service'], $data['size']),
            'give' => $this->give($data['service'], $data['person']),
            'end' => $this->end($data['service']),
            'enter' => $this->enter($data['service'] ?? null),
            'strays' => $this->strays((int) ($data['after'] ?? 0)),
            'adopt' => $this->adopt($data),
            // Such a panel has no place to show until when something is paid.
            'paid' => [],
            default => throw new Refused('unknown'),
        };
    }

    // The two interfaces

    private function send(bool $admin, string $method, string $path, array $data = [], ?string $text = null, int $seconds = 20): Response
    {
        $http = Http::connectTimeout(5)->timeout($seconds)->withoutRedirecting()->acceptJson()->withToken($admin ? $this->app : $this->client)->withUserAgent('Bridge');
        $url = $this->url.($admin ? '/api/application/' : '/api/client/').$path;
        if ($method === 'GET' || $text !== null) {
            $data === [] || $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($data);
        }
        $http = match (true) {
            $text !== null => $http->withBody($text, 'text/plain'), $method === 'GET' => $http, default => $http->withBody((string) json_encode($data === [] ? (object) [] : $data, JSON_UNESCAPED_SLASHES), 'application/json')
        };
        try {
            $answer = $http->send($method, $url);
        } catch (Throwable $e) {
            throw new Silent('The panel does not answer.', previous: $e);
        }
        if ($answer->status() === 401 || ($admin && $answer->status() === 403)) {
            throw new Silent($admin ? 'The panel does not accept the application key, or the key lacks a right.' : 'The panel does not accept the key of the administrator account.');
        }
        if ($answer->redirect() || ($answer->successful() && $answer->status() !== 204 && ! str_contains((string) $answer->header('Content-Type'), 'json') && ! str_contains((string) $answer->header('Content-Type'), 'text/plain'))) {
            throw new Silent("This is not the address of a panel ({$answer->status()}).");
        }
        if ($answer->status() === 429) {
            throw new Silent('The panel was asked too often.');
        }

        return $answer;
    }

    private static function said(Response $answer): string
    {
        $one = $answer->json('errors.0') ?? [];

        return mb_substr((string) ($one['detail'] ?? ''), 0, 400);
    }

    /** One question to the interface of administrators. @return array<string, mixed> */
    private function admin(string $method, string $path, array $data = [], int $seconds = 20): array
    {
        $answer = $this->send(true, $method, $path, $data, seconds: $seconds);
        if (! $answer->successful()) {
            $code = (string) $answer->json('errors.0.code');
            throw new Refused(match (true) {
                $answer->status() === 404 => 'gone',
                $answer->status() === 422 => 'values',
                $answer->status() === 409 => 'busy',
                str_contains($code, 'NoViableAllocation') => 'no_port',
                str_contains($code, 'NoViableNode') => 'no_room',
                str_contains($code, 'DaemonConnection') || in_array($answer->status(), [502, 503, 504], true) => 'node',
                default => 'panel',
            }, self::said($answer));
        }

        return (array) $answer->json();
    }

    /** All pages of a list. @return list<array<string, mixed>> */
    private function all(string $path, array $with = []): array
    {
        $out = [];
        for ($page = 1; $page <= 200; $page++) {
            $said = $this->admin('GET', $path, $with + ['per_page' => 100, 'page' => $page]);
            foreach ($said['data'] ?? [] as $one) {
                $out[] = self::flat($one);
            }
            if ($page >= (int) ($said['meta']['pagination']['total_pages'] ?? 1)) {
                break;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> the values of one thing, and under its name what was asked for with it */
    private static function flat(array $one): array
    {
        $is = (array) ($one['attributes'] ?? []);
        foreach ((array) ($is['relationships'] ?? []) as $name => $more) {
            $is['with'][$name] = isset($more['data']) ? array_map(self::flat(...), $more['data']) : (isset($more['attributes']) ? self::flat($more) : null);
        }

        return $is;
    }

    private function remember(string $what, int $seconds, callable $do): mixed
    {
        return Cache::remember('bxbridge-keys:'.hash('sha256', $this->url.$this->app.$what), $seconds, $do);
    }

    // What the shop wants to know before it sells

    /** @return array<string, mixed> */
    private function hello(): array
    {
        $this->admin('GET', 'nodes', ['per_page' => 1]);
        $me = $this->send(false, 'GET', 'account');
        if (! $me->successful() || ! ($me->json('attributes.admin') ?? true)) {
            throw new Silent('The key for the pages of customers has to come from the account of an administrator.');
        }

        return ['look' => null, 'name' => '', 'url' => $this->url];
    }

    /** Pelican has eggs without nests. */
    private function pelican(): bool
    {
        return (bool) $this->remember('kind', 86400, fn (): int => $this->send(true, 'GET', 'nests', ['per_page' => 1])->status() === 404 ? 1 : 0);
    }

    /** @return list<array<string, mixed>> */
    private function eggs(): array
    {
        if ($this->pelican()) {
            return $this->all('eggs', ['include' => 'variables']);
        }

        return array_merge(...array_map(fn (array $nest): array => self::only($this->admin('GET', "nests/{$nest['id']}/eggs", ['include' => 'variables'])), $this->all('nests')) ?: [[]]);
    }

    /** @return list<array<string, mixed>> */
    private static function only(array $said): array
    {
        return array_map(self::flat(...), $said['data'] ?? []);
    }

    /** @return array<string, mixed> */
    private function choices(): array
    {
        $places = $this->send(true, 'GET', 'locations', ['per_page' => 1])->status() === 404 ? [] : $this->all('locations');
        $eggs = array_map(fn (array $egg): array => ['id' => (int) $egg['id'], 'name' => (string) $egg['name'], 'images' => (array) ($egg['docker_images'] ?? array_filter([$egg['docker_image'] ?? null])), 'startup' => (string) (is_array($egg['startup'] ?? null) ? reset($egg['startup']) : ($egg['startup'] ?? (is_array($egg['startup_commands'] ?? null) ? reset($egg['startup_commands']) : ''))),
            'values' => array_map(fn (array $one): array => ['key' => (string) $one['env_variable'], 'name' => (string) $one['name'], 'about' => (string) ($one['description'] ?? ''), 'start' => (string) ($one['default_value'] ?? ''), 'rules' => is_array($one['rules'] ?? '') ? implode('|', $one['rules']) : (string) ($one['rules'] ?? ''), 'open' => (bool) ($one['user_editable'] ?? false)], $egg['with']['variables'] ?? [])], $this->eggs());
        usort($eggs, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return ['eggs' => $eggs,
            'nodes' => array_map(fn (array $one): array => ['id' => (int) $one['id'], 'name' => (string) $one['name'], 'location' => (int) ($one['location_id'] ?? 0), 'public' => (bool) ($one['public'] ?? true)], $this->all('nodes')),
            'locations' => array_map(fn (array $one): array => ['id' => (int) $one['id'], 'name' => (string) (($one['long'] ?? '') ?: $one['short'])], $places)];
    }

    /**
     * Where such a server fits, with the ports that are not in use, by address.
     *
     * @param  array<string, mixed>  $order
     * @return list<array{node: int, left: int, ports: array<string, list<array{id: int, port: int}>>}>
     */
    private function places(array $order): array
    {
        $size = $order['size'];
        $out = [];
        $nodes = $this->all('nodes');
        $used = $this->used($nodes);
        foreach ($nodes as $node) {
            $id = (int) $node['id'];
            $chosen = ($order['nodes'] ?? []) !== [];
            if (($node['maintenance_mode'] ?? false) || ($chosen ? ! in_array($id, $order['nodes'], true) : ! ($node['public'] ?? true)) || (($order['locations'] ?? []) !== [] && ! in_array((int) ($node['location_id'] ?? 0), $order['locations'], true))) {
                continue;
            }
            $left = PHP_INT_MAX;
            foreach (['memory', 'disk'] as $what) {
                $over = (int) ($node[$what.'_overallocate'] ?? 0);
                // Pelican counts a node without a size as one without a limit, and so do both with -1 on top.
                if ($size[$what] > 0 && $over >= 0 && (int) $node[$what] > 0) {
                    $left = min($left, max(0, intdiv((int) floor($node[$what] * (1 + $over / 100)) - ($used[$id][$what] ?? 0), $size[$what])));
                }
            }
            $ports = [];
            if ($left > 0) {
                foreach ($this->all("nodes/$id/allocations") as $one) {
                    ($one['assigned'] ?? true) || $ports[(string) $one['ip']][] = ['id' => (int) $one['id'], 'port' => (int) $one['port']];
                }
            }
            $left > 0 && $out[] = ['node' => $id, 'left' => $left, 'ports' => $ports];
        }

        return $out;
    }

    /** What the servers of each node were given. @param list<array<string, mixed>> $nodes @return array<int, array{memory: int, disk: int}> */
    private function used(array $nodes): array
    {
        if ($nodes === [] || isset($nodes[0]['allocated_resources'])) {
            return array_map(fn (array $one): array => ['memory' => (int) $one['memory'], 'disk' => (int) $one['disk']], array_column($nodes, 'allocated_resources', 'id'));
        }
        $used = [];
        foreach ($this->all('servers') as $one) {
            foreach (['memory', 'disk'] as $what) {
                $used[(int) $one['node']][$what] = ($used[(int) $one['node']][$what] ?? 0) + (int) $one['limits'][$what];
            }
        }

        return $used;
    }

    /** @param array<string, mixed> $order */
    private function room(array $order): int
    {
        $need = 1 + count($order['ports'] ?? []);

        return min(10_000, array_sum(array_map(fn (array $one): int => min($one['left'], array_sum(array_map(fn (array $ports): int => intdiv(count($ports), $need), $one['ports']))), $this->places($order))));
    }

    // Make and change

    /** @param array<string, mixed> $order @return array<string, mixed> */
    private function make(array $order): array
    {
        self::sized($order['size']);

        return $this->lock('make', function () use ($order): array {
            $row = $this->find($order['service']);
            if ($row && $row->server) {
                $there = $this->server($row);
                if ($there) {
                    return ['server' => $this->told($row, $there)];
                }
                ($order['again'] ?? false) || throw new Refused('gone');
            }
            $name = $this->mark($order['service']);
            // Made before, but the answer got lost: it carries the number of the service.
            $server = $this->outside($name);
            if ($server === null) {
                $owner = $this->owner($order['person']);
                $server = $this->build($order, $owner, $name);
            }
            DB::table(self::TABLE)->updateOrInsert(['number' => $order['service']], ['line' => $this->line, 'server' => $server['id'], 'owner' => $server['user'], 'short' => $server['identifier'], 'ours' => false, 'updated_at' => now(), 'created_at' => now()]);

            return ['server' => $this->told($this->find($order['service']), $server)];
        });
    }

    /** Two shops, or a copy of this one, must not take the servers of each other for their own. */
    private function mark(int $service): string
    {
        return 'shop-'.substr(hash('sha256', (string) config('app.key')), 0, 8)."-$service";
    }

    /** @return array<string, mixed>|null */
    private function outside(string $name): ?array
    {
        $answer = $this->send(true, 'GET', 'servers/external/'.rawurlencode($name), ['include' => 'allocations']);
        if ($answer->status() === 404) {
            return null;
        }
        $answer->successful() || throw new Refused('panel', self::said($answer));

        return self::flat((array) $answer->json());
    }

    /** @param array<string, mixed> $order @return array<string, mixed> */
    private function build(array $order, int $owner, string $name): array
    {
        $egg = collect($this->choices()['eggs'])->firstWhere('id', $order['egg']) ?? throw new Refused('egg');
        $images = array_values($egg['images']);
        $image = in_array($order['image'] ?? null, $images, true) ? $order['image'] : ($images[0] ?? throw new Refused('egg'));
        $values = array_column($egg['values'], 'start', 'key');
        $values = array_map(strval(...), array_replace($values, array_intersect_key($order['values'] ?? [], $values)));
        $more = array_values(array_intersect($order['ports'] ?? [], array_keys($values)));
        $places = $this->places($order) ?: throw new Refused('no_room');
        $fits = [];
        foreach ($places as $one) {
            foreach ($one['ports'] as $ports) {
                count($ports) > count($more) && $fits[] = $ports;
            }
        }
        // All ports of a server stand on one address, beside each other when they can.
        $ports = $fits === [] ? throw new Refused('no_port') : $fits[array_rand($fits)];
        usort($ports, fn (array $a, array $b): int => $a['port'] <=> $b['port']);
        foreach ($more as $at => $key) {
            $values[$key] = (string) $ports[$at + 1]['port'];
        }
        $size = $order['size'];

        return self::flat($this->admin('POST', 'servers?include=allocations', ['name' => $order['name'], 'user' => $owner, 'egg' => $egg['id'], 'docker_image' => $image, 'startup' => $egg['startup'], 'environment' => (object) $values, 'external_id' => $name,
            'limits' => self::limits($size), 'feature_limits' => self::features($size, count($more)), 'allocation' => ['default' => $ports[0]['id'], 'additional' => array_column(array_slice($ports, 1, count($more)), 'id')], 'start_on_completion' => (bool) ($order['start'] ?? true)], 60));
    }

    /** @param array<string, int> $size */
    private static function sized(array $size): void
    {
        foreach ($size as $what => $one) {
            is_int($one) && $one >= ($what === 'swap' ? -1 : ($what === 'io' ? 10 : 0)) || throw new Refused('values', "The size \"$what\" is not right.");
        }
    }

    /** @return array<string, int|null> */
    private static function limits(array $size): array
    {
        return ['memory' => $size['memory'], 'swap' => $size['swap'] ?? 0, 'disk' => $size['disk'], 'io' => $size['io'] ?? 500, 'cpu' => $size['cpu']];
    }

    /** @return array<string, int> */
    private static function features(array $size, int $more): array
    {
        return ['databases' => $size['databases'] ?? 0, 'allocations' => ($size['ports'] ?? 0) + $more, 'backups' => $size['backups'] ?? 0];
    }

    /**
     * Whom a new server belongs to. Somebody the panel does not know gets an account, and the panel writes them a letter to choose a password.
     *
     * @param  array<string, mixed>  $person
     */
    private function owner(array $person): int
    {
        if ($is = $this->byEmail($person['email'])) {
            return $is;
        }
        $wish = trim(substr((string) preg_replace('/[^a-z0-9_.-]+/', '', strtolower(Str::ascii((string) strstr($person['email'], '@', true)))), 0, 40), '._-');
        $wish = strlen($wish) < 3 ? 'player' : $wish;
        $called = fn (?string $name, string $else): string => trim((string) $name) === '' ? $else : mb_substr(trim((string) $name), 0, 190);
        for ($try = 1; ; $try++) {
            $name = $try === 1 ? $wish : $wish.random_int(1000, 999999);
            try {
                return (int) self::flat($this->admin('POST', 'users', ['email' => $person['email'], 'username' => $name, 'first_name' => $called($person['first'] ?? null, $name), 'last_name' => $called($person['last'] ?? null, '-')]))['id'];
            } catch (Refused $no) {
                if ($no->word !== 'values') {
                    throw $no;
                }
                // Somebody has the name, or took the address in this moment.
                if ($is = $this->byEmail($person['email'])) {
                    return $is;
                }
                $try < 4 || throw new Refused('person', $no->getMessage());
            }
        }
    }

    private function byEmail(string $email): ?int
    {
        foreach (self::only($this->admin('GET', 'users', ['filter' => ['email' => $email], 'per_page' => 50])) as $one) {
            // The panel finds parts of addresses too.
            if (mb_strtolower((string) $one['email']) === mb_strtolower($email)) {
                return (int) $one['id'];
            }
        }

        return null;
    }

    private function find(int $service): ?object
    {
        return DB::table(self::TABLE)->where('number', $service)->where('line', $this->line)->first();
    }

    private function row(int $service): object
    {
        return $this->find($service) ?? throw new Refused('unknown');
    }

    /** @return array<string, mixed>|null */
    private function server(object $row): ?array
    {
        $answer = $this->send(true, 'GET', "servers/$row->server", ['include' => 'allocations']);
        if ($answer->status() === 404) {
            return null;
        }
        $answer->successful() || throw new Refused('panel', self::said($answer));

        return self::flat((array) $answer->json());
    }

    /** Its server, when it is there and still belongs to whom it was made for. @return array{object, array<string, mixed>} */
    private function mine(int $service): array
    {
        $row = $this->row($service);
        $server = $this->server($row) ?? throw new Refused('gone');
        (int) $server['user'] === (int) $row->owner || throw new Refused('moved');

        return [$row, $server];
    }

    /** @return array{object, array<string, mixed>} */
    private function settled(int $service): array
    {
        [$row, $server] = $this->mine($service);
        in_array(self::state($server), ['installing', 'restoring'], true) && throw new Refused('busy');

        return [$row, $server];
    }

    private static function state(array $server): string
    {
        return match (true) {
            ($server['suspended'] ?? false) || ($server['status'] ?? null) === 'suspended' => 'paused',
            in_array($server['status'] ?? null, ['install_failed', 'reinstall_failed'], true) => 'failed',
            ($server['status'] ?? null) === 'restoring_backup' => 'restoring',
            ($server['status'] ?? null) === 'installing' || ! ($server['container']['installed'] ?? true) => 'installing',
            default => 'ready',
        };
    }

    /** @param array<string, mixed> $server @return array<string, mixed> */
    private function told(object $row, array $server): array
    {
        if ((int) $server['user'] !== (int) $row->owner) {
            return ['state' => 'moved'];
        }
        $state = self::state($server);
        $at = collect($server['with']['allocations'] ?? [])->firstWhere('id', $server['allocation']);
        $node = $this->remember("node-{$server['node']}", 300, fn (): array => self::flat($this->admin('GET', "nodes/{$server['node']}")));
        $host = $at === null ? '' : (string) (($at['alias'] ?? $at['ip_alias'] ?? '') ?: $at['ip']);
        in_array($host, ['0.0.0.0', '::'], true) && $host = (string) ($node['fqdn'] ?? '');

        return [
            'state' => $state === 'paused' && ! $row->ours ? 'held' : $state, 'id' => (int) $server['id'], 'short' => (string) $server['identifier'], 'name' => (string) $server['name'], 'egg' => (int) $server['egg'],
            'address' => $at === null ? null : (str_contains($host, ':') ? "[$host]" : $host).':'.$at['port'],
            'size' => ['memory' => (int) $server['limits']['memory'], 'disk' => (int) $server['limits']['disk'], 'cpu' => (int) $server['limits']['cpu']], 'work' => (bool) ($node['maintenance_mode'] ?? false), 'node' => (string) ($node['name'] ?? ''),
            'most' => ['databases' => (int) ($server['feature_limits']['databases'] ?? 0), 'backups' => (int) ($server['feature_limits']['backups'] ?? 0)], 'zone' => null,
        ];
    }

    /** Many at once, for the clock of the shop. @param list<int> $services @return array<int, array<string, mixed>> */
    private function look(array $services): array
    {
        $rows = DB::table(self::TABLE)->where('line', $this->line)->whereIn('number', $services)->get()->keyBy('number');
        // A few are asked one by one, many come quicker as the whole list.
        $list = count($services) > 8 ? collect($this->all('servers', ['include' => 'allocations']))->keyBy('id') : null;
        $out = [];
        foreach ($services as $one) {
            $row = $rows[$one] ?? null;
            $server = $row === null ? null : ($list === null ? $this->server($row) : ($list[$row->server] ?? null));
            $out[$one] = match (true) {
                $row === null => ['state' => 'unknown'], $server === null => ['state' => 'gone'], default => $this->told($row, $server)
            };
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function pause(int $service): array
    {
        return $this->lock("service-$service", function () use ($service): array {
            [$row, $server] = $this->settled($service);
            if (self::state($server) !== 'paused') {
                // First written down: whoever is cut off in between still knows who it was.
                DB::table(self::TABLE)->where('number', $row->number)->update(['ours' => true]);
                $this->admin('POST', "servers/$row->server/suspend");
            }

            return [];
        });
    }

    /** An administrator who paused it had a reason of their own: money does not open it. @return array<string, mixed> */
    private function resume(int $service): array
    {
        return $this->lock("service-$service", function () use ($service): array {
            [$row, $server] = $this->settled($service);
            if (self::state($server) === 'paused') {
                $row->ours || throw new Refused('held');
                $this->admin('POST', "servers/$row->server/unsuspend");
            }
            DB::table(self::TABLE)->where('number', $row->number)->update(['ours' => false]);

            return [];
        });
    }

    /** @param array<string, int> $size @return array<string, mixed> */
    private function size(int $service, array $size): array
    {
        self::sized($size);

        return $this->lock('make', function () use ($service, $size): array {
            [$row, $server] = $this->settled($service);
            $node = self::flat($this->admin('GET', "nodes/{$server['node']}"));
            $used = $this->used([$node])[(int) $node['id']] ?? [];
            foreach (['memory', 'disk'] as $what) {
                $over = (int) ($node[$what.'_overallocate'] ?? 0);
                if ($size[$what] > $server['limits'][$what] && $over >= 0 && (int) $node[$what] > 0 && ($used[$what] ?? 0) - $server['limits'][$what] + $size[$what] > $node[$what] * (1 + $over / 100)) {
                    throw new Refused('no_room');
                }
            }
            // Ports it has already are not taken away.
            $more = max(0, count($server['with']['allocations'] ?? []) - 1 - ($size['ports'] ?? 0));
            $limits = self::limits($size);
            // Both forms are known: the old one beside it is what panels before 1.11 read.
            $this->admin('PATCH', "servers/$row->server/build", ['allocation' => $server['allocation'], 'limits' => $limits, 'feature_limits' => self::features($size, $more)] + $limits, 60);

            return [];
        });
    }

    /** @param array<string, mixed> $person @return array<string, mixed> */
    private function give(int $service, array $person): array
    {
        return $this->lock("service-$service", function () use ($service, $person): array {
            [$row, $server] = $this->settled($service);
            $owner = $this->owner($person);
            if ($owner !== (int) $row->owner) {
                $this->admin('PATCH', "servers/$row->server/details", ['name' => $server['name'], 'user' => $owner, 'external_id' => $server['external_id'], 'description' => (string) ($server['description'] ?? '')]);
                DB::table(self::TABLE)->where('number', $row->number)->update(['owner' => $owner]);
            }

            return [];
        });
    }

    /** Only the server that was made for this service, and only when it was not given to somebody else in the panel. @return array<string, mixed> */
    private function end(int $service): array
    {
        return $this->lock("service-$service", function () use ($service): array {
            $row = $this->row($service);
            if ($this->server($row) !== null) {
                [$row] = $this->mine($service);
                try {
                    $this->admin('DELETE', "servers/$row->server", seconds: 60);
                } catch (Refused $no) {
                    $no->word === 'gone' || throw $no;
                }
            }

            return [];
        });
    }

    private function lock(string $what, callable $do): mixed
    {
        $lock = Cache::lock("bxbridge-keys-$this->line-$what", 120);
        try {
            $lock->block(25);
        } catch (Throwable $e) {
            throw new Silent('Another step on this panel is still running.', previous: $e);
        }
        try {
            return $do();
        } finally {
            $lock->release();
        }
    }

    // Servers that are there already

    /** @return array<string, mixed> */
    private function strays(int $after): array
    {
        $taken = DB::table(self::TABLE)->where('line', $this->line)->pluck('server')->flip();

        return ['servers' => collect($this->all('servers', ['include' => 'user']))->where('id', '>', $after)->reject(fn (array $one): bool => isset($taken[$one['id']]))->sortBy('id')->take(500)->map(fn (array $one): array => [
            'id' => (int) $one['id'], 'short' => (string) $one['identifier'], 'name' => (string) $one['name'], 'external' => $one['external_id'] ?? null, 'email' => $one['with']['user']['email'] ?? null, 'egg' => (int) $one['egg'],
            'memory' => (int) $one['limits']['memory'], 'disk' => (int) $one['limits']['disk'], 'cpu' => (int) $one['limits']['cpu'], 'paused' => self::state($one) === 'paused'])->values()->all()];
    }

    /** The owner of the shop says that this server is the one of this service. Nothing on the server changes. @param array<string, mixed> $given @return array<string, mixed> */
    private function adopt(array $given): array
    {
        return $this->lock("service-{$given['service']}", function () use ($given): array {
            $server = self::flat($this->admin('GET', 'servers/'.(int) $given['server'], ['include' => 'allocations,user']));
            $row = $this->find($given['service']);
            if ($row && (int) $row->server === (int) $server['id']) {
                return ['server' => $this->told($row, $server)];
            }
            if ($row || DB::table(self::TABLE)->where('line', $this->line)->where('server', $server['id'])->exists()) {
                throw new Refused('taken');
            }
            // Of other people nothing is taken over by a number alone.
            if (mb_strtolower((string) ($server['with']['user']['email'] ?? '')) !== mb_strtolower($given['person']['email'])) {
                throw new Refused('moved');
            }
            DB::table(self::TABLE)->insert(['number' => $given['service'], 'line' => $this->line, 'server' => $server['id'], 'owner' => $server['user'], 'short' => $server['identifier'], 'ours' => $given['paused'] && self::state($server) === 'paused', 'created_at' => now(), 'updated_at' => now()]);

            return ['server' => $this->told($this->row($given['service']), $server)];
        });
    }

    // The pages of a server

    /** One that may be used now. @return array{object, array<string, mixed>} */
    private function awake(int $service): array
    {
        $row = $this->row($service);
        // Asked with every press: a few seconds may pass between what the panel says and what the shop believes.
        $told = $this->remember("awake-$service", 5, fn (): array => ($server = $this->server($row)) ? $this->told($row, $server) : ['state' => 'gone']);
        $told['state'] === 'moved' && throw new Refused('moved');
        $told['state'] === 'gone' && throw new Refused('gone');
        $told['state'] === 'ready' || throw new Refused('busy');

        return [$row, $told];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function live(array $data): array
    {
        $row = $this->row($data['service']);
        $server = $this->server($row);
        $told = $server ? $this->told($row, $server) : ['state' => 'gone'];
        $out = ['server' => $told, 'door' => 'plain'];
        if ($told['state'] !== 'ready' || $told['work']) {
            return $out;
        }
        $said = $this->send(false, 'GET', "servers/$row->short/resources", seconds: 6);
        if (! $said->successful()) {
            return $out + ['now' => null, 'lines' => []];
        }
        $use = (array) $said->json('attributes.resources');
        $now = ['state' => (string) ($said->json('attributes.current_state') ?? 'offline'), 'memory' => $use['memory_bytes'] ?? 0, 'cpu' => round((float) ($use['cpu_absolute'] ?? 0), 1), 'disk' => $use['disk_bytes'] ?? 0, 'uptime' => $use['uptime'] ?? 0];

        return $out + ['now' => $now, 'lines' => ($data['lines'] ?? false) && $now['state'] !== 'offline' ? $this->lines($row) : []];
    }

    /** The last lines of the console. They only come over the socket of the node. @return list<string> */
    private function lines(object $row): array
    {
        $way = $this->send(false, 'GET', "servers/$row->short/websocket", seconds: 5)->json('data');

        return is_string($way['socket'] ?? null) && is_string($way['token'] ?? null) ? rescue(fn (): array => Socket::lines($way['socket'], $way['token'], $this->url), [], false) : [];
    }

    /** @return array<string, mixed> */
    private function power(int $service, string $what): array
    {
        in_array($what, ['start', 'stop', 'restart', 'kill'], true) || throw new Refused('values');

        return $this->page($this->awake($service)[0], 'POST', 'power', ['signal' => $what]);
    }

    /** @return array<string, mixed> */
    private function command(int $service, string $line): array
    {
        $line === '' || mb_strlen($line) > 500 || preg_match('/[\r\n\0]/', $line) ? throw new Refused('values') : null;

        return $this->page($this->awake($service)[0], 'POST', 'command', ['command' => $line]);
    }

    /** @return array<string, mixed> */
    private function page(object $row, string $method, string $path, array $given = [], ?string $text = null, int $seconds = 20, bool $raw = false): array
    {
        $answer = $this->send(false, $method, "servers/$row->short".($path === '' ? '' : "/$path"), $given, $text, $seconds);
        if (! $answer->successful()) {
            $code = $answer->status();
            throw new Refused(match (true) {
                $code >= 500 => 'node', $code === 404 => 'away', $code === 409 => 'busy', default => 'no',
            }, $code < 500 ? self::said($answer) : '');
        }

        return $raw ? ['raw' => $answer->body()] : ['data' => (array) $answer->json()];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function desk(array $data, int $seconds): array
    {
        [$row] = $this->awake($data['service']);
        $with = $data['with'] ?? [];
        if ($data['what'] === 'sftp') {
            $server = $this->server($row) ?? throw new Refused('gone');
            $node = $this->remember("node-{$server['node']}", 300, fn (): array => self::flat($this->admin('GET', "nodes/{$server['node']}")));
            $user = self::flat($this->admin('GET', "users/{$server['user']}"));
            // The name of an account is only told to somebody who has its address, and has shown that it is theirs.
            $same = ($data['person']['sure'] ?? false) && mb_strtolower((string) $user['email']) === mb_strtolower((string) $data['person']['email']);

            return ['host' => (string) (($node['daemon_sftp_alias'] ?? '') ?: $node['fqdn']), 'port' => (int) $node['daemon_sftp'], 'most' => (int) $node['upload_size'], 'user' => $same ? "{$user['username']}.$row->short" : null];
        }
        [$method, $path, $takes] = self::WAYS[$data['what']] ?? throw new Refused('unknown');
        $path = (string) preg_replace_callback('/\{(\w+)\}/', function (array $is) use ($with): string {
            $id = $with[$is[1]] ?? null;

            return is_scalar($id) && preg_match('/^[A-Za-z0-9-]{1,64}$/D', (string) $id) === 1 ? (string) $id : throw new Refused('unknown');
        }, $path);
        $given = array_intersect_key($with, array_flip($takes));
        $text = null;
        if ($data['what'] === 'write') {
            $text = is_string($with['text'] ?? null) ? base64_decode($with['text'], true) : false;
            if ($text === false || strlen($text) > self::TEXT) {
                throw new Refused('big');
            }
        }
        if ($data['what'] === 'read') {
            try {
                $said = $this->page($row, $method, $path, $given, seconds: $seconds, raw: true)['raw'];
            } catch (Refused $no) {
                // Old machines answer for a missing file as if they were broken.
                $no->word === 'node' && ! $this->there($row, '/'.ltrim((string) ($given['file'] ?? ''), '/')) && throw new Refused('away');
                throw $no;
            }
            strlen($said) > self::TEXT && throw new Refused('big');

            return ['text' => base64_encode($said), 'plain' => mb_check_encoding($said, 'UTF-8') && ! str_contains($said, "\0")];
        }

        return $this->page($row, $method, $path, $given, $text, $seconds);
    }

    /** Is this file there? Only a machine that still answers for the whole server can say no. */
    private function there(object $row, string $file): bool
    {
        $names = fn (string $at): array => array_column(self::only($this->page($row, 'GET', 'files/list', ['directory' => $at])['data']), 'name');
        try {
            return in_array(basename($file), $names(dirname($file)), true);
        } catch (Refused) {
            $names('/');

            return false;
        }
    }

    /** A link into the panel. People sign in there themselves: such a panel has no door for the shop. @return array<string, mixed> */
    private function enter(?int $service): array
    {
        $row = $service ? $this->find($service) : null;

        return ['url' => $this->url.($row ? "/server/$row->short" : '/'), 'why' => null];
    }
}
