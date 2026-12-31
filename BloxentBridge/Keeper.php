<?php

namespace Paymenter\Extensions\Servers\BloxentBridge;

use App\Helpers\NotificationHelper;
use App\Models\Extension;
use App\Models\Invoice;
use App\Models\Service;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;
use Throwable;

/**
 * Brings the panel to what the shop has sold. The shop writes down what should be, and this does it, as often as it takes: a panel that
 * is silent loses nothing. Deleting waits some days, after a letter, and only the clock does it.
 */
final class Keeper
{
    /** With these the server waits for room or for the panel, and it is tried again by itself. */
    private const array WAITS = ['busy' => 20, 'node' => 120, 'no_room' => 600, 'no_port' => 600, 'egg_unready' => 600];

    private const int SILENCES = 5;

    public static function order(Service $service, array $settings, array $properties): Link
    {
        if ((int) $service->quantity > 1) {
            throw new Exception('One service is one server. Turn off "allow quantity" for this product.');
        }
        $what = self::what($settings, $properties, $service);
        $link = DB::transaction(function () use ($service, $what): Link {
            Service::whereKey($service->id)->lockForUpdate()->first();
            $link = Link::of($service);
            if ($link?->state === Link::ENDING) {
                return self::spare($link);
            }
            if ($link && ! in_array($link->state, [Link::ENDED, Link::GONE], true)) {
                $link->update(['next_at' => now()]);

                return $link;
            }
            // The old one is gone and somebody ordered it anew: only then the panel makes a second one for the same service.
            $new = ['service_id' => $service->id, 'server_id' => $service->product->server_id, 'state' => Link::MAKING, 'was' => null, 'what' => $what + ['again' => $link !== null], 'there' => null, 'held' => false, 'held_there' => false, 'sized' => true, 'owner' => $service->user_id, 'settled' => false,
                'note' => null, 'said' => null, 'tries' => 0, 'told' => null, 'next_at' => now(), 'ends_at' => null, 'seen_at' => null, 'paid_at' => null];

            return Link::updateOrCreate(['number' => $service->id], $new);
        });
        $link->later();

        return $link;
    }

    /** What was sold: the settings of the product, and over them what the customer chose or paid for. */
    public static function what(array $settings, array $properties, Service $service): array
    {
        $list = fn (string $key): array => array_values(array_filter((array) ($settings[$key] ?? []), fn ($one): bool => $one !== null && $one !== ''));
        $eggs = array_map(intval(...), $list('eggs'));
        $egg = isset($properties['egg']) && is_numeric($properties['egg']) ? (int) $properties['egg'] : ($eggs[0] ?? 0);
        in_array($egg, $eggs, true) || throw new Exception('The game that was chosen is not offered any longer, or the product has none.');
        $where = ['nodes' => array_map(intval(...), $list('nodes')), 'locations' => array_map(intval(...), $list('locations'))];
        foreach (['node' => 'nodes', 'location' => 'locations'] as $one => $many) {
            if (isset($properties[$one]) && is_numeric($properties[$one])) {
                $where[$many] = [(int) $properties[$one]];
            }
        }
        $values = array_filter($properties, fn ($value, $key): bool => is_string($key) && preg_match('/^[A-Z][A-Z0-9_]{0,99}$/D', $key) === 1 && is_scalar($value) && trim((string) $value) !== '', ARRAY_FILTER_USE_BOTH);

        return ['egg' => $egg, 'name' => self::name($properties['server_name'] ?? null) ?? mb_substr("{$service->product->name} {$service->id}", 0, 60), 'ports' => array_map(strval(...), $list('ports_for')),
            // What the owner has fixed cannot be changed by what somebody typed.
            'values' => array_map(fn ($one): string => mb_substr(trim((string) $one), 0, 1000), self::fixed($settings['values'] ?? null) + $values), 'size' => self::size($settings, $properties), 'start' => filter_var($settings['start'] ?? true, FILTER_VALIDATE_BOOLEAN)] + $where;
    }

    /** @return array<string, int> */
    public static function size(array $settings, array $properties): array
    {
        $size = [];
        foreach (['memory' => 1024, 'disk' => 5120, 'cpu' => 100, 'swap' => 0, 'io' => 500, 'databases' => 0, 'ports' => 0, 'backups' => 0] as $key => $else) {
            $is = $properties[$key] ?? null;
            $is = is_numeric($is) && $is >= 0 ? $is : ($settings[$key] ?? null);
            $size[$key] = (int) (is_numeric($is) ? $is : $else);
        }

        return $size;
    }

    /** "KEY=value", one in a line. @return array<string, string> */
    public static function fixed(?string $typed): array
    {
        preg_match_all('/^\h*([A-Z][A-Z0-9_]{0,99})\h*=\h*(.*?)\h*$/m', (string) $typed, $is, PREG_SET_ORDER);

        return array_column($is, 2, 1);
    }

    public static function name(mixed $typed): ?string
    {
        $typed = is_string($typed) ? trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $typed)) : '';

        return $typed === '' ? null : mb_substr($typed, 0, 60);
    }

    /** Does what is left to do. Safe at any time and as often as you like. */
    public static function step(Link $link): void
    {
        $lock = Cache::lock("bxbridge:{$link->id}", 115);
        if (! $lock->get()) {
            return;
        }
        try {
            $link->refresh();
            if (! in_array($link->state, [Link::MAKING, Link::READY, Link::ENDING], true)) {
                return;
            }
            self::work($link);
            $link->update(['tries' => 0, 'note' => null, 'said' => null, 'next_at' => $link->state === Link::ENDING ? $link->ends_at : null]);
        } catch (Silent $e) {
            $tries = min(1000, $link->tries + 1);
            $link->update(['tries' => $tries, 'next_at' => now()->addSeconds(min(600, 15 * 2 ** min(6, $tries))), 'note' => $tries >= self::SILENCES ? 'silent' : $link->note, 'said' => $tries >= self::SILENCES ? $e->getMessage() : $link->said]);
        } catch (Refused $e) {
            self::no($link, $e);
        } finally {
            $lock->release();
        }
    }

    private static function no(Link $link, Refused $e): void
    {
        $over = $link->state === Link::ENDING;
        match (true) {
            isset(self::WAITS[$e->word]) => $link->update(['note' => $e->word === 'busy' ? $link->note : $e->word, 'said' => $e->said ?: null, 'next_at' => now()->addSeconds(self::WAITS[$e->word])]),
            // Not there and it should not be there: good.
            in_array($e->word, ['gone', 'unknown'], true) && $over => $link->update(['state' => Link::ENDED, 'note' => null, 'said' => null, 'next_at' => null, 'there' => null]),
            in_array($e->word, ['gone', 'unknown'], true) => self::gone($link),
            // An administrator of the panel paused it. Money does not open it, but nothing is wrong here.
            $e->word === 'held' => $link->update(['held_there' => false, 'note' => 'held', 'said' => null, 'next_at' => null]),
            default => self::stuck($link, $e->word, $e->said),
        };
    }

    private static function gone(Link $link): void
    {
        $link->update(['state' => Link::GONE, 'note' => 'gone', 'said' => null, 'next_at' => null, 'there' => null]);
    }

    private static function stuck(Link $link, string $why, string $said = ''): void
    {
        $link->update(['was' => $link->state, 'state' => Link::STUCK, 'note' => $why, 'said' => mb_substr($said, 0, 400) ?: null, 'next_at' => null]);
        report(new Exception("The server of service {$link->number} waits for you in the admin area under Bridge: ".($said ?: $why)));
    }

    private static function work(Link $link): void
    {
        $line = $link->line();
        $say = ['service' => $link->number];
        if ($link->state === Link::MAKING) {
            $user = $link->service?->user ?? throw new Refused('lost', 'The service was deleted before its server was made.');
            $want = $link->what;
            $made = $line->ask('make', $say + ['person' => Line::person($user)] + array_filter($want, fn ($one): bool => $one !== []), 90);
            $link->update(['state' => Link::READY, 'there' => $made['server'], 'owner' => $user->id, 'seen_at' => now(), 'paid_at' => null, 'settled' => false, 'what' => ['again' => false] + $want]);
            self::seen($link, $made['server']);
            // The panel shows from the first moment until when it is paid. If this gets lost, the clock says it again.
            rescue(function () use ($line, $link): void {
                $line->ask('paid', ['all' => [self::paid($link)]], 8);
                $link->update(['paid_at' => now()]);
            }, report: false);
        }
        if ($link->state === Link::ENDING && $link->ends_at && ! $link->ends_at->isFuture()) {
            if ($link->service?->status === Service::STATUS_ACTIVE && ! ($link->what['sure'] ?? false)) {
                // Somebody made it active again by hand.
                throw new Refused('active', 'The service is active again, so nothing was deleted.');
            }
            $line->ask('end', $say, 60);
            $link->update(['state' => Link::ENDED, 'there' => null]);

            return;
        }
        if ($link->held !== $link->held_there) {
            $line->ask($link->held ? 'pause' : 'resume', $say, 30);
            $link->update(['held_there' => $link->held]);
        }
        if ($link->state === Link::READY && ! $link->sized) {
            $line->ask('size', $say + ['size' => $link->what['size']], 30);
            $link->update(['sized' => true, 'seen_at' => null]);
        }
        if ($link->state === Link::READY && $link->service?->user && $link->owner !== $link->service->user_id) {
            $line->ask('give', $say + ['person' => Line::person($link->service->user)], 30);
            $link->update(['owner' => $link->service->user_id]);
        }
        self::forget($link);
    }

    /** Written down first, then done: a panel that is off right now hears it later. */
    private static function want(Link $link, array $what): void
    {
        $link->update($what + ['next_at' => now(), 'tries' => 0]);
        $link->later();
    }

    public static function hold(Link $link, bool $held): void
    {
        $link->state === Link::ENDING || self::want($link, ['held' => $held]);
    }

    public static function resize(Link $link, array $size): void
    {
        self::want($link, ['what' => ['size' => $size] + $link->what, 'sized' => false]);
    }

    public static function owner(Link $link): void
    {
        self::want($link, ['paid_at' => null]);
    }

    /** The service is over. $sure: the owner says so, whatever the service is. */
    public static function finish(Link $link, bool $sure = false): void
    {
        if (in_array($link->state, [Link::ENDING, Link::ENDED, Link::GONE], true)) {
            return;
        }
        $new = $link->there === null;
        $days = $new ? 0 : max(0, min(90, (int) rescue(fn () => $link->line()->setting('days', 7), 7, false)));
        self::want($link, ['state' => Link::ENDING, 'was' => null, 'what' => ['sure' => $sure || $days === 0] + $link->what, 'held' => ! $new, 'ends_at' => now()->addDays($days), 'note' => null, 'said' => null, 'paid_at' => null]);
        $days && self::tell($link, 'ending', ['day' => $link->ends_at->isoFormat('LL')]);
    }

    /** Back before its end. */
    public static function spare(Link $link): Link
    {
        $link->update(['state' => $link->there === null ? Link::MAKING : Link::READY, 'held' => false, 'ends_at' => null, 'told' => null, 'next_at' => now(), 'tries' => 0, 'note' => null, 'said' => null, 'paid_at' => null]);

        return $link;
    }

    /** The owner has looked at it. */
    public static function again(Link $link): void
    {
        match (true) {
            $link->state === Link::STUCK => $link->update(['state' => $link->was ?: Link::MAKING, 'was' => null]),
            $link->state === Link::GONE => $link->update(['state' => Link::MAKING, 'what' => ['again' => true] + $link->what, 'held_there' => false, 'told' => null, 'settled' => false]),
            default => null,
        };
        $link->update(['tries' => 0, 'note' => null, 'said' => null, 'next_at' => now()]);
        self::step($link);
    }

    /** The owner does not want to wait. */
    public static function now(Link $link): void
    {
        $link->state === Link::ENDING && $link->update(['what' => ['sure' => true] + $link->what, 'ends_at' => now(), 'next_at' => now()]);
        self::step($link);
    }

    /** What the panel says about a server. @param array<string, mixed> $is */
    public static function seen(Link $link, array $is): void
    {
        if (! in_array($link->state, [Link::READY, Link::ENDING], true)) {
            return;
        }
        $state = $is['state'] ?? 'unknown';
        if (in_array($state, ['gone', 'unknown', 'moved'], true)) {
            $link->state === Link::ENDING ? $link->update(['state' => $state === 'moved' ? Link::GONE : Link::ENDED, 'note' => $state === 'moved' ? 'moved' : null, 'next_at' => null, 'there' => null]) : ($state === 'moved' ? $link->update(['state' => Link::GONE, 'note' => 'moved', 'next_at' => null, 'there' => null]) : self::gone($link));

            return;
        }
        $new = ['there' => $is, 'seen_at' => now()];
        if ($state === 'installing' || $state === 'failed') {
            $link->update($new + ['note' => $state === 'failed' ? 'install' : null]);

            return;
        }
        $new['note'] = $state === 'held' ? 'held' : (in_array($link->note, ['held', 'install'], true) ? null : $link->note);
        // Somebody opened or paused it in the panel in the meantime. What is paid is decided here.
        if (($state === 'ready' && $link->held && $link->held_there) || ($state === 'paused' && ! $link->held && ! $link->held_there)) {
            $new += ['held_there' => $state === 'paused', 'next_at' => now()];
        }
        $first = ! $link->settled;
        $link->update($new + ['settled' => true]);
        self::forget($link);
        $first && $state === 'ready' && $link->told === null && self::tell($link, 'ready', ['address' => $is['address'] ?? null]);
    }

    public static function forget(Link $link): void
    {
        Cache::forget("bxbridge-live:{$link->id}:0");
        Cache::forget("bxbridge-live:{$link->id}:1");
    }

    private static function tell(Link $link, string $what, array $more = []): void
    {
        if ($link->told === $what || ! $link->service?->user) {
            return;
        }
        $link->update(['told' => $what]);
        rescue(fn () => NotificationHelper::sendNotification("bxbridge_$what", $more + ['name' => $link->name(), 'url' => route('services.show', $link->service_id)], $link->service->user));
    }

    /** What the panel shows about the money. @return array<string, mixed> */
    public static function paid(Link $link): array
    {
        $service = $link->service;
        $bill = $service?->invoices()->where('invoices.status', Invoice::STATUS_PENDING)->max('invoices.id');

        return ['service' => $link->number, 'at' => (int) floor(microtime(true) * 1000), 'until' => $service?->expires_at?->timestamp, 'state' => match (true) {
            $link->state === Link::ENDING => 'ending', $service === null => 'cancelled', in_array($service->status, ['active', 'suspended', 'cancelled'], true) => $service->status, default => 'pending'
        }, 'ends' => $link->state === Link::ENDING ? $link->ends_at?->timestamp : null, 'price' => $service && $service->price > 0 ? mb_substr((string) $service->formattedPrice, 0, 60) : null, 'bill' => $bill ? (int) $bill : null];
    }

    /** What the clock does. */
    public static function sweep(): void
    {
        $stop = microtime(true) + 45;
        foreach (Link::whereNotNull('next_at')->where('next_at', '<=', now())->whereIn('state', [Link::MAKING, Link::READY, Link::ENDING])->oldest('next_at')->limit(50)->get() as $one) {
            if (microtime(true) > $stop) {
                return;
            }
            self::step($one);
        }
        $open = fn () => Link::whereIn('state', [Link::READY, Link::ENDING])->whereNotNull('there');
        self::each($open()->where(fn ($q) => $q->whereNull('paid_at')->orWhere('paid_at', '<', now()->subDay()))->oldest('paid_at')->with('service.currency')->limit(500)->get(), function (Line $line, Collection $links): void {
            $line->ask('paid', ['all' => $links->map(self::paid(...))->values()->all()], 30);
            Link::whereKey($links->modelKeys())->update(['paid_at' => now()]);
        });
        self::each($open()->where(fn ($q) => $q->whereNull('seen_at')->orWhere('seen_at', '<', now()->subHour())->orWhere(fn ($q) => $q->where('settled', false)->where('seen_at', '<', now()->subSeconds(50))))->oldest('seen_at')->with('service.user')->limit(400)->get(), self::look(...));
        foreach (Line::all() as $line) {
            Cache::add("bxbridge-greets:{$line->id}", true, 3600) && rescue(fn () => self::greet($line), report: false);
        }
        DB::table('ext_bxbridge_tickets')->where('ends', '<', time())->delete();
    }

    /** Says who and where we are. With our theme on both sides the design is joined too. */
    public static function greet(Line $line): void
    {
        $theme = $line->on('design') ? Extension::where('extension', 'Roost')->where('enabled', true)->first() : null;
        $free = $theme !== null && trim((string) $theme->settings()->where('key', 'panel')->first()?->value) === '';
        $said = $line->ask('hello', ['shop' => rtrim((string) config('app.url'), '/'), 'name' => (string) config('app.name'), 'look' => $free]);
        if ($free && is_string($said['look'] ?? null) && str_starts_with($said['look'], 'roost1.')) {
            $theme->settings()->updateOrCreate(['key' => 'panel'], ['value' => $said['look']]);
            $door = 'Paymenter\\Extensions\\Others\\Roost\\Panel';
            class_exists($door) && rescue(fn () => (new $door)->fetch(), report: false);
        }
    }

    private static function each(Collection $links, callable $do): void
    {
        foreach ($links->groupBy('server_id') as $some) {
            try {
                $do($some->first()->line(), $some);
            } catch (Silent|Refused) {
                // Next minute again.
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    public static function look(Line $line, Collection $links): void
    {
        $is = $line->ask('look', ['services' => $links->pluck('number')->all()], 30)['servers'];
        foreach ($links as $one) {
            isset($is[$one->number]) && self::seen($one, $is[$one->number]);
        }
    }
}
