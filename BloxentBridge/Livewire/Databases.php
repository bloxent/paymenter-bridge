<?php

namespace Paymenter\Extensions\Servers\BloxentBridge\Livewire;

class Databases extends Page
{
    protected const string PART = 'databases';

    public string $name = '';

    public string $from = '%';

    public bool $makes = false;

    /** The one whose password is shown. It is only sent to the browser when somebody asks for it. */
    public string $shown = '';

    public function make(): void
    {
        $this->validate(['name' => ['required', 'string', 'min:3', 'max:48', 'regex:/^\w+$/'], 'from' => ['required', 'string', 'max:60', 'regex:/^[\w.%\/:-]+$/']], attributes: ['name' => __('bxbridge::t.name_short'), 'from' => __('bxbridge::t.from')]);
        if ($this->does('database_make', ['database' => $this->name, 'remote' => $this->from], 'made', 30)) {
            $this->reset('name', 'from', 'makes');
        }
    }

    public function show(string $id): void
    {
        $this->shown = $this->shown === $id ? '' : self::key($id);
    }

    public function renew(string $id): void
    {
        $this->does('database_word', ['id' => self::key($id)], 'word_new', 30) && $this->shown = $id;
    }

    public function remove(string $id): void
    {
        $this->does('database_end', ['id' => self::key($id)], 'removed', 30);
    }

    public function render()
    {
        $row = $this->row();
        $all = array_map(function (array $one): array {
            $word = $one['relationships']['password']['attributes']['password'] ?? null;

            return ['id' => (string) $one['id'], 'name' => $one['name'], 'user' => $one['username'], 'from' => $one['connections_from'], 'host' => $one['host']['address'].':'.$one['host']['port'], 'word' => $this->shown === (string) $one['id'] ? $word : null];
        }, self::rows($this->ask('databases', ['include' => 'password'])));

        return view('bxbridge::databases', ['all' => $all, 'most' => (int) ($row->there['most']['databases'] ?? 0), 'grows' => $row->service->upgradable]);
    }
}
