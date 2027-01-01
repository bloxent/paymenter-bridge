<?php

namespace Paymenter\Extensions\Servers\BloxentBridge;

use App\Helpers\ExtensionHelper;
use App\Models\Server;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** The line to one panel. Both know one secret; every message is signed with it, holds for five minutes and counts once, and so does every answer. */
final class Line
{
    private const string ADDRESS = '~^https?://[^\s/?#@]+(?:/[^\s?#@]*)?$~iD';

    private function __construct(public readonly string $url, private readonly string $secret, public readonly ?int $id, private readonly array $settings, private readonly ?Keys $keys = null) {}

    public static function of(?Server $server): self
    {
        $server || throw new Refused('server', 'The server this belongs to was removed from the shop.');

        return self::from(ExtensionHelper::settingsToArray($server->settings), $server->id);
    }

    public static function from(array $settings, ?int $id = null): self
    {
        if (($settings['way'] ?? 'code') === 'keys') {
            return self::withKeys($settings, $id);
        }
        $code = trim((string) ($settings['code'] ?? ''));
        $is = str_starts_with($code, 'bridge1.') ? json_decode((string) base64_decode(strtr(substr($code, 8), '-_', '+/'), true), true) : null;
        if (! is_array($is) || ! is_string($is['u'] ?? null) || ! is_string($is['s'] ?? null) || strlen($is['s']) < 40 || ! preg_match(self::ADDRESS, $is['u'])) {
            throw new Refused('code', 'This is not a code of Bridge. You find it in the admin area of your panel, under Bridge.');
        }

        return new self(rtrim($is['u'], '/'), $is['s'], $id, $settings);
    }

    /** A panel without our half: Pterodactyl 1 or Pelican. */
    private static function withKeys(array $settings, ?int $id): self
    {
        $url = rtrim(trim((string) ($settings['url'] ?? '')), '/');
        [$app, $client] = [trim((string) ($settings['app_key'] ?? '')), trim((string) ($settings['client_key'] ?? ''))];
        if (! preg_match(self::ADDRESS, $url)) {
            throw new Refused('code', 'The address of the panel begins with https:// and ends without anything behind the name.');
        }
        if ($app === '' || $client === '') {
            throw new Refused('code', 'Both keys are needed: one under Application API in the admin area, and one from the account of an administrator.');
        }

        return new self($url, hash('sha256', $app.$client), $id, $settings, new Keys($url, $app, $client, $id));
    }

    /** Can people who bought here be brought into the panel without signing in, and the other way round? */
    public function whole(): bool
    {
        return $this->keys === null;
    }

    /** @return list<self> every panel this shop knows */
    public static function all(): array
    {
        return Server::where('extension', 'BloxentBridge')->with('settings')->get()->map(fn (Server $one): ?self => rescue(fn () => self::of($one), null, false))->filter()->values()->all();
    }

    public function setting(string $key, mixed $else = null): mixed
    {
        $is = $this->settings[$key] ?? null;

        return $is === null || $is === '' ? $else : $is;
    }

    public function on(string $key): bool
    {
        return filter_var($this->setting($key, true), FILTER_VALIDATE_BOOLEAN);
    }

    private function sign(string ...$parts): string
    {
        $parts[] = hash('sha256', (string) array_pop($parts));

        return hash_hmac('sha256', implode("\n", $parts), $this->secret);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function ask(string $word, array $data = [], int $seconds = 15): array
    {
        // Without its settings, for a moment without a database, Paymenter takes "http://localhost" for its address. Better ask later.
        if (blank(config('settings'))) {
            throw new Silent('The settings of the shop are not there.');
        }
        if ($this->keys) {
            return ['ok' => true] + $this->keys->ask($word, $data, $seconds);
        }
        // The panel listens to one shop only. A copy of it, for trying things out, must not reach the real servers.
        $body = json_encode(['from' => rtrim((string) config('app.url'), '/')] + $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        [$time, $once] = [(string) time(), bin2hex(random_bytes(16))];
        try {
            $answer = Http::connectTimeout(5)->timeout($seconds)->withoutRedirecting()->acceptJson()->withBody($body, 'application/json')
                ->withHeaders(['X-Bridge-Time' => $time, 'X-Bridge-Once' => $once, 'X-Bridge-Sign' => $this->sign('POST', "/$word", $time, $once, $body)])
                ->post("$this->url/extensions/bridge/shop/$word");
        } catch (Throwable $e) {
            throw new Silent('The panel does not answer.', previous: $e);
        }
        if ($answer->status() === 403) {
            throw new Silent('The panel does not accept the code. Is it still the current one, and are the clocks of both right?');
        }
        if ($answer->status() === 404) {
            throw new Silent('Bridge is not installed or not switched on in the panel.');
        }
        $said = $answer->json();
        if (! $answer->successful() || ! is_array($said) || ! hash_equals($this->sign('ANSWER', $once, $answer->body()), (string) $answer->header('X-Bridge-Answer'))) {
            throw new Silent("The panel gave no answer of its own ({$answer->status()}).");
        }
        if (($said['ok'] ?? false) !== true) {
            throw new Refused((string) ($said['word'] ?? 'panel'), mb_substr((string) ($said['text'] ?? ''), 0, 400));
        }

        return $said;
    }

    /** Is this message from this panel, fresh, and here for the first time? */
    public function signed(Request $request, string $word): bool
    {
        if ($this->keys) {
            return false;
        }
        [$time, $once, $sign] = array_map(fn (string $name): string => (string) $request->header("X-Bridge-$name"), ['Time', 'Once', 'Sign']);
        if (strlen($request->getContent()) > 20_000 || ! ctype_digit($time) || abs(time() - (int) $time) > 300 || ! preg_match('/^[0-9a-f]{32}$/D', $once)) {
            return false;
        }

        return hash_equals($this->sign('POST', "/$word", $time, $once, $request->getContent()), $sign) && Cache::add("bxbridge-once:$once", true, 900);
    }

    /** @param array<string, mixed> $data */
    public function answer(Request $request, array $data): JsonResponse
    {
        $answer = new JsonResponse($data);
        $answer->headers->set('X-Bridge-Answer', $this->sign('ANSWER', (string) $request->header('X-Bridge-Once'), (string) $answer->getContent()));

        return $answer;
    }

    /** @return array<string, mixed> */
    public static function person(User $user): array
    {
        return ['id' => $user->id, 'email' => (string) $user->email, 'sure' => $user->email_verified_at !== null, 'first' => $user->first_name, 'last' => $user->last_name];
    }

    /** Eggs, nodes and locations. @return array<string, mixed> */
    public function choices(): array
    {
        return Cache::remember('bxbridge-choices:'.hash('sha256', $this->url.$this->secret), 120, fn (): array => $this->ask('choices'));
    }

    public function forget(): void
    {
        Cache::forget('bxbridge-choices:'.hash('sha256', $this->url.$this->secret));
    }
}
