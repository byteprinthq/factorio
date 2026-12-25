<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;

/** Says something to the server and listens for what it prints. */
final readonly class Console
{
    private const int LINES = 100;

    public function __construct(private Server $server) {}

    public function state(): string
    {
        $details = (array) json_decode((string) json_encode(Daemon::server($this->server)->details()), true);
        $state = $details['state'] ?? null;
        // Files of the world move only while it is off, so no answer never counts as off.
        throw_unless(is_string($state) && $state !== '', \RuntimeException::class, 'The node did not say how the server is.');

        return $state;
    }

    public function say(string $command): void
    {
        // A line break would be a second command, whoever put it there.
        throw_if(preg_match('/[\x00-\x1f\x7f]/', $command) === 1, new Refused('value', 422));
        try {
            Daemon::server($this->server)->commands($command);
        } catch (DaemonConnectionException $problem) {
            throw $problem->getStatusCode() === 502 ? new Refused('offline') : $problem;
        }
    }

    /**
     * Sends a command and gives back what appeared in the console after it, so that a person reads the server's own answer.
     *
     * @return list<string>
     */
    public function tell(string $command, int $seconds = 4): array
    {
        return $this->locked(function () use ($command, $seconds): array {
            $before = $this->lines();
            $this->say($command);
            $until = microtime(true) + $seconds;
            $new = [];
            do {
                usleep(400_000);
                $found = self::fresh($before, $this->lines());
                $done = $found !== [] && count($found) === count($new);
                $new = $found;
            } while (! $done && microtime(true) < $until);

            return array_values(array_filter($new, fn (string $line): bool => trim($line, ': ') !== ''));
        });
    }

    /**
     * Sends a command and waits until what $read finds in the new lines is there.
     *
     * @template T
     *
     * @param  \Closure(list<string>): (T|null)  $read
     * @return T|null null: the answer did not come or was not understood
     */
    public function ask(string $command, \Closure $read, int $seconds = 6): mixed
    {
        return $this->locked(function () use ($command, $read, $seconds): mixed {
            $before = $this->lines();
            $this->say($command);
            $until = microtime(true) + $seconds;
            do {
                usleep(400_000);
                $found = $read(self::fresh($before, $this->lines()));
            } while ($found === null && microtime(true) < $until);

            return $found;
        });
    }

    /** What the console shows now, the oldest line first. @return list<string> */
    public function shown(): array
    {
        return $this->lines();
    }

    /**
     * The lines of the second look that were not in the first.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     * @return list<string>
     */
    public static function fresh(array $before, array $after): array
    {
        for ($shift = 0; $shift < count($before); $shift++) {
            $kept = count($before) - $shift;
            if ($kept <= count($after) && array_slice($before, $shift) === array_slice($after, 0, $kept)) {
                return array_slice($after, $kept);
            }
        }

        return $after;
    }

    private function locked(\Closure $work): mixed
    {
        return Cache::lock('factorio:console:'.$this->server->id, 20)->block(15, $work);
    }

    /** @return list<string> */
    private function lines(): array
    {
        return array_values(array_map(
            fn (mixed $line): string => mb_scrub((string) preg_replace('/\e\][^\x07\e]*(?:\x07|\e\\\\)|\e\[[0-9;?]*[A-Za-z]|[\x00-\x08\x0b-\x1f]/', '', (string) $line)),
            Daemon::server($this->server)->logs(self::LINES),
        ));
    }
}
