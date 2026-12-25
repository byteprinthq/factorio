<?php

declare(strict_types=1);

namespace Factorio;

use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Contracts\Servers\UpdatesServerStartup;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * Work on a server that takes several steps. What is left to do is read from the folders and from what was noted each time, so a step that broke off can
 * simply be done again. Every kind has a way back that is safe at any point.
 */
abstract class Task
{
    private const int STALL = 240;

    protected ServerFiles $files;

    protected Place $place;

    protected Console $console;

    final public function __construct(protected readonly Change $change)
    {
        $server = Server::query()->findOrFail($change->server_id);
        $this->files = new ServerFiles($server);
        $this->place = Place::of($server);
        $this->console = new Console($server);
    }

    public static function for(Change $change): self
    {
        return match ($change->kind) {
            'version' => new Swap($change),
            'mods' => new Fetching($change),
            default => new Making($change),
        };
    }

    /** Does the step the change is at. @return int|null seconds until the next look; null: nothing more to do */
    final public function step(): ?int
    {
        return $this->change->step === 'back' ? $this->back() : $this->does($this->change->step);
    }

    abstract protected function does(string $step): ?int;

    abstract protected function back(): ?int;

    protected function next(string $step): int
    {
        $this->change->forceFill(['step' => $step, 'tries' => 0, 'beat' => time()])->save();

        return 0;
    }

    protected function user(): User
    {
        return User::query()->find($this->change->user_id) ?? $this->place->server->user;
    }

    /** A copy of what is played, before something that may change it for good. */
    protected function keepSave(string $why, string $next): int
    {
        $saves = new Saves($this->files, $this->place, $this->console);
        $path = $saves->played();
        if ($path !== null && $this->files->size($path) !== null && ! isset($this->change->data['copy'])) {
            $this->change->remember(['copy' => $saves->keep(substr($path, 0, -4), $why, $this->user()->username)]);
            $saves->tidy(SavesController::kept());
        }

        return $this->next($next);
    }

    protected function pull(string $url, string $folder, string $name): void
    {
        try {
            $this->files->pull($url, $folder, $name);
        } catch (DaemonConnectionException $problem) {
            // The owner of the node can switch downloads off. What else went wrong may carry the address, so it is not passed on.
            throw new Refused(str_contains($problem->getMessage(), 'not currently enabled') ? 'no_pull' : 'node');
        }
    }

    /** Whether the file is there as a whole; as long as it grows it is waited for. */
    protected function arrived(string $path): bool
    {
        $data = $this->change->data;
        $got = $this->files->size($path) ?? 0;
        if ($got >= $data['size']) {
            throw_if($got > $data['size'], new Refused('damaged'));

            return true;
        }
        if ($got > $data['got']) {
            $this->change->remember(['got' => $got, 'moved' => time()]);
        } elseif (time() - $data['moved'] > self::STALL) {
            throw new Refused('not_fetched');
        }

        return false;
    }

    protected function clear(string $path): void
    {
        $this->files->has($path) && $this->files->remove($path);
    }

    /** One way back of each kind is enough: a program has some hundred megabytes. */
    protected function oneWayBack(): void
    {
        foreach (array_keys($this->files->in(ServerFiles::OURS)) as $name) {
            if (preg_match('/^before-(\d+)$/D', (string) $name, $part) === 1 && (int) $part[1] !== $this->change->id
                && Change::query()->where('server_id', $this->change->server_id)->where('kind', $this->change->kind)->whereKey((int) $part[1])->exists()) {
                $this->files->remove(ServerFiles::OURS."/$name");
            }
        }
    }

    /** @param array<string, string|int> $about */
    protected function end(string $state, ?string $log, array $about = []): null
    {
        $this->change->forceFill(['state' => $state, 'beat' => time()])->save();
        $log === null || Activity::event("server:factorio.$log")->subject($this->place->server)->actor($this->user())->property($about)->log();

        return null;
    }

    /** At the end of the way back: asked for by a person, or because something went wrong. */
    protected function undone(string $log, array $about): null
    {
        return $this->end($this->change->why === null ? 'undone' : 'failed', $this->change->why === null ? $log : null, $about);
    }

    protected function power(string $signal): void
    {
        HoldsPower::ours(fn () => app(SendsServerPower::class)->send($this->place->server, $signal));
    }

    protected function startup(string $line): void
    {
        $server = $this->place->server;
        app(UpdatesServerStartup::class)->update($server, ['startup' => $line, 'skip_scripts' => $server->skip_scripts, 'environment' => []], User::USER_LEVEL_ADMIN);
        $server->refresh();
        $this->place = Place::of($server);
    }
}
