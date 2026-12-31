<?php

namespace Paymenter\Extensions\Servers\BloxentBridge\Models;

use App\Models\Server;
use App\Models\Service;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Paymenter\Extensions\Servers\BloxentBridge\Jobs\Step;
use Paymenter\Extensions\Servers\BloxentBridge\Line;

/** A service and its server in the panel. */
class Link extends Model
{
    public const string MAKING = 'making';

    public const string READY = 'ready';

    /** The owner has to look. */
    public const string STUCK = 'stuck';

    /** Over: paused, and deleted when its days are over. */
    public const string ENDING = 'ending';

    public const string ENDED = 'ended';

    /** Not there any longer, and not because of us. */
    public const string GONE = 'gone';

    protected $table = 'ext_bxbridge_links';

    protected $guarded = ['id'];

    protected $attributes = ['tries' => 0, 'held' => false, 'held_there' => false, 'sized' => true, 'settled' => false];

    protected $casts = ['what' => 'array', 'there' => 'array', 'held' => 'boolean', 'held_there' => 'boolean', 'sized' => 'boolean', 'settled' => 'boolean', 'next_at' => 'datetime', 'ends_at' => 'datetime', 'seen_at' => 'datetime', 'paid_at' => 'datetime'];

    public static function of(Service $service): ?self
    {
        return self::where('number', $service->id)->first();
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function line(): Line
    {
        return Line::of($this->server);
    }

    public const array PARTS = ['files', 'databases', 'backups', 'schedules', 'helpers', 'settings'];

    /** The pages of the server that its owner finds in the shop. An older Bridge in the panel has none. @return list<string> */
    public function parts(): array
    {
        if ($this->state !== self::READY || $this->held || $this->service?->status !== Service::STATUS_ACTIVE || ! isset($this->there['most'])) {
            return [];
        }
        $line = rescue(fn () => $this->line(), null, false);

        return $line === null ? [] : array_values(array_filter(self::PARTS, fn (string $one): bool => $line->on("part_$one") && ($this->there['most'][$one] ?? 1) > 0));
    }

    public function name(): string
    {
        return (string) ($this->there['name'] ?? $this->what['name'] ?? $this->number);
    }

    public function later(int $seconds = 0): void
    {
        Step::dispatch($this->id)->delay($seconds)->afterCommit();
    }
}
