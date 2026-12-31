<?php

namespace Paymenter\Extensions\Servers\BloxentBridge;

use App\Actions\Auth\Login;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Paymenter\Extensions\Servers\BloxentBridge\Models\Link;

/** The doors between both: what the panel says, and the ways of people in and out. */
class Door
{
    private const string JOINS = 'bxbridge.joins';

    /** Only a panel this shop knows, and only signed. */
    public function shop(Request $request, string $word): JsonResponse
    {
        $from = 'bxbridge-wrong:'.$request->ip();
        abort_if(RateLimiter::tooManyAttempts($from, 30), 403);
        $line = collect(Line::all())->first(fn (Line $one): bool => $one->signed($request, $word));
        if ($line === null) {
            RateLimiter::hit($from, 300);
            abort(403);
        }
        $said = (array) json_decode($request->getContent(), true);

        return $line->answer($request, match ($word) {
            'hello' => ['ok' => true],
            'told' => $this->told($line, $said),
            'enter' => $this->enter($line, $said),
        });
    }

    /** Something happened to a server. The word itself is not believed: we ask. */
    private function told(Line $line, array $said): array
    {
        $link = Link::where('number', (int) ($said['service'] ?? 0))->where('server_id', $line->id)->first();
        $link?->update(['settled' => false, 'seen_at' => now()->subHours(2)]);
        app()->terminating(fn () => $link && rescue(fn () => Keeper::look($line, collect([$link->refresh()])), report: false));

        return ['ok' => true];
    }

    /** Somebody comes from the panel, where they are signed in. Never into an account with rights in the admin area or with a second factor. */
    private function enter(Line $line, array $said): array
    {
        $user = $line->on('signin') ? User::find((int) ($said['person'] ?? 0)) : null;
        $path = is_string($said['path'] ?? null) && preg_match('~^/(?:dashboard|services/\d{1,18}|invoices/\d{1,18})$~D', $said['path']) ? $said['path'] : '/dashboard';
        if (preg_match('~^/invoices/(\d+)$~', $path, $is)) {
            $bill = Invoice::find((int) $is[1]);
            $path = $bill ? '/invoices/'.$bill->getRouteKey() : '/invoices';
        }
        if (! $user || self::guarded($user)) {
            return ['ok' => true, 'url' => url($path)];
        }
        $word = bin2hex(random_bytes(32));
        DB::table('ext_bxbridge_tickets')->insert(['mark' => hash('sha256', $word), 'user_id' => $user->id, 'path' => $path, 'ends' => time() + 60]);

        return ['ok' => true, 'url' => route('bxbridge.in', ['k' => $word])];
    }

    private static function guarded(User $user): bool
    {
        return $user->role_id !== null || (bool) $user->tfa_secret;
    }

    private static function to(string $url): RedirectResponse
    {
        return redirect()->away($url)->withHeaders(['Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store']);
    }

    public function in(Request $request, Login $login): RedirectResponse
    {
        $mark = hash('sha256', (string) $request->query('k'));
        $ticket = DB::table('ext_bxbridge_tickets')->where('mark', $mark)->where('ends', '>=', time())->first();
        // Two at the same moment: only one of them deletes it.
        if (! $ticket || DB::table('ext_bxbridge_tickets')->where('mark', $mark)->delete() !== 1 || ! ($user = User::find($ticket->user_id))) {
            return self::to(route('dashboard'));
        }
        // Who is signed in here stays who they are: nobody is put into another account behind their back.
        if (! $request->user() && ! self::guarded($user)) {
            $login->execute($user);
        }

        return self::to(url($ticket->path));
    }

    /** Into the panel. */
    public function open(Request $request, Service $service): RedirectResponse
    {
        abort_unless($request->user()->can('view', $service), 404);
        $link = Link::of($service) ?? abort(404);
        $line = $link->line();
        try {
            $url = $line->ask('enter', ['person' => Line::person($request->user()), 'service' => $service->id], 8)['url'];
        } catch (Silent|Refused) {
            $url = $line->url;
        }

        return self::to(is_string($url) && str_starts_with($url, "$line->url/") ? $url : "$line->url/");
    }

    /** Both accounts become one: first a question in the panel, where the person signs in, then back to here. */
    public function join(Request $request, Service $service): RedirectResponse
    {
        abort_unless($request->user()->can('view', $service), 404);
        $line = (Link::of($service) ?? abort(404))->line();
        try {
            $url = $line->ask('join', ['person' => $request->user()->id, 'called' => mb_substr((string) $request->user()->email, 0, 200)], 8)['url'];
        } catch (Silent|Refused) {
            return self::to(route('services.show', $service));
        }
        abort_unless(is_string($url) && str_starts_with($url, "$line->url/"), 502);
        $request->session()->put(self::JOINS, ['line' => $line->id, 'user' => $request->user()->id, 'back' => $service->id]);

        return self::to($url);
    }

    /** Only the one who began it here, in this browser, can end it here. A link that somebody was sent does nothing. */
    public function joined(Request $request): RedirectResponse
    {
        $began = $request->session()->pull(self::JOINS);
        $code = (string) $request->query('c');
        if (! is_array($began) || $began['user'] !== $request->user()->id || ! preg_match('/^[0-9a-f]{64}$/D', $code)) {
            return self::to(route('dashboard'));
        }
        $said = 'joined';
        try {
            collect(Line::all())->firstWhere('id', $began['line'])?->ask('joined', ['person' => $request->user()->id, 'code' => $code], 8) ?? throw new Refused('late');
        } catch (Silent|Refused $e) {
            $said = $e instanceof Refused && $e->word === 'taken' ? 'taken' : 'late';
        }
        $request->session()->flash('bxbridge', $said);

        return self::to(route('services.show', $began['back']));
    }
}
