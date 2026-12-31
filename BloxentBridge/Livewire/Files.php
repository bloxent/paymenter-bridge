<?php

namespace Paymenter\Extensions\Servers\BloxentBridge\Livewire;

use Livewire\Attributes\Locked;

/** Files and folders, with a text editor. Big things go straight between the browser and the machine, with a link that holds for minutes. */
class Files extends Page
{
    protected const string PART = 'files';

    private const int SHOWN = 300;

    #[Locked]
    public string $at = '/';

    public string $find = '';

    /** @var list<string> */
    public array $picked = [];

    #[Locked]
    public ?string $file = null;

    public string $text = '';

    /** What the file was when it was opened: a save never writes over something newer without a question. */
    #[Locked]
    public string $was = '';

    /** Lines end as they did before, also in files made on Windows. */
    #[Locked]
    public bool $wide = false;

    #[Locked]
    public bool $newer = false;

    /** new, folder, name or null. */
    #[Locked]
    public ?string $asks = null;

    #[Locked]
    public string $old = '';

    public string $name = '';

    /** @var list<array<string, mixed>> */
    #[Locked]
    public array $all = [];

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $sftp = null;

    protected function begin(): void
    {
        $this->look();
    }

    private static function clean(string $path): string
    {
        $out = [];
        foreach (explode('/', $path) as $one) {
            abort_if($one === '..' || str_contains($one, "\0"), 404);
            $one !== '' && $one !== '.' && $out[] = $one;
        }

        return '/'.implode('/', $out);
    }

    private function path(string $name): string
    {
        return self::clean($this->at.'/'.$name);
    }

    /** Names come back from the browser: only what is really in this folder counts. */
    private function here(string $name): array
    {
        return collect($this->all)->firstWhere('name', $name) ?? abort(404);
    }

    private function look(): void
    {
        $said = $this->ask('files', ['directory' => $this->at]);
        if ($said === null) {
            return;
        }
        $this->all = collect(self::rows($said))->map(fn (array $one): array => ['name' => (string) $one['name'], 'file' => (bool) $one['is_file'], 'size' => (int) $one['size'], 'type' => (string) $one['mimetype'], 'at' => $one['modified_at']])
            ->sort(fn (array $a, array $b): int => [$a['file'], mb_strtolower($a['name'])] <=> [$b['file'], mb_strtolower($b['name'])])->values()->all();
        $this->picked = array_values(array_intersect($this->picked, array_column($this->all, 'name')));
    }

    public function again(): void
    {
        $this->look();
    }

    public function go(string $path): void
    {
        [$this->at, $this->find, $this->picked, $this->asks] = [self::clean($path), '', [], null];
        $this->look();
    }

    public static function editable(array $one): bool
    {
        return $one['file'] && $one['size'] <= 1_048_576 && (preg_match('~^(text/|application/(json|javascript|x-(sh|yaml|perl|php|httpd-php)|xml|toml|yaml)|inode/x-empty)~', $one['type']) || preg_match('/\.(txt|log|cfg|conf|config|ini|json5?|ya?ml|toml|properties|xml|sh|bat|lua|js|ts|py|sk|csv|md|env|mcmeta|cs|sma|vdf|acf|sql|html|css|gitignore)$/i', $one['name']));
    }

    public static function packed(array $one): bool
    {
        return $one['file'] && preg_match('/\.(zip|tar|tar\.gz|tgz|tar\.bz2|tar\.xz|rar|7z|gz)$/i', $one['name']);
    }

    public function edit(string $name): void
    {
        $one = $this->here($name);
        abort_unless(self::editable($one), 403);
        $said = $this->ask('read', ['file' => $this->path($name)]);
        if ($said === null) {
            return;
        }
        if (! ($said['plain'] ?? false)) {
            $this->notify(__('bxbridge::t.not_text'), 'error');

            return;
        }
        $text = (string) base64_decode($said['text']);
        [$this->file, $this->was, $this->newer, $this->asks, $this->wide] = [$this->path($name), hash('sha256', $text), false, null, str_contains($text, "\r\n")];
        $this->text = str_replace("\r\n", "\n", $text);
    }

    public function save(bool $over = false): void
    {
        abort_if($this->file === null, 404);
        $text = str_replace("\r\n", "\n", $this->text);
        $text = $this->wide ? str_replace("\n", "\r\n", $text) : $text;
        if (strlen($text) > 1_048_576) {
            $this->notify(__('bxbridge::t.too_big'), 'error');

            return;
        }
        if (! $over) {
            $now = $this->ask('read', ['file' => $this->file], true);
            if ($now === null) {
                return;
            }
            if (hash('sha256', (string) base64_decode($now['text'])) !== $this->was) {
                $this->newer = true;

                return;
            }
        }
        if ($this->does('write', ['file' => $this->file, 'text' => base64_encode($text)], 'saved')) {
            [$this->was, $this->newer] = [hash('sha256', $text), false];
        }
    }

    public function leave(): void
    {
        [$this->file, $this->text, $this->was, $this->newer] = [null, '', '', false];
        $this->look();
    }

    public function want(string $what, string $name = ''): void
    {
        abort_unless(in_array($what, ['new', 'folder', 'name', ''], true), 404);
        $what === 'name' && $this->here($name);
        [$this->asks, $this->old, $this->name] = [$what ?: null, $name, $name];
        $this->resetValidation();
    }

    public function named(): void
    {
        $this->resetValidation();
        $name = trim($this->name);
        if ($name === '' || strlen($name) > 250 || preg_match('~[/\\\\\x00-\x1f]~', $name) || in_array($name, ['.', '..'], true)) {
            $this->addError('name', __('bxbridge::t.bad_name'));

            return;
        }
        if ($name !== $this->old && in_array($name, array_column($this->all, 'name'), true)) {
            $this->addError('name', __('bxbridge::t.there_already'));

            return;
        }
        $good = match ($this->asks) {
            'new' => $this->does('write', ['file' => $this->path($name), 'text' => ''], 'made'),
            'folder' => $this->does('folder', ['root' => $this->at, 'name' => $name], 'made'),
            'name' => $name === $this->old || $this->does('rename', ['root' => $this->at, 'files' => [['from' => $this->old, 'to' => $name]]], 'saved'),
            default => false,
        };
        if ($good) {
            $new = $this->asks === 'new';
            $this->asks = null;
            $this->look();
            $new && collect($this->all)->contains('name', $name) && $this->edit($name);
        }
    }

    public function copy(string $name): void
    {
        $this->here($name);
        $this->does('copy', ['location' => $this->path($name)], 'copied_file') && $this->look();
    }

    /** @return list<string> */
    private function chosen(): array
    {
        return array_values(array_intersect(array_column($this->all, 'name'), $this->picked));
    }

    public function remove(string $name = ''): void
    {
        $names = $name === '' ? $this->chosen() : [$this->here($name)['name']];
        if ($names && $this->does('delete', ['root' => $this->at, 'files' => $names], 'removed')) {
            $this->picked = [];
            $this->look();
        }
    }

    public function pack(): void
    {
        if (($names = $this->chosen()) && $this->does('pack', ['root' => $this->at, 'files' => $names], 'made', 60)) {
            $this->picked = [];
            $this->look();
        }
    }

    public function unpack(string $name): void
    {
        abort_unless(self::packed($this->here($name)), 403);
        $this->does('unpack', ['root' => $this->at, 'file' => $name], 'unpacked', 60) && $this->look();
    }

    public function take(string $name): void
    {
        abort_unless($this->here($name)['file'], 404);
        $said = $this->ask('fetch', ['file' => $this->path($name)], true);
        isset($said['attributes']['url']) && $this->redirect($said['attributes']['url']);
    }

    /** Where the browser may send files to. The machine only lets this one server in, for a few minutes. */
    public function bring(): ?string
    {
        $url = $this->ask('bring', [], true)['attributes']['url'] ?? null;

        return is_string($url) ? $url.'&directory='.rawurlencode($this->at) : null;
    }

    /**
     * The browser may not read the answer of the machine, so the shop looks itself what arrived.
     *
     * @param  array<string, int>  $sent
     */
    public function arrived(array $sent): void
    {
        $this->look();
        $there = array_column($this->all, 'size', 'name');
        $lost = array_filter(array_slice($sent, 0, 100, true), fn (mixed $size, string|int $name): bool => ($there[$name] ?? null) !== (int) $size, ARRAY_FILTER_USE_BOTH);
        $this->notify(__($lost ? 'bxbridge::t.not_arrived' : 'bxbridge::t.arrived', ['name' => implode(', ', array_slice(array_map('strval', array_keys($lost)), 0, 3))]), $lost ? 'error' : 'success');
    }

    public function way(): void
    {
        $this->sftp = $this->sftp === null ? $this->ask('sftp') : null;
    }

    public function render()
    {
        $this->row();
        $rows = $this->find === '' ? $this->all : array_values(array_filter($this->all, fn (array $one): bool => mb_stripos($one['name'], $this->find) !== false));

        return view('bxbridge::files', ['rows' => array_slice($rows, 0, self::SHOWN), 'more' => max(0, count($rows) - self::SHOWN)]);
    }
}
