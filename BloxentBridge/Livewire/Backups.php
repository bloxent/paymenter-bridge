<?php

namespace Paymenter\Extensions\Servers\BloxentBridge\Livewire;

class Backups extends Page
{
    protected const string PART = 'backups';

    public string $name = '';

    public bool $makes = false;

    /** The one that is to be put back; asked with what happens to newer files. */
    public string $back = '';

    public bool $empty = false;

    public function make(): void
    {
        $this->validate(['name' => ['nullable', 'string', 'max:150']], attributes: ['name' => __('bxbridge::t.name_short')]);
        if ($this->does('backup_make', array_filter(['name' => trim($this->name)]), 'backup_runs', 30)) {
            $this->reset('name', 'makes');
        }
    }

    public function keep(string $id): void
    {
        $this->does('backup_lock', ['id' => self::key($id)]);
    }

    public function take(string $id): void
    {
        $url = $this->ask('backup_fetch', ['id' => self::key($id)], true)['attributes']['url'] ?? null;
        is_string($url) && $this->redirect($url);
    }

    public function choose(string $id = ''): void
    {
        [$this->back, $this->empty] = [$id === '' || $this->back === $id ? '' : self::key($id), false];
    }

    public function restore(): void
    {
        if ($this->does('backup_back', ['id' => self::key($this->back), 'truncate' => $this->empty], 'backup_back', 30)) {
            $this->choose();
        }
    }

    public function remove(string $id): void
    {
        $this->does('backup_end', ['id' => self::key($id)], 'removed', 30);
    }

    public function render()
    {
        $row = $this->row();
        $said = $this->ask('backups', ['per_page' => 50]);
        $all = collect(self::rows($said))->sortByDesc('created_at')->values()->all();

        return view('bxbridge::backups', ['all' => $all, 'used' => (int) ($said['meta']['backup_count'] ?? count($all)), 'most' => (int) ($row->there['most']['backups'] ?? 0), 'grows' => $row->service->upgradable, 'runs' => collect($all)->contains(fn (array $one): bool => $one['completed_at'] === null)]);
    }
}
