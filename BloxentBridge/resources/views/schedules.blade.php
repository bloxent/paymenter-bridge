@php
    use Paymenter\Extensions\Servers\BloxentBridge\Livewire\Schedules;
    $t = fn (string $key, array $with = []): string => __("bxbridge::t.$key", $with);
    $days = fn (string $day): string => \Illuminate\Support\Carbon::create(2024, 9, 1)->addDays((int) $day)->locale(app()->getLocale())->dayName;
    $says = function (array $cron) use ($t, $days): string {
        [$when, $with] = Schedules::told($cron);
        return match ($when) {
            'day' => $t('says_day', ['time' => $with['time']]), 'week' => $t('says_week', ['time' => $with['time'], 'day' => $days($with['day'])]),
            'hour' => $t('says_hour', ['minute' => substr($with['time'], 3)]), 'minutes' => $t('says_minutes', ['count' => $with['every']]), default => $with['own'],
        };
    };
@endphp
<div class="bx" @if (collect($all)->contains('runs', true)) wire:poll.5s="again" @endif>
    @include('bxbridge::say')
    @if ($silent) @include('bxbridge::silent') @else
    <section class="bx-box bx-stack">
        <div class="bx-row is-apart">
            <div class="bx-text" style="flex: 1 1 16rem"><h2 class="bx-head">{{ $t('schedules') }}</h2><p class="bx-quiet">{{ $t('schedules_help', ['zone' => $zone]) }}</p></div>
            <div><x-button.primary type="button" wire:click="want" aria-expanded="{{ $makes && ! $changes ? 'true' : 'false' }}">{{ $t('schedule_new') }}</x-button.primary></div>
        </div>
        @if ($makes)
            <form class="bx-in bx-stack bxb-forms" wire:submit="save" wire:key="s-form-{{ $changes }}">
                <div class="bx-grid">
                    <x-form.input name="name" :label="$t('name_short')" placeholder=" " wire:model="name" maxlength="150" autocomplete="off" />
                    <x-form.select name="when" :label="$t('when')" wire:model.live="when">@foreach (Schedules::WHEN as $one)<option value="{{ $one }}">{{ $t("when_$one") }}</option>@endforeach</x-form.select>
                    @if ($when === 'week')<x-form.select name="day" :label="$t('day')" wire:model="day">@foreach ([1, 2, 3, 4, 5, 6, 0] as $one)<option value="{{ $one }}">{{ $days((string) $one) }}</option>@endforeach</x-form.select>@endif
                    @if (in_array($when, ['day', 'week', 'hour'], true))<x-form.input name="time" type="time" :label="$t($when === 'hour' ? 'time_hour' : 'time')" placeholder=" " wire:model="time" />@endif
                    @if ($when === 'minutes')<x-form.select name="every" :label="$t('every')" wire:model="every">@foreach ([5, 10, 15, 20, 30] as $one)<option value="{{ $one }}">{{ $one }}</option>@endforeach</x-form.select>@endif
                    @if ($when === 'own')<x-form.input name="own" :label="$t('when_own')" placeholder="0 4 * * *" wire:model="own" maxlength="120" autocomplete="off" dir="ltr" />@endif
                </div>
                @if (! $changes) @include('bxbridge::task') @endif
                <label class="bxb-pick"><input type="checkbox" wire:model="only"> <span>{{ $t('only_online') }}</span></label>
                <div class="bx-row"><div><x-button.primary type="submit" wire:loading.attr="disabled" wire:target="save">{{ $t($changes ? 'save' : 'make') }}</x-button.primary></div><button type="button" class="bx-link" wire:click="$set('makes', false)">{{ $t('cancel') }}</button></div>
            </form>
        @endif
        @if (! $all)<p class="bx-quiet">{{ $t('schedules_none') }}</p>@else
        <ul class="bx-list">
            @foreach ($all as $id => $one)
                @php($sent = in_array('command', $can, true) || ! in_array('command', array_column($one['tasks'], 'action'), true))
                <li class="bx-stack" wire:key="s-{{ $id }}">
                    <div class="bxb-item">
                        <div class="bxb-what"><strong><bdi>{{ $one['name'] }}</bdi></strong> <span class="bx-quiet">{{ $says($one['cron']) }}</span><br>
                            <span class="bx-state {{ $one['runs'] ? 'is-wait' : ($one['on'] ? 'is-good' : '') }}">{{ $t($one['runs'] ? 'schedule_runs' : ($one['on'] ? 'on' : 'off')) }}</span>
                            @if ($one['on'] && $one['next'])<span class="bx-quiet"> · {{ $t('next') }} @include('bxbridge::time', ['at' => $one['next']])</span>@endif
                        </div>
                        <span class="bxb-does">
                            @if ($sent)<button type="button" class="bx-link" wire:click="run({{ $id }})">{{ $t('run_now') }}</button>@endif
                            @if ($sent || $one['on'])<button type="button" class="bx-link" wire:click="turn({{ $id }})">{{ $t($one['on'] ? 'turn_off' : 'turn_on') }}</button>@endif
                            @if ($sent)<button type="button" class="bx-link" wire:click="want({{ $id }})">{{ $t('change') }}</button>@endif
                            <button type="button" class="bx-link is-hard" wire:click="remove({{ $id }})" wire:confirm="{{ $t('schedule_ask', ['name' => $one['name']]) }}">{{ $t('remove') }}</button>
                        </span>
                    </div>
                    <ol class="bx-in bxb-tasks">
                        @foreach ($one['tasks'] as $task)
                            <li class="bxb-item" wire:key="t-{{ $task['id'] }}"><span class="bxb-what">{{ $task['action'] === 'command' ? $t('does_command').':' : $t('does_'.($task['action'] === 'backup' ? 'backup' : ($task['payload'] === 'kill' ? 'kill' : $task['payload']))) }}@if ($task['action'] === 'command') <bdi dir="ltr">{{ $task['payload'] }}</bdi>@endif @if ($task['wait'])<span class="bx-quiet"> · {{ $t('after', ['count' => $task['wait']]) }}</span>@endif</span>
                                @if (count($one['tasks']) > 1)<span class="bxb-does"><button type="button" class="bx-link is-hard" wire:click="drop({{ $id }}, {{ $task['id'] }})">{{ $t('remove') }}</button></span>@endif</li>
                        @endforeach
                        @if ($sent && count($one['tasks']) < 10)<li><button type="button" class="bx-link" wire:click="more({{ $id }})" aria-expanded="{{ $adds === $id ? 'true' : 'false' }}">{{ $t('step_new') }}</button></li>@endif
                    </ol>
                    @if ($adds === $id)
                        <form class="bx-in bx-stack bxb-forms" wire:submit="add">@include('bxbridge::task', ['step' => true])
                            <div class="bx-row"><div><x-button.primary type="submit" wire:loading.attr="disabled" wire:target="add">{{ $t('make') }}</x-button.primary></div><button type="button" class="bx-link" wire:click="more({{ $id }})">{{ $t('cancel') }}</button></div></form>
                    @endif
                </li>
            @endforeach
        </ul>
        @endif
    </section>
    @endif
</div>
