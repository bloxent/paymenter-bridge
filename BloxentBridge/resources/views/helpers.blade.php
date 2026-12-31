@php
    use Paymenter\Extensions\Servers\BloxentBridge\Livewire\Helpers;
    $t = fn (string $key, array $with = []): string => __("bxbridge::t.$key", $with);
@endphp
<div class="bx">
    @include('bxbridge::say')
    @if ($silent) @include('bxbridge::silent') @else
    <section class="bx-box bx-stack">
        <div class="bx-row is-apart">
            <div class="bx-text" style="flex: 1 1 16rem"><h2 class="bx-head">{{ $t('helpers') }}</h2><p class="bx-quiet">{{ $t('helpers_help') }}</p></div>
            <div><x-button.primary type="button" wire:click="want" aria-expanded="{{ $makes && $changes === '' ? 'true' : 'false' }}">{{ $t('helper_new') }}</x-button.primary></div>
        </div>
        @if ($makes)
            <form class="bx-in bx-stack bxb-forms" wire:submit="save" wire:key="h-form-{{ $changes }}">
                @if ($changes === '')<x-form.input name="email" type="email" :label="$t('email')" placeholder=" " wire:model="email" maxlength="191" autocomplete="off" dir="ltr" />@else<strong><bdi dir="ltr">{{ $all[$changes]['email'] ?? '' }}</bdi></strong>@endif
                <div class="bx-stack is-close"><span>{{ $t('may') }}</span>
                    <span class="bxb-does">@foreach (Helpers::READY as $name => $areas)<button type="button" class="bx-link" wire:click="ready('{{ $name }}')">{{ $t("ready_$name") }}</button>@endforeach</span></div>
                <div class="bx-grid" style="--bx-min: 15rem; gap: .25rem 1.5rem">
                    @foreach (Helpers::AREAS as $area => $rights)
                        <label class="bxb-pick"><input type="checkbox" value="{{ $area }}" wire:model="may"> <span>{{ $t("may_$area") }}</span></label>
                    @endforeach
                </div>
                @error('may')<p role="alert" style="color: var(--color-error)">{{ $message }}</p>@enderror
                <div class="bx-row"><div><x-button.primary type="submit" wire:loading.attr="disabled" wire:target="save">{{ $t($changes === '' ? 'helper_go' : 'save') }}</x-button.primary></div><button type="button" class="bx-link" wire:click="$set('makes', false)">{{ $t('cancel') }}</button></div>
            </form>
        @endif
        @if (! $all)<p class="bx-quiet">{{ $t('helpers_none') }}</p>@else
        <ul class="bx-list">
            @foreach ($all as $id => $one)
                <li class="bxb-item" wire:key="h-{{ $id }}">
                    <div class="bxb-what"><strong><bdi dir="ltr">{{ $one['email'] }}</bdi></strong><br>
                        <span class="bx-quiet">{{ collect(array_keys(Helpers::AREAS))->map(fn ($area) => match (Helpers::has($one['may'], $area)) { 'all' => $t("may_$area"), 'some' => $t('may_part', ['what' => $t("may_$area")]), default => null })->filter()->implode(' · ') ?: $t('may_nothing') }}</span></div>
                    <span class="bxb-does"><button type="button" class="bx-link" wire:click="want('{{ $id }}')">{{ $t('change') }}</button><button type="button" class="bx-link is-hard" wire:click="remove('{{ $id }}')" wire:confirm="{{ $t('helper_ask', ['name' => $one['email']]) }}">{{ $t('remove') }}</button></span>
                </li>
            @endforeach
        </ul>
        @endif
    </section>
    @endif
</div>
