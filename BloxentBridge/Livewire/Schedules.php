<?php

namespace Paymenter\Extensions\Servers\BloxentBridge\Livewire;

use Livewire\Attributes\Locked;

/** Things the server does by itself. People choose a day and a time; the five fields behind it stay possible for whoever knows them. */
class Schedules extends Page
{
    protected const string PART = 'schedules';

    public const array DOES = ['restart', 'start', 'stop', 'backup', 'command'];

    public const array WHEN = ['day', 'week', 'hour', 'minutes', 'own'];

    public bool $makes = false;

    #[Locked]
    public int $changes = 0;

    public string $name = '';

    public string $when = 'day';

    public string $time = '04:00';

    public string $day = '1';

    public string $every = '30';

    public string $own = '0 4 * * *';

    public bool $only = true;

    public string $does = 'restart';

    public string $line = '';

    public string $wait = '0';

    #[Locked]
    public int $adds = 0;

    /** @var array<int, array<string, mixed>> */
    #[Locked]
    public array $all = [];

    protected function begin(): void
    {
        $this->look();
    }

    private function look(): void
    {
        $said = $this->ask('schedules');
        $said === null || $this->all = collect(self::rows($said))->map(fn (array $one): array => [
            'id' => (int) $one['id'], 'name' => (string) $one['name'], 'cron' => array_map('strval', array_values([$one['cron']['minute'], $one['cron']['hour'], $one['cron']['day_of_month'], $one['cron']['month'], $one['cron']['day_of_week']])),
            'on' => (bool) $one['is_active'], 'runs' => (bool) $one['is_processing'], 'only' => (bool) $one['only_when_online'], 'next' => $one['next_run_at'], 'last' => $one['last_run_at'],
            'tasks' => collect($one['relationships']['tasks']['data'] ?? [])->pluck('attributes')->sortBy('sequence_id')->map(fn (array $task): array => ['id' => (int) $task['id'], 'action' => (string) $task['action'], 'payload' => (string) $task['payload'], 'wait' => (int) $task['time_offset']])->values()->all(),
        ])->keyBy('id')->all();
    }

    public function again(): void
    {
        $this->look();
    }

    /** @return list<string> minute, hour, day of month, month, day of week */
    private function cron(): array
    {
        [$hour, $minute] = array_map('strval', array_map('intval', explode(':', $this->time) + [0, 0]));

        return match ($this->when) {
            'day' => [$minute, $hour, '*', '*', '*'],
            'week' => [$minute, $hour, '*', '*', (string) (int) $this->day],
            'hour' => [$minute, '*', '*', '*', '*'],
            'minutes' => ['*/'.(int) $this->every, '*', '*', '*', '*'],
            default => preg_split('/\s+/', trim($this->own)) ?: [],
        };
    }

    /** The other way round, for showing and changing. @param list<string> $cron @return array{string, array<string, string>} */
    public static function told(array $cron): array
    {
        [$m, $h, $dom, $mon, $dow] = $cron + array_fill(0, 5, '*');
        $plain = fn (string $one, int $most): bool => ctype_digit($one) && (int) $one <= $most;
        $time = sprintf('%02d:%02d', (int) $h, (int) $m);
        if ($dom === '*' && $mon === '*' && $plain($m, 59)) {
            if ($plain($h, 23)) {
                return $dow === '*' ? ['day', ['time' => $time]] : ($plain($dow, 7) ? ['week', ['time' => $time, 'day' => (string) ((int) $dow % 7)]] : ['own', ['own' => implode(' ', $cron)]]);
            }
            if ($h === '*' && $dow === '*') {
                return ['hour', ['time' => sprintf('00:%02d', (int) $m)]];
            }
        }
        if ([$h, $dom, $mon, $dow] === ['*', '*', '*', '*'] && preg_match('~^\*/(5|10|15|20|30)$~', $m, $is)) {
            return ['minutes', ['every' => $is[1]]];
        }

        return ['own', ['own' => implode(' ', $cron)]];
    }

    public function want(int $id = 0): void
    {
        $this->resetValidation();
        $this->reset('name', 'when', 'time', 'day', 'every', 'own', 'only', 'does', 'line', 'wait', 'adds');
        if ($id) {
            $one = $this->all[$id] ?? abort(404);
            [$this->when, $with] = self::told($one['cron']);
            $this->fill($with + ['name' => $one['name'], 'only' => $one['only']]);
        }
        $this->makes = ! $this->makes || $this->changes !== $id;
        $this->changes = $id;
    }

    /** @return array<string, mixed> */
    private function task(): array
    {
        return match ($this->does) {
            'command' => ['action' => 'command', 'payload' => trim($this->line)],
            'backup' => ['action' => 'backup', 'payload' => ''],
            default => ['action' => 'power', 'payload' => $this->does],
        } + ['time_offset' => (int) $this->wait, 'continue_on_failure' => false];
    }

    /** Whoever took the console out of the shop does not want commands from here, not by a schedule either. @return list<string> */
    private function may(): array
    {
        return $this->row()->line()->on('console') ? self::DOES : array_values(array_diff(self::DOES, ['command']));
    }

    /** One of ours, and nothing in it that may not be sent from the shop. @return array<string, mixed> */
    private function runs(int $id): array
    {
        $one = $this->all[$id] ?? abort(404);
        abort_if(! in_array('command', $this->may(), true) && in_array('command', array_column($one['tasks'], 'action'), true), 403);

        return $one;
    }

    /** @return array<string, mixed> */
    private function taskRules(): array
    {
        return ['does' => ['required', 'in:'.implode(',', $this->may())], 'line' => ['required_if:does,command', 'nullable', 'string', 'max:500', 'not_regex:/[\r\n\0]/'], 'wait' => ['required', 'integer', 'min:0', 'max:900']];
    }

    public function save(): void
    {
        $t = fn (string $key): string => __("bxbridge::t.$key");
        $this->validate([
            'name' => ['required', 'string', 'max:150'], 'when' => ['required', 'in:'.implode(',', self::WHEN)], 'time' => ['required', 'date_format:H:i'], 'day' => ['required', 'in:0,1,2,3,4,5,6'], 'every' => ['required', 'in:5,10,15,20,30'],
            'own' => ['required_if:when,own', 'string', 'max:120', ...($this->when === 'own' ? ['regex:~^\s*[\d*/,\-]+(\s+[\dA-Za-z*/,\-#L?]+){4}\s*$~'] : [])],
        ] + ($this->changes ? [] : $this->taskRules()), attributes: ['name' => $t('name_short'), 'time' => $t('time'), 'own' => $t('when_own'), 'line' => $t('does_command'), 'wait' => $t('wait')]);
        [$minute, $hour, $dom, $month, $dow] = $this->cron();
        $with = ['name' => trim($this->name), 'minute' => $minute, 'hour' => $hour, 'day_of_month' => $dom, 'month' => $month, 'day_of_week' => $dow, 'only_when_online' => $this->only];
        if ($this->changes) {
            $good = $this->does('schedule_change', ['id' => $this->changes, 'is_active' => $this->runs($this->changes)['on']] + $with, 'saved');
        } else {
            $made = $this->ask('schedule_make', ['is_active' => true] + $with, true);
            $good = $made !== null;
            $id = (int) ($made['attributes']['id'] ?? 0);
            // One without anything to do would only look as if it worked.
            if ($good && ! $this->does('task_make', ['id' => $id] + $this->task(), 'made')) {
                $this->ask('schedule_end', ['id' => $id], true);
                $good = false;
            }
        }
        if ($good) {
            $this->makes = false;
            $this->look();
        }
    }

    public function turn(int $id): void
    {
        // Turning off is always possible.
        $one = ($this->all[$id]['on'] ?? false) ? $this->all[$id] : $this->runs($id);
        [$minute, $hour, $dom, $month, $dow] = $one['cron'];
        $this->does('schedule_change', ['id' => $id, 'name' => $one['name'], 'is_active' => ! $one['on'], 'minute' => $minute, 'hour' => $hour, 'day_of_month' => $dom, 'month' => $month, 'day_of_week' => $dow, 'only_when_online' => $one['only']]) && $this->look();
    }

    public function run(int $id): void
    {
        $this->does('schedule_run', ['id' => $this->runs($id)['id']], 'runs_now') && $this->look();
    }

    public function remove(int $id): void
    {
        $this->does('schedule_end', ['id' => ($this->all[$id] ?? abort(404))['id']], 'removed') && $this->look();
    }

    public function more(int $id): void
    {
        $this->resetValidation();
        $this->reset('does', 'line', 'wait', 'makes');
        $this->adds = $this->adds === $id ? 0 : ($this->all[$id] ?? abort(404))['id'];
    }

    public function add(): void
    {
        $this->validate($this->taskRules(), attributes: ['line' => __('bxbridge::t.does_command'), 'wait' => __('bxbridge::t.wait')]);
        if ($this->does('task_make', ['id' => $this->runs($this->adds)['id']] + $this->task(), 'made')) {
            $this->adds = 0;
            $this->look();
        }
    }

    public function drop(int $id, int $task): void
    {
        abort_unless(collect($this->all[$id]['tasks'] ?? [])->contains('id', $task), 404);
        $this->does('task_end', ['id' => $id, 'task' => $task], 'removed') && $this->look();
    }

    public function render()
    {
        return view('bxbridge::schedules', ['zone' => (string) ($this->row()->there['zone'] ?? 'UTC'), 'can' => $this->may()]);
    }
}
