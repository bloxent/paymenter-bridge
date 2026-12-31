@php($t = fn (string $key, array $with = []): string => __("bxbridge::t.$key", $with))
<div class="bx">
    @include('bxbridge::say')
    @if ($silent) @include('bxbridge::silent') @else
    <section class="bx-box bx-stack">
        <div class="bx-row is-apart">
            <div><h2 class="bx-head">{{ $t('databases') }}</h2>@include('bxbridge::limit', ['used' => count($all)])</div>
            @if (count($all) < $most)<div><x-button.primary type="button" wire:click="$toggle('makes')" aria-expanded="{{ $makes ? 'true' : 'false' }}">{{ $t('database_new') }}</x-button.primary></div>@endif
        </div>
        @if ($makes && count($all) < $most)
            <form class="bx-in bx-stack bxb-forms" wire:submit="make">
                <div class="bx-grid">
                    <div class="bx-stack is-close"><x-form.input name="name" :label="$t('name_short')" placeholder="game" wire:model="name" maxlength="48" autocomplete="off" dir="ltr" /><p class="bx-quiet">{{ $t('database_name') }}</p></div>
                    <div class="bx-stack is-close"><x-form.input name="from" :label="$t('from')" placeholder="%" wire:model="from" maxlength="60" autocomplete="off" dir="ltr" /><p class="bx-quiet">{{ $t('from_help') }}</p></div>
                </div>
                <div><x-button.primary type="submit" wire:loading.attr="disabled" wire:target="make">{{ $t('make') }}</x-button.primary></div>
            </form>
        @endif
        @if (! $all)<p class="bx-quiet">{{ $t('databases_none') }}</p>@else
        <ul class="bx-list">
            @foreach ($all as $one)
                <li class="bx-stack" wire:key="d-{{ $one['id'] }}">
                    <div class="bxb-item">
                        <strong class="bxb-what"><bdi dir="ltr">{{ $one['name'] }}</bdi></strong>
                        <span class="bxb-does">
                            <button type="button" class="bx-link" wire:click="show('{{ $one['id'] }}')" aria-expanded="{{ $shown === $one['id'] ? 'true' : 'false' }}">{{ $t($shown === $one['id'] ? 'word_hide' : 'word_show') }}</button>
                            <button type="button" class="bx-link" wire:click="renew('{{ $one['id'] }}')" wire:confirm="{{ $t('word_ask') }}">{{ $t('word_renew') }}</button>
                            <button type="button" class="bx-link is-hard" wire:click="remove('{{ $one['id'] }}')" wire:confirm="{{ $t('database_ask', ['name' => $one['name']]) }}">{{ $t('remove') }}</button>
                        </span>
                    </div>
                    <dl class="bx-facts">
                        @foreach (['host' => $one['host'], 'user' => $one['user'], 'from' => $one['from']] + ($one['word'] !== null ? ['word' => $one['word']] : []) as $what => $is)
                            <div><dt>{{ $t($what) }}</dt><dd x-data="{ done: false }"><button type="button" class="bx-link" title="{{ $t('copy') }}" x-on:click="navigator.clipboard?.writeText({{ Js::from($is) }}).then(() => { done = true; setTimeout(() => done = false, 1600) })"><bdi dir="ltr">{{ $is }}</bdi></button> <span class="bx-quiet" role="status" x-show="done" x-cloak>{{ $t('copied') }}</span></dd></div>
                        @endforeach
                    </dl>
                </li>
            @endforeach
        </ul>
        @endif
    </section>
    @endif
</div>
