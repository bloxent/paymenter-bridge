<?php

namespace Paymenter\Extensions\Servers\BloxentBridge;

use App\Helpers\ExtensionHelper;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;

/**
 * Takes over what was sold with the link that Paymenter brings along. Nothing on a server changes, and the old settings stay beside the new
 * ones: to go back, choose the old server for the product again.
 */
final class Mover
{
    /** What the old link could do and this one does not. */
    private const array LEFT = ['cpu_pinning' => 'CPU pinning', 'dedicated_ip' => 'dedicated IP', 'port_array' => 'port array', 'port_range' => 'port range'];

    /** @return array{fits: Collection<int, array{service: Service, there: array<string, mixed>}>, misses: Collection<int, Service>} */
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
        $there = $there->keyBy(fn (array $one): string => (string) $one['external']);
        [$fits, $misses] = [collect(), collect()];
        $services = Service::where('product_id', $product->id)->whereIn('status', [Service::STATUS_ACTIVE, Service::STATUS_SUSPENDED])->whereNotIn('id', Link::whereNotIn('state', [Link::ENDED, Link::GONE])->select('number'))->with('user')->get();
        foreach ($services as $one) {
            $is = $there->get((string) $one->id);
            // The number alone is not enough: the server must belong to an account with the address of the customer.
            $is && $one->user && mb_strtolower((string) $is['email']) === mb_strtolower((string) $one->user->email) ? $fits->push(['service' => $one, 'there' => $is]) : $misses->push($one);
        }

        return ['fits' => $fits, 'misses' => $misses];
    }

    /** @return list<string> settings of the old link that have no place here */
    public static function left(Product $product): array
    {
        $old = ExtensionHelper::settingsToArray($product->settings);

        return array_values(array_filter(self::LEFT, fn (string $key): bool => filter_var($old[$key] ?? null) && ! in_array($old[$key], ['0', '[]', 'false'], true), ARRAY_FILTER_USE_KEY));
    }

    public static function move(Product $product, Server $to): int
    {
        $line = Line::of($to);
        $old = ExtensionHelper::settingsToArray($product->settings);
        $list = fn (mixed $one): array => array_values(array_map(strval(...), array_filter(is_string($one) && str_starts_with($one, '[') ? (array) json_decode($one, true) : (array) $one, fn ($id): bool => is_numeric($id))));
        $new = ['eggs' => $list($old['egg_id'] ?? null), 'nodes' => $list($old['node'] ?? null), 'locations' => $list($old['location_ids'] ?? null), 'ports' => (string) (int) ($old['additional_allocations'] ?? 0), 'start' => filter_var($old['start_on_completion'] ?? true, FILTER_VALIDATE_BOOLEAN) ? '1' : '0'];
        $new['eggs'] || throw new Refused('egg', 'The product has no egg.');
        $done = 0;
        foreach (self::look($product, $line)['fits'] as ['service' => $service, 'there' => $is]) {
            $held = $service->status === Service::STATUS_SUSPENDED;
            $server = $line->ask('adopt', ['service' => $service->id, 'server' => $is['id'], 'paused' => $held, 'person' => Line::person($service->user)])['server'];
            $size = Keeper::size($old, ExtensionHelper::getServiceProperties($service));
            Link::updateOrCreate(['number' => $service->id], ['service_id' => $service->id, 'server_id' => $to->id, 'state' => Link::READY, 'was' => null, 'what' => ['egg' => $is['egg'], 'name' => $is['name'], 'ports' => [], 'values' => [], 'size' => $size, 'start' => true, 'nodes' => array_map(intval(...), $new['nodes']), 'locations' => array_map(intval(...), $new['locations'])], 'there' => $server,
                'held' => $held, 'held_there' => $held && $is['paused'], 'sized' => true, 'owner' => $service->user_id, 'settled' => true, 'note' => null, 'said' => null, 'tries' => 0, 'told' => 'ready', 'next_at' => $held && ! $is['paused'] ? now() : null, 'ends_at' => null, 'seen_at' => null, 'paid_at' => null]);
            $done++;
        }
        foreach ($new as $key => $value) {
            $product->settings()->updateOrCreate(['key' => $key], ['value' => is_array($value) ? json_encode($value) : $value, 'type' => is_array($value) ? 'array' : 'string']);
        }
        $product->update(['server_id' => $to->id]);

        return $done;
    }
}
