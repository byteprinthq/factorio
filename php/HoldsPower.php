<?php

declare(strict_types=1);

namespace Factorio;

use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Models\Server;

/** While the program is exchanged or draws a map, nobody starts the server in between. */
final class HoldsPower implements SendsServerPower
{
    private static bool $ours = false;

    public function __construct(private readonly SendsServerPower $inner) {}

    public function send(Server $server, string $signal): void
    {
        if (! self::$ours && in_array($signal, ['start', 'restart'], true) && self::held($server)) {
            throw new \Pterodactyl\Exceptions\DisplayException((string) trans('ext-factorio::ui.stops.changing', [], request()->user()?->language));
        }
        $this->inner->send($server, $signal);
    }

    /** What this extension does itself on the way. */
    public static function ours(\Closure $send): void
    {
        self::$ours = true;
        try {
            $send();
        } finally {
            self::$ours = false;
        }
    }

    private static function held(Server $server): bool
    {
        // During an update of the extension its table can be missing; that must not keep any server from starting.
        return rescue(fn (): bool => Change::query()->where('server_id', $server->id)->where('state', 'running')->exists(), false, false);
    }
}
