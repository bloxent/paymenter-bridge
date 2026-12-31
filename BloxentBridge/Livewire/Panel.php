<?php

namespace Paymenter\Extensions\Servers\BloxentBridge\Livewire;

use App\Livewire\Component;
use App\Models\Service;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\BloxentBridge\Keeper;
use Paymenter\Extensions\Servers\BloxentBridge\Line;
use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;
use Paymenter\Extensions\Servers\BloxentBridge\Refused;
use Paymenter\Extensions\Servers\BloxentBridge\Silent;

/** The server on the page of its service. The browser only talks to the shop. */
class Panel extends Component
{
    #[Locked]
    public int $id;

    public bool $console = false;

    public string $line = '';

    private ?Link $link = null;

    public function mount(Service $service): void
    {
        $this->id = $service->id;
        $this->row();
        if ($said = session('bxbridge')) {
            $this->notify(__("bxbridge::t.$said"), $said === 'joined' ? 'success' : 'error');
        }
    }

    private function row(): Link
    {
        if ($this->link) {
            return $this->link;
        }
        $service = Service::findOrFail($this->id);
        $this->authorize('view', $service);

        return $this->link = Link::of($service) ?? abort(404);
    }

    /** One that may be used now. */
    private function open(): Link
    {
        $row = $this->row();
        abort_unless($row->state === Link::READY && ! $row->held && $row->service->status === Service::STATUS_ACTIVE, 403);

        return $row;
    }

    public function consoles(): bool
    {
        return (bool) rescue(fn () => $this->row()->line()->on('console'), false, false);
    }

    /** @return ?array<string, mixed> null when nobody answers */
    #[Computed]
    public function now(): ?array
    {
        $row = $this->row();
        if ($row->state !== Link::READY || $row->service->status !== Service::STATUS_ACTIVE) {
            return null;
        }
        $lines = $this->console && $this->consoles();
        $me = auth()->user();

        return Cache::remember("bxbridge-live:{$row->id}:".(int) $lines.($me->id === $row->service->user_id ? '' : ":{$me->id}"), 3, function () use ($row, $lines, $me): array|false {
            try {
                return $row->line()->ask('live', ['service' => $row->number, 'person' => Line::person($me), 'lines' => $lines], 8);
            } catch (Silent|Refused) {
                return false;
            }
        }) ?: null;
    }

    public function press(string $what): void
    {
        in_array($what, ['start', 'stop', 'restart', 'kill'], true) && $this->does('power', ['what' => $what], "did_$what");
    }

    public function send(): void
    {
        abort_unless($this->consoles(), 403);
        $line = trim($this->line);
        if ($line === '' || mb_strlen($line) > 500 || preg_match('/[\r\n\0]/', $line)) {
            return;
        }
        $this->does('command', ['line' => $line], 'did_send') && $this->line = '';
    }

    private function does(string $word, array $data, string $said): bool
    {
        $row = $this->open();
        if (! RateLimiter::attempt("bxbridge:{$row->id}:$word", $word === 'command' ? 30 : 10, fn (): bool => true, 60)) {
            $this->notify(__('bxbridge::t.slow'), 'error');

            return false;
        }
        try {
            $row->line()->ask($word, ['service' => $row->number] + $data, 12);
            $this->notify(__("bxbridge::t.$said"));
            Keeper::forget($row);
            unset($this->now);

            return true;
        } catch (Silent|Refused $e) {
            $this->notify(__('bxbridge::t.'.($e instanceof Refused && $e->word === 'busy' ? 'busy' : 'silent')), 'error');

            return false;
        }
    }

    public function render()
    {
        return view('bxbridge::panel', ['row' => $this->row()->refresh()]);
    }
}
