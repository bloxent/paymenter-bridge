@php
    use Illuminate\Support\{Number, Js};
    use Paymenter\Extensions\Servers\BloxentBridge\Livewire\Files;
    $t = fn (string $key, array $with = []): string => __("bxbridge::t.$key", $with);
    $steps = array_values(array_filter(explode('/', $at), 'strlen'));
@endphp
<div class="bx">
    @include('bxbridge::say')
    @if ($file !== null)
        <section class="bx-box bx-stack" wire:key="editor" x-data="{ dirty: false }" x-on:beforeunload.window="if (dirty) $event.preventDefault()" x-on:keydown.ctrl.s.prevent="$refs.save.querySelector('button').click()" x-on:keydown.meta.s.prevent="$refs.save.querySelector('button').click()">
            <div class="bx-row is-apart">
                <h2 class="bx-head"><bdi dir="ltr">{{ $file }}</bdi></h2>
                <button type="button" class="bx-link" x-on:click="if (! dirty || confirm({{ Js::from($t('leave_ask')) }})) $wire.leave()">{{ $t('to_folder') }}</button>
            </div>
            @if ($newer)
                <div class="bx-in bx-row is-apart" role="alert"><p class="bx-text">{{ $t('newer') }}</p>
                    <span class="bxb-does"><button type="button" class="bx-link" wire:click="save(true)" x-on:click="dirty = false">{{ $t('save_mine') }}</button><button type="button" class="bx-link" wire:click="edit({{ Js::from(basename($file)) }})" x-on:click="dirty = false">{{ $t('take_newer') }}</button></span></div>
            @endif
            <textarea class="bxb-code" dir="ltr" wire:model="text" wire:key="text-{{ $was }}" x-on:input="dirty = true" spellcheck="false" autocapitalize="off" autocomplete="off" aria-label="{{ $file }}"></textarea>
            <div class="bx-row" x-ref="save"><div><x-button.primary type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save" x-on:click="dirty = false">{{ $t('save') }}</x-button.primary></div><span class="bx-quiet">{{ $t('save_help') }}</span></div>
        </section>
    @else
        <section class="bx-box bx-stack" wire:key="folder" x-data="{ over: false, sends: false, said: '',
            async bring(list) {
                const files = [...list].slice(0, 50); if (! files.length || this.sends) return;
                this.sends = true; const sent = {};
                try {
                    const url = await $wire.bring(); if (! url) return;
                    for (const [at, one] of files.entries()) {
                        this.said = `${at + 1} / ${files.length}  ${one.name}`;
                        const form = new FormData(); form.append('files', one, one.name); sent[one.name] = one.size;
                        await fetch(url, { method: 'POST', mode: 'no-cors', body: form }).catch(() => {});
                    }
                    await $wire.arrived(sent);
                } finally { this.sends = false; this.said = ''; $refs.pick.value = ''; }
            } }" x-bind:class="over && 'bxb-drop'" x-on:dragover.prevent="over = true" x-on:dragleave.self="over = false" x-on:drop.prevent="over = false; bring($event.dataTransfer.files)">
            <div class="bx-row is-apart">
                <nav class="bxb-way" dir="ltr" aria-label="{{ $t('folder') }}">
                    <button type="button" class="bx-link" wire:click="go('/')">{{ $t('all_files') }}</button>
                    @foreach ($steps as $i => $step)
                        <span class="bx-quiet" aria-hidden="true">/</span><button type="button" class="bx-link" wire:click="go({{ Js::from('/'.implode('/', array_slice($steps, 0, $i + 1))) }})" @if ($loop->last) aria-current="page" @endif>{{ $step }}</button>
                    @endforeach
                </nav>
                <div class="bx-row">
                    <input type="file" multiple hidden x-ref="pick" x-on:change="bring($event.target.files)">
                    <div><x-button.primary type="button" x-on:click="$refs.pick.click()" x-bind:disabled="sends">{{ $t('upload') }}</x-button.primary></div>
                    <div><x-button.secondary type="button" wire:click="want('new')">{{ $t('new_file') }}</x-button.secondary></div>
                    <div><x-button.secondary type="button" wire:click="want('folder')">{{ $t('new_folder') }}</x-button.secondary></div>
                </div>
            </div>
            <p class="bx-in" role="status" x-show="sends" x-cloak><span>{{ $t('sending') }}</span> <bdi x-text="said"></bdi></p>
            @if ($asks)
                <form class="bx-in bx-stack bxb-forms" wire:submit="named" wire:key="asks-{{ $asks }}-{{ $old }}" x-init="$nextTick(() => $el.querySelector('input').focus())">
                    <x-form.input name="name" :label="$t($asks === 'name' ? 'new_name' : ($asks === 'new' ? 'name_file' : 'name_folder'))" placeholder=" " wire:model="name" maxlength="250" autocomplete="off" dir="ltr" />
                    <div class="bx-row"><div><x-button.primary type="submit">{{ $t($asks === 'name' ? 'save' : 'make') }}</x-button.primary></div><button type="button" class="bx-link" wire:click="want('')">{{ $t('cancel') }}</button></div>
                </form>
            @endif
            @if (count($all) > 12)
                <x-form.input name="find" :label="$t('find')" placeholder=" " wire:model.live.debounce.300ms="find" autocomplete="off" />
            @endif
            @if ($picked)
                <div class="bx-in bx-row is-apart"><span>{{ trans_choice('bxbridge::t.picked', count($picked)) }}</span>
                    <span class="bxb-does"><button type="button" class="bx-link" wire:click="pack">{{ $t('pack') }}</button><button type="button" class="bx-link is-hard" wire:click="remove" wire:confirm="{{ $t('remove_files_ask') }}">{{ $t('remove') }}</button></span></div>
            @endif
            @if ($silent)
                <p>{{ $t('silent_page') }}</p><button type="button" class="bx-link bx-fit" wire:click="again">{{ $t('try_again') }}</button>
            @elseif (! $all)
                <p class="bx-quiet">{{ $t('folder_empty') }}</p>
            @elseif (! $rows)
                <p class="bx-quiet">{{ $t('find_none') }}</p>
            @else
                <ul class="bx-list bxb-files" wire:loading.class="opacity-50" wire:target="go,again">
                    @foreach ($rows as $one)
                        @php($js = Js::from($one['name']))
                        <li class="bxb-file" wire:key="f-{{ md5($at.$one['name']) }}">
                            <input type="checkbox" value="{{ $one['name'] }}" wire:model.live="picked" aria-label="{{ $t('pick', ['name' => $one['name']]) }}">
                            <div class="bxb-name">
                                @if (! $one['file'])
                                    <button type="button" class="bx-link" wire:click="go({{ Js::from(rtrim($at, '/').'/'.$one['name']) }})"><bdi dir="ltr">{{ $one['name'] }}/</bdi></button>
                                @elseif (Files::editable($one))
                                    <button type="button" class="bx-link" wire:click="edit({{ $js }})"><bdi dir="ltr">{{ $one['name'] }}</bdi></button>
                                @else
                                    <bdi dir="ltr">{{ $one['name'] }}</bdi>
                                @endif
                                <br><small>@if ($one['file'])<bdi dir="ltr">{{ Number::fileSize($one['size'], maxPrecision: 1) }}</bdi> · @endif @include('bxbridge::time', ['at' => $one['at']])</small>
                            </div>
                            <div class="bxb-does">
                                @if ($one['file'])
                                    <button type="button" class="bx-link" wire:click="take({{ $js }})">{{ $t('download') }}</button>
                                    @if (Files::packed($one))<button type="button" class="bx-link" wire:click="unpack({{ $js }})">{{ $t('unpack') }}</button>@endif
                                    <button type="button" class="bx-link" wire:click="copy({{ $js }})">{{ $t('duplicate') }}</button>
                                @endif
                                <button type="button" class="bx-link" wire:click="want('name', {{ $js }})">{{ $t('rename') }}</button>
                                <button type="button" class="bx-link is-hard" wire:click="remove({{ $js }})" wire:confirm="{{ $t('remove_file_ask', ['name' => $one['name']]) }}">{{ $t('remove') }}</button>
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if ($more)<p class="bx-quiet">{{ $t('more_files', ['count' => $more]) }}</p>@endif
            @endif
            <button type="button" class="bx-link bx-fit" wire:click="way" aria-expanded="{{ $sftp ? 'true' : 'false' }}">{{ $t('sftp') }}</button>
            @if ($sftp)
                <dl class="bx-facts bx-in">
                    <div><dt>{{ $t('host') }}</dt><dd><bdi dir="ltr">sftp://{{ $sftp['host'] }}:{{ $sftp['port'] }}</bdi></dd></div>
                    <div><dt>{{ $t('user') }}</dt><dd>@if ($sftp['user'])<bdi dir="ltr">{{ $sftp['user'] }}</bdi>@else{{ $t('sftp_join') }}@endif</dd></div>
                    <div><dt>{{ $t('word') }}</dt><dd>{{ $t('sftp_word') }}</dd></div>
                </dl>
            @endif
        </section>
    @endif
</div>
