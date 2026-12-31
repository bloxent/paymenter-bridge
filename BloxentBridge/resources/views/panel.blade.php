@php
    use Illuminate\Support\Number;
    use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;
    $t = fn (string $key, array $with = []): string => __("bxbridge::t.$key", $with);
    $making = $row->state === Link::MAKING || ($row->state === Link::STUCK && $row->was === Link::MAKING);
    $open = $row->state === Link::READY && ! $row->held && $row->service->status === 'active';
    $said = $open ? $this->now : null;
    $there = $said['server'] ?? $row->there ?? [];
    $state = $there['state'] ?? null;
    $now = $said['now'] ?? null;
    $is = $now['state'] ?? null;
    $door = $said['door'] ?? 'plain';
    $size = $there['size'] ?? [];
    $installs = $open && $state === 'installing';
@endphp
<div class="bx" @if ($making || $installs) wire:poll.5s @elseif ($open) wire:poll.{{ $console ? 4 : 10 }}s.visible @endif>
    @include('bxbridge::kit')
    <section class="bx-box bx-stack">
        <div class="bx-row is-apart">
            <div>
                <h2 class="bx-head"><bdi>{{ $row->name() }}</bdi></h2>
                <p role="status" class="bx-state {{ $making || $installs || in_array($is, ['starting', 'stopping'], true) ? 'is-wait' : ($is === 'running' ? 'is-good' : '') }}">
                    {{ match (true) {
                        $making => $t('making'),
                        $row->state === Link::ENDING => $t('ending'),
                        in_array($row->state, [Link::ENDED, Link::GONE], true) => $t('ended'),
                        ! $open, in_array($state, ['paused', 'held'], true) => $t('held'),
                        $installs => $t('installs'),
                        $state === 'failed' => $t('failed'),
                        $state === 'restoring' => $t('restoring'),
                        $now === null => $t('silent_short'),
                        in_array($is, ['running', 'starting', 'stopping'], true) => $t("is_$is"),
                        default => $t('is_offline'),
                    } }}
                </p>
            </div>
            @if ($open && $now)
                <div class="bx-row">
                    @if ($is === 'offline')
                        <div><x-button.primary wire:click="press('start')" wire:loading.attr="disabled">{{ $t('start') }}</x-button.primary></div>
                    @else
                        <div><x-button.secondary wire:click="press('restart')" wire:loading.attr="disabled">{{ $t('restart') }}</x-button.secondary></div>
                        @if ($is === 'stopping')
                            <div><x-button.secondary wire:click="press('kill')" wire:confirm="{{ $t('kill_ask') }}" wire:loading.attr="disabled">{{ $t('kill') }}</x-button.secondary></div>
                        @else
                            <div><x-button.secondary wire:click="press('stop')" wire:loading.attr="disabled">{{ $t('stop') }}</x-button.secondary></div>
                        @endif
                    @endif
                </div>
            @endif
        </div>
        @if ($making)
            <p>{{ $t($row->state === Link::STUCK || in_array($row->note, ['no_room', 'no_port', 'silent'], true) ? 'stuck' : 'making_help') }}</p>
        @elseif ($installs)
            <p>{{ $t('installs_help') }}</p>
        @elseif ($row->state === Link::ENDING && $row->ends_at)
            <p>{{ $t('ending_help', ['day' => $row->ends_at->isoFormat('LL')]) }}</p>
        @elseif ($open && $state === 'failed')
            <p>{{ $t('failed_help') }}</p>
        @elseif ($open && $state === 'ready' && $now === null)
            <p>{{ $t('silent_help') }}</p>
        @endif
        @if ($row->there)
            <dl class="bx-facts">
                @if ($there['address'] ?? null)
                    <div x-data="{ done: false }"><dt>{{ $t('address') }}</dt><dd><button type="button" class="bx-link" x-on:click="navigator.clipboard?.writeText({{ Js::from($there['address']) }}).then(() => { done = true; setTimeout(() => done = false, 1600) })" title="{{ $t('copy') }}"><bdi dir="ltr">{{ $there['address'] }}</bdi></button> <span class="bx-quiet" role="status" x-show="done" x-cloak>{{ $t('copied') }}</span></dd></div>
                @endif
                @if ($open && $is === 'running' && ($now['uptime'] ?? 0) > 0)
                    <div><dt>{{ $t('since') }}</dt><dd>{{ now()->subMilliseconds($now['uptime'])->diffForHumans(syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE, parts: 2) }}</dd></div>
                @endif
            </dl>
        @endif
        @if ($open && $now)
            <div class="bx-grid" style="--bx-min: 11rem; gap: 1rem 2rem">
                @foreach (['cpu' => [$now['cpu'], $size['cpu'] ?? 0, fn ($n) => Number::format($n, maxPrecision: 0).' %'], 'memory' => [$now['memory'], ($size['memory'] ?? 0) * 1048576, fn ($n) => Number::fileSize($n, maxPrecision: 1)], 'disk' => [$now['disk'], ($size['disk'] ?? 0) * 1048576, fn ($n) => Number::fileSize($n, maxPrecision: 1)]] as $name => [$used, $most, $says])
                    <div class="bx-stack is-close">
                        <div class="bx-row is-apart"><span>{{ $t($name) }}</span><bdi class="bx-quiet">{{ $says($used) }}@if ($most > 0) / {{ $says($most) }}@endif</bdi></div>
                        @if ($most > 0)
                            <div class="bx-bar" role="meter" aria-label="{{ $t($name) }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ min(100, round($used / $most * 100)) }}" style="--part: {{ min(100, round($used / $most * 100, 1)) }}%"><i></i></div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
        @if ($open && $row->there)
            <div class="bx-row">
                <a class="bx-fit" href="{{ route('bxbridge.open', $row->service_id) }}" target="_blank" rel="noopener"><x-button.primary type="button" tabindex="-1">{{ $t('panel') }}</x-button.primary></a>
                @if ($now && $this->consoles())
                    <div><x-button.secondary wire:click="$toggle('console')" aria-expanded="{{ $console ? 'true' : 'false' }}">{{ $t($console ? 'console_close' : 'console') }}</x-button.secondary></div>
                @endif
            </div>
        @endif
    </section>
    @if ($open && $console && $now && $this->consoles())
        <section class="bx-box bx-stack">
            <h2 class="bx-head">{{ $t('console') }}</h2>
            <pre class="bx-in bxb-log" dir="ltr" tabindex="0" aria-label="{{ $t('console') }}" x-data x-init="$el.scrollTop = $el.scrollHeight; new MutationObserver(() => { if ($el.scrollHeight - $el.scrollTop - $el.clientHeight < 160) $el.scrollTop = $el.scrollHeight }).observe($el, { childList: true, characterData: true, subtree: true })">{{ implode("\n", array_map(fn ($one) => preg_replace('/\x1b\[[0-9;?]*[ -\/]*[@-~]|[\x00-\x08\x0b-\x1f\x7f]/', '', $one), $said['lines'] ?? [])) ?: $t('console_empty') }}</pre>
            @if ($is === 'running')
                <form wire:submit="send" class="bxb-send">
                    <input type="text" dir="ltr" maxlength="500" autocomplete="off" autocapitalize="off" spellcheck="false" wire:model="line" aria-label="{{ $t('command') }}" placeholder="{{ $t('command') }}" class="bxb-type">
                    <div><x-button.primary type="submit" wire:loading.attr="disabled" wire:target="send">{{ $t('send') }}</x-button.primary></div>
                </form>
            @endif
        </section>
        <style>.bxb-log{margin:0;height:20rem;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;font-size:.8125rem;line-height:1.5;text-align:left}.bxb-send{display:flex;gap:.6rem;align-items:stretch}.bxb-type{flex:1;min-width:0;height:3rem;padding-inline:.9rem;border:1px solid var(--bx-line);border-radius:var(--bx-small);background:var(--bx-in);color:inherit;font:inherit}.bxb-send button{height:3rem}</style>
    @endif
    @if ($open && $door === 'join')
        <section class="bx-box bx-row is-apart">
            <div class="bx-text"><h2 class="bx-head">{{ $t('join') }}</h2><p>{{ $t('join_help') }}</p></div>
            <a class="bx-fit" href="{{ route('bxbridge.join', $row->service_id) }}"><x-button.secondary type="button" tabindex="-1">{{ $t('join_go') }}</x-button.secondary></a>
        </section>
    @endif
</div>
