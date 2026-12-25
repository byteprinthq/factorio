<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;

final class MapController extends Controller
{
    use Guards;

    private const array RUN = ['control.start', 'control.stop'];

    public function index(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'map', ...self::READ);
        $files = new ServerFiles($server);
        $land = new Land($files, $place);
        $mine = $land->mine();
        $path = $place->save();

        return new JsonResponse(['state' => (new Console($server))->state(), 'version' => Program::version($files), 'mine' => ['gen' => (object) $mine['gen'], 'map' => (object) $mine['map']], 'readable' => $mine['readable'], 'presets' => $land->presets(), 'controls' => (object) $land->controls(),
            'planets' => $land->space() ? Land::PLANETS : ['nauvis'], 'exchange' => $land->exchange(), 'run' => array_all(self::RUN, fn (string $right): bool => $request->user()->can($right, $server)),
            'load' => ['open' => $path !== null && $place->bound->refusal('save', $request->user()) === null, 'now' => $path === null ? null : substr(basename($path), 0, -4)]] + $this->work($server, $files));
    }

    /** Asked every few seconds while it works. */
    public function now(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'map', ...self::READ);

        return new JsonResponse($this->work($server, new ServerFiles($server)));
    }

    /** @return array<string, mixed> */
    private function work(Server $server, ServerFiles $files): array
    {
        return ['change' => Change::last($server, 'map', 'preview')?->shown(), 'busy' => Change::runs($server), 'pictures' => Making::pictures($files)];
    }

    public function picture(Request $request, Server $server, string $id): Response
    {
        $this->may($request, $server, 'map', ...self::READ);
        abort_unless(preg_match('/^\d{1,18}$/D', $id) === 1, 404);

        // Only ever a picture, whatever lies there, and one that is never changed.
        return new Response(Making::drawn(new ServerFiles($server), (int) $id), 200, ['Content-Type' => 'image/png', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'", 'Cache-Control' => 'private, max-age=604800, immutable']);
    }

    public function preview(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'map', ...self::RUN, ...self::WRITE);
        $data = $request->validate($this->rules() + ['wide' => ['required', 'integer', 'in:512,1024,2048'], 'planet' => ['required', 'string', 'in:'.implode(',', Land::PLANETS)]]);
        $land = new Land(new ServerFiles($server), $place);
        throw_unless($data['planet'] === 'nauvis' || $land->space(), new Refused('value', 422));
        // Resources of this planet that lie in the ground; a name the game does not know would stop it.
        $ores = array_keys(array_filter($land->controls(), fn (array $one, string $name): bool => $one['kind'] === 'resource' && $one['planet'] === $data['planet'] && $one['planet'] === 'nauvis', ARRAY_FILTER_USE_BOTH));

        return $this->begin($request, $server, 'preview', '', ['wide' => (int) $data['wide'], 'planet' => $data['planet'], 'ores' => $ores] + $this->chosen($data, $land));
    }

    public function make(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'map', ...self::RUN, ...self::WRITE);
        $data = $request->validate($this->rules() + ['name' => ['required', 'string', 'max:60'], 'load' => ['required', 'boolean']]);
        $files = new ServerFiles($server);
        SavesController::saves($server, $place, $files)->free($data['name']);
        $data['load'] && SavesController::allowed($place, $data['name'], $request->user());

        return $this->begin($request, $server, 'map', $data['name'], ['load' => (bool) $data['load']] + $this->chosen($data, new Land($files, $place)));
    }

    /** @return array<string, list<mixed>> */
    private function rules(): array
    {
        return ['seed' => ['nullable', 'integer', 'between:0,4294967295'], 'preset' => ['nullable', 'string', 'max:60'], 'exchange' => ['nullable', 'string', 'max:60000'], 'gen' => ['required_without:exchange', 'array', 'max:60'], 'map' => ['required_without:exchange', 'array', 'max:60']];
    }

    /** @return array<string, mixed> */
    private function chosen(array $data, Land $land): array
    {
        // Named, so that the same map can be made again from what the page shows.
        $seed = isset($data['seed']) ? (int) $data['seed'] : null;
        if (isset($data['exchange'])) {
            throw_unless($land->exchange(), new Refused('no_exchange'));
            $text = (string) preg_replace('/\s+/', '', $data['exchange']);
            throw_unless(preg_match('#^>>>[A-Za-z0-9+/=]{20,50000}<<<$#D', $text) === 1, new Refused('bad_exchange', 422));

            return ['exchange' => $text, 'seed' => $seed];
        }

        return ['seed' => $seed ?? random_int(0, 4_294_967_295), 'preset' => isset($data['preset']) ? Say::line($data['preset'], 60) : null] + $land->files($land->checked($data['gen'], $data['map']));
    }

    /** @param array<string, mixed> $data */
    private function begin(Request $request, Server $server, string $kind, string $what, array $data): JsonResponse
    {
        throw_unless((new Console($server))->state() === 'offline', new Refused('running'));
        $change = $this->alone($server, fn (): Change => Change::begin($server, $request->user()->id, $kind, 'write', null, $what, $data));
        Work::dispatch($change->id);
        $kind === 'map' && $this->log($server, 'map_begun', ['save' => $what]);

        return $this->now($request, $server);
    }
}
