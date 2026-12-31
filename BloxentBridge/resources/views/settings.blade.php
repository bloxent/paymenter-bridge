@php
    use Paymenter\Extensions\Servers\BloxentBridge\Livewire\Settings;
    $t = fn (string $key, array $with = []): string => __("bxbridge::t.$key", $with);
@endphp
<div class="bx">
    @include('bxbridge::say')
    @if ($silent) @include('bxbridge::silent') @else
    <section class="bx-box bx-stack">
        <form class="bx-stack bxb-forms" wire:submit="rename">
            <x-form.input name="name" :label="$t('name')" placeholder=" " wire:model="name" maxlength="60" autocomplete="off" />
            <div><x-button.primary type="submit" wire:loading.attr="disabled" wire:target="rename">{{ $t('save') }}</x-button.primary></div>
        </form>
    </section>
    @if ($all || count($images) > 1)
        <section class="bx-box bx-stack">
            <div class="bx-text"><h2 class="bx-head">{{ $t('values') }}</h2><p class="bx-quiet">{{ $t('values_help') }}</p></div>
            <div class="bx-list">
                @if (count($images) > 1)
                    <div class="bxb-value"><div><strong>{{ $t('image') }}</strong><p class="bx-quiet">{{ $t('image_help') }}</p></div>
                        <x-form.select name="image" wire:model.live="image" aria-label="{{ $t('image') }}">@if ($image === '')<option value="">{{ $t('image_own') }}</option>@endif @foreach (array_keys($images) as $one)<option value="{{ $one }}">{{ $one }}</option>@endforeach</x-form.select></div>
                @endif
                @foreach ($all as $one)
                    @php([$kind, $of] = Settings::kind($one['rules']))
                    <div class="bxb-value" wire:key="v-{{ $one['key'] }}">
                        <div><strong>{{ $one['name'] }}</strong>@if ($one['about'])<p class="bx-quiet">{{ $one['about'] }}</p>@endif</div>
                        @if (! $one['may'])
                            <p class="bx-in"><bdi dir="ltr">{{ $one['is'] === '' ? '·' : $one['is'] }}</bdi> <span class="bx-quiet">{{ $t('value_fixed') }}</span></p>
                        @elseif ($kind === 'text')
                            <form wire:submit="put('{{ $one['key'] }}')" class="bx-row" x-data="{ is: @js($values[$one['key']] ?? '') , was: @js($one['is']) }" wire:key="vf-{{ $one['key'] }}-{{ md5($one['is']) }}">
                                <div style="flex: 1; min-width: 0"><x-form.input name="{{ $one['key'] }}" placeholder="{{ $one['start'] }}" wire:model="values.{{ $one['key'] }}" x-on:input="is = $event.target.value" maxlength="2000" autocomplete="off" dir="ltr" aria-label="{{ $one['name'] }}" /></div>
                                <button type="submit" class="bx-link" x-show="is !== was" x-cloak>{{ $t('save') }}</button></form>
                        @else
                            <x-form.select name="{{ $one['key'] }}" wire:model="values.{{ $one['key'] }}" wire:change="put('{{ $one['key'] }}')" aria-label="{{ $one['name'] }}">@foreach ($of as $is)<option value="{{ $is }}">{{ $kind === 'switch' ? $t($is === '1' ? 'on' : 'off') : $is }}</option>@endforeach</x-form.select>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endif
    <section class="bx-box bx-row is-apart">
        <div class="bx-text"><h2 class="bx-head">{{ $t('install') }}</h2><p class="bx-quiet">{{ $t('install_help') }}</p></div>
        <div><x-button.secondary type="button" wire:click="install" wire:confirm="{{ $t('install_ask') }}">{{ $t('install_go') }}</x-button.secondary></div>
    </section>
    @endif
</div>
