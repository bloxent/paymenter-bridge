{{-- What is done: the same fields for a new schedule and for one more step. --}}
<div class="bx-grid">
    <x-form.select name="does" :label="$t('what')" wire:model.live="does">@foreach ($can as $one)<option value="{{ $one }}">{{ $t("does_$one") }}</option>@endforeach</x-form.select>
    @if ($does === 'command')<x-form.input name="line" :label="$t('does_command')" placeholder="say ..." wire:model="line" maxlength="500" autocomplete="off" dir="ltr" />@endif
    @if ($step ?? false)<x-form.input name="wait" type="number" :label="$t('wait')" placeholder="0" wire:model="wait" min="0" max="900" />@endif
</div>
