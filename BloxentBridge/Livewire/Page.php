<?php

namespace Paymenter\Extensions\Servers\BloxentBridge\Livewire;

use App\Livewire\Component;
use App\Models\Service;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\BloxentBridge\Line;
use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;
use Paymenter\Extensions\Servers\BloxentBridge\Refused;
use Paymenter\Extensions\Servers\BloxentBridge\Silent;

/** One page of a server inside the shop. The shop keeps nothing of it: every page asks the panel, and the panel decides with its own rights and limits. */
abstract class Page extends Component
{
    /** Name of the page, as in Link::parts(). */
    protected const string PART = '';

    #[Locked]
    public int $id;

    /** Nobody answered: the page says so instead of showing something empty. */
    public bool $silent = false;

    private ?Link $link = null;

    public function mount(Service $service): void
    {
        $this->id = $service->id;
        $this->row();
        $this->begin();
    }

    protected function begin(): void {}

    /** Once more, after nobody answered. */
    public function again(): void {}

    /** Asked again with every press: a service that ended a minute ago opens nothing any more. */
    protected function row(): Link
    {
        if ($this->link) {
            return $this->link;
        }
        $service = Service::findOrFail($this->id);
        // Seeing a service is not enough for its files and passwords: whoever may not change it, may not look in here either.
        $this->authorize('update', $service);
        $link = Link::of($service) ?? abort(404);
        abort_unless(in_array(static::PART, $link->parts(), true), 403);

        return $this->link = $link;
    }

    /**
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>|null null when it did not work; the person was told why
     */
    protected function ask(string $what, array $with = [], bool $does = false, int $seconds = 15): ?array
    {
        $row = $this->row();
        if (! RateLimiter::attempt('bxbridge:'.auth()->id().":{$row->id}:".($does ? 'does' : 'reads'), $does ? 40 : 120, fn (): bool => true, 60)) {
            $this->notify(__('bxbridge::t.slow'), 'error');

            return null;
        }
        try {
            $said = $row->line()->ask('desk', ['service' => $row->number, 'what' => $what, 'with' => $with, 'person' => Line::person(auth()->user()), 'ip' => request()->ip()], $seconds);
            $this->silent = false;

            return $said['data'] ?? $said;
        } catch (Silent) {
            $does ? $this->notify(__('bxbridge::t.silent'), 'error') : $this->silent = true;
        } catch (Refused $e) {
            // The panel says in its own words why something is not possible.
            $this->notify(match ($e->word) {
                'busy' => __('bxbridge::t.busy'), 'slow' => __('bxbridge::t.slow'), 'big' => __('bxbridge::t.too_big'), 'away' => __('bxbridge::t.away'),
                'no' => $e->getMessage() !== '' && $e->getMessage() !== 'no' ? $e->getMessage() : __('bxbridge::t.not_now'),
                default => __('bxbridge::t.silent'),
            }, 'error');
            $this->silent = ! $does && in_array($e->word, ['node', 'busy'], true);
        }

        return null;
    }

    /** @param array<string, mixed> $with */
    protected function does(string $what, array $with, ?string $said = null, int $seconds = 20): bool
    {
        if ($this->ask($what, $with, true, $seconds) === null) {
            return false;
        }
        $said && $this->notify(__("bxbridge::t.$said"));

        return true;
    }

    /** @return list<array<string, mixed>> */
    protected static function rows(?array $said): array
    {
        return array_values(array_map(fn (array $one): array => $one['attributes'] ?? [], $said['data'] ?? []));
    }

    /** A key of the panel, never anything that could be a path. */
    protected static function key(string $id): string
    {
        return preg_match('/^[A-Za-z0-9-]{1,64}$/D', $id) ? $id : abort(404);
    }
}
