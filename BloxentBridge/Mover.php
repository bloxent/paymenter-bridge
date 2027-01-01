<?php

namespace Paymenter\Extensions\Servers\BloxentBridge;

use App\Helpers\ExtensionHelper;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;

/**
 * Takes over what was sold with the link that Paymenter brings along, and what came with Move from an older shop. Nothing on a server changes, and the old settings stay beside the new
 * ones: to go back, choose the old server for the product again.
 */
final class Mover
{
    /** What the old link could do and this one does not. */
    private const array LEFT = ['cpu_pinning' => 'CPU pinning', 'dedicated_ip' => 'dedicated IP', 'port_array' => 'port array', 'port_range' => 'port range'];

    /** @return array{fits: Collection<int, array{service: Service, there: array<string, mixed>}>, guess: Collection<int, array{service: Service, there: array<string, mixed>}>, misses: Collection<int, Service>} */
    public static function look(Product $product, Line $line): array
    {
        $there = collect();
        for ($after = 0, $i = 0; $i < 200; $i++) {
            $some = $line->ask('strays', ['after' => $after], 30)['servers'];
            $there = $there->concat($some);
            if (count($some) < 500) {
                break;
            }
            $after = end($some)['id'];
        }
        $by = $there->filter(fn (array $one): bool => filled($one['external']))->keyBy(fn (array $one): string => (string) $one['external']);
        $mail = fn (mixed $one): string => mb_strtolower(trim((string) $one));
        $loose = $there->filter(fn (array $one): bool => blank($one['external']) && filled($one['email']))->groupBy(fn (array $one): string => $mail($one['email']));
        [$fits, $guess, $misses] = [collect(), collect(), collect()];
        $services = self::open($product)->with('user')->get();
        $old = self::numbers($services->pluck('id')->all());
        $many = $services->countBy('user_id');
        foreach ($services as $one) {
            // What came from an older shop stands in the panel under its old number, never under the new one.
            $is = collect($old[$one->id] ?? [(string) $one->id])->map(fn (string $number): ?array => $by->get($number))->first(fn (?array $is): bool => $is !== null && $one->user && $mail($is['email']) === $mail($one->user->email));
            // The number alone is not enough: the server must belong to an account with the address of the customer.
            if ($is) {
                $fits->push(['service' => $one, 'there' => $is]);
            // By the address alone only for people who proved that it is theirs, or who came along from the older shop.
            } elseif ($one->user && (isset($old[$one->id]) || $one->user->hasVerifiedEmail()) && $many[$one->user_id] === 1 && count($its = $loose->get($mail($one->user->email), [])) === 1) {
                $guess->push(['service' => $one, 'there' => $its[0]]);
            } else {
                $misses->push($one);
            }
        }

        return ['fits' => $fits, 'guess' => $guess, 'misses' => $misses];
    }

    /** Services of a product that run and have no server of this panel yet. @return Builder<Service> */
    public static function open(Product $product): Builder
    {
        return Service::where('product_id', $product->id)->whereIn('status', [Service::STATUS_ACTIVE, Service::STATUS_SUSPENDED])->whereNotIn('id', Link::whereNotIn('state', [Link::ENDED, Link::GONE])->select('number'));
    }

    /** The numbers that services had in the shop they came from with Move. @param list<int> $services @return array<int, list<string>> */
    private static function numbers(array $services): array
    {
        $out = [];
        if (Schema::hasTable('ext_bxmove_links')) {
            foreach (array_chunk($services, 500) as $some) {
                foreach (DB::table('ext_bxmove_links')->where('kind', 'services')->where('made', true)->whereIn('new', array_map(strval(...), $some))->get(['old', 'new']) as $one) {
                    $out[(int) $one->new][] = (string) $one->old;
                }
            }
        }

        return $out;
    }

    /** @return list<string> settings of the old link that have no place here */
    public static function left(Product $product): array
    {
        $old = ExtensionHelper::settingsToArray($product->settings);

        return array_values(array_filter(self::LEFT, fn (string $key): bool => filter_var($old[$key] ?? null) && ! in_array($old[$key], ['0', '[]', 'false'], true), ARRAY_FILTER_USE_KEY));
    }

    public static function move(Product $product, Server $to, bool $guess = false): int
    {
        $line = Line::of($to);
        $old = ExtensionHelper::settingsToArray($product->settings);
        $list = fn (mixed $one): array => array_values(array_map(strval(...), array_filter(is_string($one) && str_starts_with($one, '[') ? (array) json_decode($one, true) : (array) $one, fn ($id): bool => is_numeric($id))));
        $new = ['eggs' => $list($old['egg_id'] ?? null), 'nodes' => $list($old['node'] ?? null), 'locations' => $list($old['location_ids'] ?? null), 'ports' => (string) (int) ($old['additional_allocations'] ?? 0), 'start' => filter_var($old['start_on_completion'] ?? true, FILTER_VALIDATE_BOOLEAN) ? '1' : '0'];
        $found = self::look($product, $line);
        $take = $guess ? $found['fits']->concat($found['guess']) : $found['fits'];
        $here = $product->server_id === $to->id;
        if (! $here && ! $new['eggs']) {
            // A product that came from an older shop knows nothing about the panel: its servers tell.
            $new['eggs'] = $list($take->pluck('there.egg')->unique()->values()->all()) ?: throw new Refused('egg', 'The product has no egg, and none of its servers was found.');
            foreach (['memory', 'disk', 'cpu'] as $one) {
                $new += is_numeric($old[$one] ?? null) ? [] : [$one => (string) $take->countBy("there.$one")->sortDesc()->keys()->first()];
            }
        }
        $done = 0;
        foreach ($take as ['service' => $service, 'there' => $is]) {
            $held = $service->status === Service::STATUS_SUSPENDED;
            $server = $line->ask('adopt', ['service' => $service->id, 'server' => $is['id'], 'paused' => $held, 'person' => Line::person($service->user)])['server'];
            $size = Keeper::size($old + ['memory' => $is['memory'], 'disk' => $is['disk'], 'cpu' => $is['cpu']], ExtensionHelper::getServiceProperties($service));
            Link::updateOrCreate(['number' => $service->id], ['service_id' => $service->id, 'server_id' => $to->id, 'state' => Link::READY, 'was' => null, 'what' => ['egg' => $is['egg'], 'name' => $is['name'], 'ports' => [], 'values' => [], 'size' => $size, 'start' => true, 'nodes' => array_map(intval(...), $new['nodes']), 'locations' => array_map(intval(...), $new['locations'])], 'there' => $server,
                'held' => $held, 'held_there' => $held && $is['paused'], 'sized' => true, 'owner' => $service->user_id, 'settled' => true, 'note' => null, 'said' => null, 'tries' => 0, 'told' => 'ready', 'next_at' => $held && ! $is['paused'] ? now() : null, 'ends_at' => null, 'seen_at' => null, 'paid_at' => null]);
            $done++;
        }
        foreach ($here ? [] : $new as $key => $value) {
            $product->settings()->updateOrCreate(['key' => $key], ['value' => is_array($value) ? json_encode($value) : $value, 'type' => is_array($value) ? 'array' : 'string']);
        }
        $product->update(['server_id' => $to->id]);

        return $done;
    }
}
