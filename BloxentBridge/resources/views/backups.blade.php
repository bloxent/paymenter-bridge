@php($t = fn (string $key, array $with = []): string => __("bxbridge::t.$key", $with))
<div class="bx" @if ($runs) wire:poll.5s @endif>
    @include('bxbridge::say')
    @if ($silent) @include('bxbridge::silent') @else
    <section class="bx-box bx-stack">
        <div class="bx-row is-apart">
            <div><h2 class="bx-head">{{ $t('backups') }}</h2>@include('bxbridge::limit')</div>
            @if ($used < $most)<div><x-button.primary type="button" wire:click="$toggle('makes')" aria-expanded="{{ $makes ? 'true' : 'false' }}">{{ $t('backup_new') }}</x-button.primary></div>@endif
        </div>
        @if ($makes && $used < $most)
            <form class="bx-in bx-stack bxb-forms" wire:submit="make">
                <x-form.input name="name" :label="$t('name_short').' ('.$t('optional').')'" placeholder=" " wire:model="name" maxlength="150" autocomplete="off" />
                <div><x-button.primary type="submit" wire:loading.attr="disabled" wire:target="make">{{ $t('backup_go') }}</x-button.primary></div>
            </form>
        @endif
        @if (! $all)<p class="bx-quiet">{{ $t('backups_none') }}</p>@else
        <ul class="bx-list">
            @foreach ($all as $one)
                @php([$id, $ready] = [$one['uuid'], $one['completed_at'] !== null && $one['is_successful']])
                <li class="bx-stack" wire:key="b-{{ $id }}">
                    <div class="bxb-item">
                        <div class="bxb-what"><strong><bdi>{{ $one['name'] }}</bdi></strong><br>
                            <span class="bx-quiet">@if ($ready)<bdi dir="ltr">{{ \Illuminate\Support\Number::fileSize($one['bytes'], maxPrecision: 1) }}</bdi> · @endif @include('bxbridge::time', ['at' => $one['created_at']])@if ($one['is_locked']) · {{ $t('kept') }}@endif</span>
                            @if ($one['completed_at'] === null)<br><span class="bx-state is-wait">{{ $t('backup_making') }}</span>@elseif (! $one['is_successful'])<br><span class="bx-state is-bad">{{ $t('backup_failed') }}</span>@endif
                        </div>
                        <span class="bxb-does">
                            @if ($ready)
                                <button type="button" class="bx-link" wire:click="take('{{ $id }}')">{{ $t('download') }}</button>
                                <button type="button" class="bx-link" wire:click="choose('{{ $id }}')" aria-expanded="{{ $back === $id ? 'true' : 'false' }}">{{ $t('restore') }}</button>
                                <button type="button" class="bx-link" wire:click="keep('{{ $id }}')">{{ $t($one['is_locked'] ? 'let_go' : 'keep') }}</button>
                            @endif
                            @if ($one['completed_at'] !== null && ! $one['is_locked'])<button type="button" class="bx-link is-hard" wire:click="remove('{{ $id }}')" wire:confirm="{{ $t('backup_ask', ['name' => $one['name']]) }}">{{ $t('remove') }}</button>@endif
                        </span>
                    </div>
                    @if ($back === $id)
                        <div class="bx-in bx-stack">
                            <p class="bx-text">{{ $t('restore_help') }}</p>
                            <label class="bxb-pick"><input type="checkbox" wire:model="empty"> <span>{{ $t('restore_empty') }}</span></label>
                            <div class="bx-row"><div><x-button.primary type="button" wire:click="restore" wire:loading.attr="disabled" wire:target="restore">{{ $t('restore_go') }}</x-button.primary></div><button type="button" class="bx-link" wire:click="choose">{{ $t('cancel') }}</button></div>
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
        @endif
    </section>
    @endif
</div>
