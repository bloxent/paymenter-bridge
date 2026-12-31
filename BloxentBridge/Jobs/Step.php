<?php

namespace Paymenter\Extensions\Servers\BloxentBridge\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Paymenter\Extensions\Servers\BloxentBridge\Keeper;
use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;

class Step implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 110;

    public function __construct(public int $id) {}

    public function handle(): void
    {
        if ($link = Link::find($this->id)) {
            Keeper::step($link);
        }
    }
}
