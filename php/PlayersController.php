<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Pterodactyl\Contracts\Servers\UpdatesServerStartup;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

final class PlayersController extends Controller
{
    use Guards;

    /** What the console says when it did as asked, or when it was so already. */
    private const array DID = ['admin' => ['/promote', '/demote', '/\[(?:PROMOTE|DEMOTE)\]|already|not an admin|was(?: not|n\'t)|is(?: not|n\'t)/i'], 'ban' => ['/ban', '/unban', '/to the banlist|already banned|Unbanned|wasn\'t banned/i'],
        'white' => ['/whitelist add', '/whitelist remove', '/whitelist/i']];

    /** So many names are said to the running game. */
    private const int AT_ONCE = 60;

    /** The three lists. Who is in the game is asked apart (OverviewController::online). */
    public function index(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'players', ...self::READ);
        $people = new People(new ServerFiles($server), $place);
        $data = ['state' => (new Console($server))->state(), 'whitelisted' => $place->whitelisted(), 'startup' => $request->user()->can('startup.update', $server)];
        foreach (People::LISTS as $which) {
            $list = $people->read($which);
            $data[$which] = ['count' => count($list ?? []), 'list' => array_slice($list ?? [], 0, 2000), 'readable' => $list !== null];
        }

        return new JsonResponse($data);
    }

    /** On a list or off it: through the console while the game runs, in the file while it is off. The game reads the files only when it starts. */
    public function set(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'players', ...self::READ);
        $data = $request->validate(['list' => ['required', 'in:admin,ban,white'], 'name' => ['required', 'string', 'max:60'], 'in' => ['required', 'boolean'], 'reason' => ['nullable', 'string', 'max:300']]);
        $name = Say::name($data['name']);
        $reason = Say::line($data['reason'] ?? '', 300);
        $console = new Console($server);
        $state = $console->state();
        $state === 'running' && $data['list'] !== 'white' || abort_unless($request->user()->can('file.update', $server) && $request->user()->can('file.create', $server), 403);
        if ($state === 'running') {
            abort_unless($request->user()->can('control.console', $server), 403);
            [$add, $drop, $did] = self::DID[$data['list']];
            $command = ($data['in'] ? $add : $drop)." $name".($data['list'] === 'ban' && $data['in'] && $reason !== '' ? " $reason" : '');
            $answer = $console->ask($command, fn (array $new): ?true => array_any($new, fn (string $line): bool => preg_match($did, $line) === 1 && ! str_contains($line, $command)) ? true : null);
            throw_if($answer === null, new Refused('no_answer'));
        } else {
            throw_unless($state === 'offline', new Refused('between'));
        }
        // The running game writes its lists itself, but this one only when it was started with it.
        if ($state !== 'running' || $data['list'] === 'white') {
            $this->alone($server, fn () => (new People(new ServerFiles($server), $place))->put($data['list'], $name, $data['in'], $reason));
        }
        $this->log($server, ['admin' => ['admin_off', 'admin_on'], 'ban' => ['pardon', 'ban'], 'white' => ['white_off', 'white_on']][$data['list']][(int) $data['in']], ['player' => $name] + ($data['list'] === 'ban' && $data['in'] ? ['reason' => $reason === '' ? '-' : $reason] : []));

        return $this->index($request, $server);
    }

    /** Only who stands in it may join. The game reads the list only with a word in its start command, so that is where it is switched. */
    public function whitelist(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'players', 'startup.update', ...self::READ);
        $on = (bool) $request->validate(['on' => ['required', 'boolean']])['on'];
        if ($place->whitelisted() !== $on) {
            $startup = self::line($server->startup, $on) ?? throw new Refused('fixed', 403);
            $this->alone($server, fn () => app(UpdatesServerStartup::class)->update($server, ['startup' => $startup, 'skip_scripts' => $server->skip_scripts, 'environment' => []], User::USER_LEVEL_ADMIN));
            $request->user()->can('control.console', $server) && $this->now(new Console($server), $on ? (new People(new ServerFiles($server), $place))->read('white') ?? [] : null);
            $this->log($server, $on ? 'whitelist_on' : 'whitelist_off');
        }

        return $this->index($request, $server->refresh());
    }

    /**
     * At once as well. A game that was started without the list knows nobody in it, so it is told the names first; a very long list waits for the next start.
     *
     * @param  list<array{name: string, reason: string}>|null  $names  null: switched off
     */
    private function now(Console $console, ?array $names): void
    {
        if ($console->state() !== 'running' || count($names ?? []) > self::AT_ONCE) {
            return;
        }
        foreach ($names ?? [] as $one) {
            preg_match(Say::NAME, $one['name']) === 1 && $console->say("/whitelist add {$one['name']}");
        }
        $console->say('/whitelist '.($names === null ? 'disable' : 'enable'));
    }

    /** Null: the start command is not built in a way this can be put into. */
    public static function line(string $startup, bool $on): ?string
    {
        if (! $on) {
            return (string) preg_replace('/\s--use-server-whitelist(?=\s|$)/', '', $startup);
        }
        $line = preg_replace('/(--start-server(?:-load-latest|\s+(?:"[^"]*"|\'[^\']*\'|[^\s;&|]+)))/', '$1 --use-server-whitelist', $startup, 1, $count);

        return $count === 1 ? $line : null;
    }

    public function kick(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'players', 'control.console');
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'reason' => ['nullable', 'string', 'max:200']]);
        $name = Say::name($data['name']);
        $reason = Say::line($data['reason'] ?? '');
        $console = new Console($server);
        throw_unless($console->state() === 'running', new Refused('offline'));
        $gone = $console->ask(trim("/kick $name $reason"), fn (array $new): ?string => array_any($new, fn (string $line): bool => str_contains($line, "doesn't exist")) ? 'absent' : (array_any($new, fn (string $line): bool => str_contains($line, '[KICK]')) ? 'kicked' : null));
        throw_if($gone === null, new Refused('no_answer'));
        throw_if($gone === 'absent', new Refused('not_there', 404, ['name' => $name]));
        $this->log($server, 'kick', ['player' => $name, 'reason' => $reason === '' ? '-' : $reason]);

        return new JsonResponse(null, 204);
    }
}
