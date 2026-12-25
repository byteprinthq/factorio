<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;

final class SettingsController extends Controller
{
    use Guards;

    public function show(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'settings', ...self::READ);

        return new JsonResponse(['sheet' => (new Sheet(new ServerFiles($server), $place, $request->user()))->show(), 'state' => (new Console($server))->state()]);
    }

    public function save(Request $request, Server $server): JsonResponse
    {
        $data = $request->validate(['values' => ['required', 'array', 'max:60'], 'sum' => ['required', 'string', 'size:40']]);

        return $this->write($request, $server, fn (Sheet $sheet): array => $sheet->save($data['values'], $data['sum']), 'settings');
    }

    public function undo(Request $request, Server $server): JsonResponse
    {
        return $this->write($request, $server, function (Sheet $sheet) use ($server): array {
            $history = new History(new ServerFiles($server));
            $names = $sheet->save($history->values(Sheet::ID), null, true);
            $history->used(Sheet::ID);

            return $names;
        }, 'settings_back');
    }

    private function write(Request $request, Server $server, \Closure $work, string $log): JsonResponse
    {
        $place = $this->may($request, $server, 'settings', ...self::WRITE);
        $changed = $this->alone($server, fn (): array => $work(new Sheet(new ServerFiles($server), $place, $request->user())));
        $names = array_map(strval(...), array_keys($changed));
        $names === [] || $this->log($server, $log, ['names' => implode(', ', array_slice($names, 0, 20))]);
        $console = new Console($server);
        $state = $console->state();
        $live = $state === 'running' && $names !== [] && $request->user()->can('control.console', $server) ? rescue(fn (): array => Sheet::live($console, $changed), []) : [];

        return new JsonResponse(['sheet' => (new Sheet(new ServerFiles($server), Place::of($server->refresh()), $request->user()))->show(), 'state' => $state, 'names' => $names, 'later' => $state === 'offline' ? [] : array_values(array_diff($names, $live))]);
    }
}
