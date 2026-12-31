<?php

namespace Paymenter\Extensions\Servers\BloxentBridge\Livewire;

use Livewire\Attributes\Locked;
use Paymenter\Extensions\Servers\BloxentBridge\Keeper;

/** Name, values of the game, its base image, and installing it again. */
class Settings extends Page
{
    protected const string PART = 'settings';

    public string $name = '';

    /** @var array<string, string> */
    public array $values = [];

    public string $image = '';

    /** @var list<array<string, mixed>> */
    #[Locked]
    public array $all = [];

    /** @var array<string, string> */
    #[Locked]
    public array $images = [];

    protected function begin(): void
    {
        $this->look();
    }

    private function look(): void
    {
        $server = $this->ask('whole')['attributes'] ?? null;
        $startup = $server === null ? null : $this->ask('startup');
        if ($startup === null) {
            return;
        }
        $this->name = (string) $server['name'];
        $this->images = array_map('strval', $startup['meta']['docker_images'] ?? []);
        // One the owner of the panel set by hand is not in the list, and cannot be chosen again.
        $this->image = (string) (array_search($server['docker_image'], $this->images, true) ?: '');
        $this->all = array_map(fn (array $one): array => ['key' => (string) $one['env_variable'], 'name' => (string) $one['name'], 'about' => (string) $one['description'], 'may' => (bool) $one['is_editable'], 'rules' => (string) $one['rules'], 'start' => (string) $one['default_value'], 'is' => (string) ($one['server_value'] ?? $one['default_value'])], self::rows($startup));
        $this->values = array_column($this->all, 'is', 'key');
    }

    public function again(): void
    {
        $this->look();
    }

    public function rename(): void
    {
        $this->validate(['name' => ['required', 'string', 'max:60', 'not_regex:/[\r\n\0]/']], attributes: ['name' => __('bxbridge::t.name')]);
        if ($this->does('name', ['name' => trim($this->name)], 'saved')) {
            $row = $this->row();
            $row->update(['there' => ['name' => trim($this->name)] + ($row->there ?? [])]);
            Keeper::forget($row);
        }
    }

    /** A switch, a list or text, by the rules of the game. @return array{string, list<string>} */
    public static function kind(string $rules): array
    {
        $rules = explode('|', $rules);
        if (in_array('boolean', $rules, true) || in_array('in:0,1', $rules, true) || in_array('in:1,0', $rules, true)) {
            return ['switch', ['0', '1']];
        }
        foreach ($rules as $one) {
            if (str_starts_with($one, 'in:')) {
                return ['list', str_getcsv(substr($one, 3), ',', '"', '')];
            }
        }

        return ['text', []];
    }

    public function put(string $key): void
    {
        $at = array_search($key, array_column($this->all, 'key'), true);
        abort_if($at === false || ! $this->all[$at]['may'], 403);
        $value = $this->values[$key] ?? '';
        $value = is_bool($value) ? (string) (int) $value : trim((string) $value);
        if ($value === $this->all[$at]['is'] || strlen($value) > 2000) {
            return;
        }
        if ($this->does('startup_set', ['key' => $key, 'value' => $value], 'saved_start')) {
            $this->all[$at]['is'] = $this->values[$key] = $value;
        }
    }

    public function updatedImage(string $value): void
    {
        isset($this->images[$value]) ? $this->does('image', ['docker_image' => $this->images[$value]], 'saved_start') : $this->look();
    }

    public function install(): void
    {
        if ($this->does('again', [], 'installs_again')) {
            Keeper::forget($this->row());
        }
    }

    public function render()
    {
        $this->row();

        return view('bxbridge::settings');
    }
}
