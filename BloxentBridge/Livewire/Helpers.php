<?php

namespace Paymenter\Extensions\Servers\BloxentBridge\Livewire;

use Livewire\Attributes\Locked;

/** People who may help on this server. Rights are chosen as whole areas; single rights somebody gave in the panel stay as they are. */
class Helpers extends Page
{
    protected const string PART = 'helpers';

    public const array AREAS = [
        'console' => ['control.console'],
        'power' => ['control.start', 'control.stop', 'control.restart'],
        'files' => ['file.create', 'file.read', 'file.read-content', 'file.update', 'file.delete', 'file.archive', 'file.sftp'],
        'databases' => ['database.create', 'database.read', 'database.update', 'database.delete', 'database.view_password'],
        'backups' => ['backup.create', 'backup.read', 'backup.delete', 'backup.download', 'backup.restore'],
        'schedules' => ['schedule.create', 'schedule.read', 'schedule.update', 'schedule.delete'],
        'settings' => ['startup.read', 'startup.update', 'startup.docker-image', 'settings.rename', 'settings.reinstall', 'activity.read'],
        'helpers' => ['user.create', 'user.read', 'user.update', 'user.delete'],
    ];

    /** Ready choices, so that nobody has to think about every area. */
    public const array READY = ['look' => ['console'], 'run' => ['console', 'power'], 'build' => ['console', 'power', 'files', 'databases', 'backups', 'schedules', 'settings'], 'all' => ['console', 'power', 'files', 'databases', 'backups', 'schedules', 'settings', 'helpers']];

    public bool $makes = false;

    #[Locked]
    public string $changes = '';

    public string $email = '';

    /** @var list<string> */
    public array $may = ['console', 'power'];

    /** @var array<string, array<string, mixed>> */
    #[Locked]
    public array $all = [];

    protected function begin(): void
    {
        $this->look();
    }

    private function look(): void
    {
        $said = $this->ask('helpers');
        $said === null || $this->all = collect(self::rows($said))->map(fn (array $one): array => ['id' => (string) $one['uuid'], 'name' => (string) $one['username'], 'email' => (string) $one['email'], 'may' => array_values((array) $one['permissions'])])->keyBy('id')->all();
    }

    public function again(): void
    {
        $this->look();
    }

    /** all, some or none. @param list<string> $may */
    public static function has(array $may, string $area): string
    {
        $is = count(array_intersect(self::AREAS[$area], $may));

        return $is === 0 ? 'none' : ($is === count(self::AREAS[$area]) ? 'all' : 'some');
    }

    public function want(string $id = ''): void
    {
        $this->resetValidation();
        $this->makes = ! $this->makes || $this->changes !== $id;
        [$this->changes, $this->email, $this->may] = [$id, '', ['console', 'power']];
        if ($id !== '') {
            $one = $this->all[$id] ?? abort(404);
            $this->may = array_values(array_filter(array_keys(self::AREAS), fn (string $area): bool => self::has($one['may'], $area) !== 'none'));
        }
    }

    public function ready(string $name): void
    {
        $this->may = self::READY[$name] ?? abort(404);
    }

    public function save(): void
    {
        $this->validate(['may' => ['required', 'array', 'min:1'], 'may.*' => ['in:'.implode(',', array_keys(self::AREAS))]] + ($this->changes === '' ? ['email' => ['required', 'email', 'max:191']] : []), ['may.required' => __('bxbridge::t.may_none')], ['email' => __('bxbridge::t.email')]);
        $had = $this->changes === '' ? [] : ($this->all[$this->changes] ?? abort(404))['may'];
        $gives = [];
        foreach (self::AREAS as $area => $rights) {
            if (in_array($area, $this->may, true)) {
                // An area that was given in part stays as it was, until somebody takes it away and gives it again.
                $gives = [...$gives, ...(self::has($had, $area) === 'some' ? array_intersect($rights, $had) : $rights)];
            }
        }
        // Rights we do not know, from the panel or an extension of it, are not lost by a change here.
        $gives = array_values(array_unique([...$gives, ...array_diff($had, array_merge(...array_values(self::AREAS)))]));
        $good = $this->changes === '' ? $this->does('helper_make', ['email' => trim($this->email), 'permissions' => $gives], 'helper_made') : $this->does('helper_change', ['id' => $this->changes, 'permissions' => $gives], 'saved');
        if ($good) {
            $this->makes = false;
            $this->look();
        }
    }

    public function remove(string $id): void
    {
        $this->does('helper_end', ['id' => ($this->all[$id] ?? abort(404))['id']], 'removed') && $this->look();
    }

    public function render()
    {
        $this->row();

        return view('bxbridge::helpers');
    }
}
