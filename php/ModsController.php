<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;

final class ModsController extends Controller
{
    use Guards;
    use Hands;

    private const string SETTINGS = 'mod-settings';

    public function index(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', ...self::READ);
        $files = new ServerFiles($server);
        $path = $place->save();
        $about = $path === null ? null : rescue(fn (): ?array => (new Saves($files, $place, new Console($server)))->about($path), null, false);
        $account = Account::of($server);
        $settings = $this->settings($files, $place);
        $last = Change::last($server, 'mods');

        return new JsonResponse((new Mods($files, $place))->all() + ['state' => (new Console($server))->state(), 'open' => Allowed::limit($server, 'mods', true) !== false, 'upload' => $server->node->upload_size * 1024 * 1024,
            'needs' => $about === null || $about['mods'] === null ? null : ['save' => substr(basename((string) $path), 0, -4), 'mods' => Saves::added($about['mods']), 'own' => array_values(array_intersect(array_column($about['mods'], 'name'), Program::OWN))],
            'account' => $account === null ? null : ['name' => $account->name, 'good' => $account->sign() !== null], 'change' => $last?->shown(), 'busy' => Change::runs($server), 'back' => $last !== null && $last->state === 'done' && $this->kept($last),
            'settings' => $settings]);
    }

    private function kept(Change $last): bool
    {
        return isset($last->data['go']);
    }

    public function search(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'mods', ...self::READ);
        $data = $request->validate(['words' => ['nullable', 'string', 'max:80'], 'page' => ['nullable', 'integer', 'between:1,50'], 'every' => ['nullable', 'boolean']]);

        return new JsonResponse(Portal::search($data['words'] ?? '', ($data['every'] ?? false) ? null : Program::line(Program::version(new ServerFiles($server))), (int) ($data['page'] ?? 1)));
    }

    public function mod(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'mods', ...self::READ);
        $mod = Portal::mod((string) $request->validate(['name' => ['required', 'string', 'max:100']])['name']) ?? throw new Refused('no_mod', 404);
        $mod['releases'] = array_map(fn (array $one): array => ['version' => $one['version'], 'line' => $one['line'], 'at' => $one['at'], 'needs' => Needs::all($one['needs'])], array_slice($mod['releases'], 0, 40));

        return new JsonResponse($mod);
    }

    /** Which of the mods there are have a newer version for this version of the game. */
    public function updates(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', ...self::READ);

        return new JsonResponse(['updates' => (object) $this->newer(new ServerFiles($server), $place)]);
    }

    /** @return array<string, string> name => version */
    private function newer(ServerFiles $files, Place $place): array
    {
        $line = Program::line(Program::version($files));
        $there = array_filter((new Mods($files, $place))->installed(), fn (array $one): bool => $one['version'] !== '');
        $all = [];
        foreach (Portal::several(array_map(strval(...), array_keys($there))) as $name => $mod) {
            $new = array_find($mod['releases'], fn (array $one): bool => $one['line'] === $line);
            $new !== null && isset($there[$name]) && version_compare($new['version'], $there[$name]['version'], '>') && $all[$name] = $new['version'];
        }

        return $all;
    }

    /** What would be fetched for this wish, so that the person sees it before. */
    public function plan(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', ...self::READ);

        return new JsonResponse(['files' => array_map(fn (array $one): array => ['name' => $one['name'], 'title' => $one['title'], 'version' => $one['version']], $this->wish($request, $server, $place)['files'])]);
    }

    public function get(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', 'file.delete', ...self::WRITE);
        $this->allowed($server);
        $this->off($server);
        $wish = $this->wish($request, $server, $place);
        throw_if($wish['files'] === [] && $wish['switch'] === [], new Refused('nothing_new'));
        throw_if($wish['files'] !== [] && Account::of($server) === null, new Refused('no_key'));

        return $this->begin($request, $server, $wish['files'] === [] ? 'keep' : 'fetch', (string) count($wish['files']), $wish);
    }

    /** @return array{files: list<array<string, string>>, switch: array<string, bool>} */
    private function wish(Request $request, Server $server, Place $place): array
    {
        $data = $request->validate(['how' => ['required', 'in:one,updates,save'], 'name' => ['required_if:how,one', 'nullable', 'string', 'max:100'], 'version' => ['nullable', 'string', 'regex:/^\d{1,5}\.\d{1,5}\.\d{1,5}$/D']]);
        $files = new ServerFiles($server);
        $mods = new Mods($files, $place);
        $there = array_map(fn (array $one): string => $one['version'], array_filter($mods->installed(), fn (array $one): bool => $one['version'] !== ''));
        $own = $mods->own($mods->list());
        $line = Program::line(Program::version($files));
        $switch = [];
        if ($data['how'] === 'save') {
            $path = $place->save() ?? throw new Refused('no_save', 404);
            $needs = (new Saves($files, $place, new Console($server)))->about($path)['mods'] ?? throw new Refused('save_silent');
            $needs = array_column($needs, 'version', 'name');
            foreach ([...array_keys($there), ...array_column($own, 'name')] as $name) {
                $name === 'base' || $switch[$name] = isset($needs[$name]);
            }
            $wishes = array_filter(array_diff_key($needs, array_flip(Program::OWN)), fn (string $version, int|string $name): bool => ($there[$name] ?? null) !== $version, ARRAY_FILTER_USE_BOTH);
            // Only what really changes.
            $list = $mods->list() ?? throw new Refused('mods_unreadable');
            $switch = array_filter($switch, fn (bool $on, int|string $name): bool => ($list[$name] ?? true) !== $on, ARRAY_FILTER_USE_BOTH);
        } elseif ($data['how'] === 'updates') {
            $wishes = array_fill_keys(array_keys($this->newer($files, $place)), null);
        } else {
            $wishes = [$data['name'] => $data['version'] ?? null];
        }
        $stay = array_diff_key($there, $wishes);
        $found = $wishes === [] ? [] : Solve::find($wishes, $stay, array_column($own, 'version', 'name'), $line);
        $all = [];
        foreach ($found as $name => $one) {
            ($there[$name] ?? null) === $one['version'] || $all[] = ['name' => (string) $name] + $one;
        }
        if ($data['how'] === 'one' && $all === [] && isset($found[$data['name']])) {
            // It lies there already and is only switched on.
            ($mods->list()[$data['name']] ?? true) || $switch[$data['name']] = true;
        }

        return ['files' => $all, 'switch' => $switch];
    }

    public function drop(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', 'file.delete', ...self::WRITE);
        $name = (string) $request->validate(['name' => ['required', 'string', 'max:200']])['name'];
        $this->off($server);
        throw_unless(isset((new Mods(new ServerFiles($server), $place))->installed()[$name]), new Refused('no_mod', 404));

        return $this->begin($request, $server, 'keep', $name, ['files' => [], 'switch' => [$name => null], 'drop' => [$name]]);
    }

    /** @param array<string, mixed> $data */
    private function begin(Request $request, Server $server, string $step, string $what, array $data): JsonResponse
    {
        $change = $this->alone($server, fn (): Change => Change::begin($server, $request->user()->id, 'mods', $step, null, mb_substr($what, 0, 60), $data));
        Work::dispatch($change->id);

        return $this->index($request, $server);
    }

    /** The last change of the mods is taken back. */
    public function back(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'mods', 'file.delete', ...self::WRITE);
        $this->off($server);
        $place = Place::of($server);
        $change = $this->alone($server, function () use ($request, $server, $place): Change {
            $last = Change::last($server, 'mods');
            throw_unless($last !== null && $last->state === 'done' && $this->kept($last), new Refused('no_way_back', 404));
            $this->keep($request, $server, $place);
            $last->forceFill(['state' => 'running', 'step' => 'back', 'tries' => 0, 'beat' => time(), 'why' => null, 'user_id' => $request->user()->id])->save();

            return $last;
        });
        Work::dispatch($change->id);

        return $this->index($request, $server);
    }

    public function turn(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', ...self::WRITE);
        $data = $request->validate(['name' => ['required', 'string', 'max:200'], 'on' => ['required', 'boolean']]);
        $this->off($server);
        $names = $this->alone($server, function () use ($request, $server, $place, $data): array {
            $this->keep($request, $server, $place);

            return (new Mods(new ServerFiles($server), $place))->turn($data['name'], $data['on']);
        });
        $this->log($server, $data['on'] ? 'mods_on' : 'mods_off', ['names' => implode(', ', array_slice($names, 0, 20))]);

        return $this->index($request, $server);
    }

    public function upload(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'mods', ...self::WRITE);
        $this->allowed($server);

        return new JsonResponse($this->uploading($request, $server));
    }

    /** An uploaded archive is looked at before it lies among the mods: the game does not start at all with one whose words it cannot read. */
    public function take(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', 'file.delete', ...self::WRITE);
        $this->allowed($server);
        $file = (string) $request->validate(['file' => ['required', 'string', 'max:125']])['file'];
        throw_unless(preg_match('#^[^/\x00-\x1f\\\\]{1,120}\.zip$#Diu', $file) === 1, new Refused('not_a_mod', 422));
        $this->off($server);
        $info = $this->alone($server, function () use ($request, $server, $place, $file): array {
            $files = new ServerFiles($server);
            $mods = new Mods($files, $place);
            $from = Saves::ARRIVALS."/$file";
            throw_if($files->size($from) === null, new Refused('gone', 404));
            try {
                $info = $mods->arrived($from);
                throw_if(! $info['whole'] || in_array($info['name'], Program::OWN, true) || preg_match('/^\d+\.\d+\.\d+$/D', $info['version']) !== 1 || ! array_all($info['needs'], fn (string $need): bool => Needs::read($need) !== null), new Refused('not_a_mod', 422));
                $line = Program::line(Program::version($files));
                throw_if($line !== null && $info['line'] !== $line, new Refused('mod_other_line', 422, ['line' => $info['line'] ?? '0.12', 'game' => $line]));
            } catch (Refused $problem) {
                $files->remove($from);
                throw $problem;
            }
            $this->keep($request, $server, $place);
            $change = Change::begin($server, $request->user()->id, 'mods', 'swap', null, $info['name'], ['files' => [], 'switch' => [$info['name'] => true]]);
            // One step and done here: nothing has to be fetched. The change is kept only for the way back.
            try {
                $go = $mods->installed()[$info['name']]['files'] ?? [];
                $name = "{$info['name']}_{$info['version']}.zip";
                $change->remember(['go' => $go, 'list' => $mods->listText(), 'came' => [$name]]);
                $mods->exchange([$name => $from], $go, $change->old());
                $mods->set([$info['name'] => true]);
                $change->forceFill(['state' => 'done'])->save();
            } catch (\Throwable $problem) {
                $change->forceFill(['step' => 'back', 'why' => $problem instanceof Refused ? $problem->getMessage() : 'node'])->save();
                Work::dispatch($change->id);
                throw $problem;
            }

            return $info;
        });
        $this->log($server, 'mods', ['names' => "{$info['name']} {$info['version']}"]);

        return $this->index($request, $server);
    }

    // The account of the portal

    public function key(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'mods', ...self::WRITE);
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'token' => ['required', 'string', 'regex:/^[A-Za-z0-9]{10,100}$/D']]);
        $name = Say::name(trim($data['name']));
        throw_unless(Portal::knows($name, $data['token']), new Refused('key_refused', 422));
        Account::query()->updateOrCreate(['server_id' => $server->id], ['name' => $name, 'token' => $data['token']]);
        $this->log($server, 'key', ['name' => $name]);

        return $this->index($request, $server);
    }

    public function forget(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'mods', ...self::WRITE);
        Account::query()->whereKey($server->id)->delete() > 0 && $this->log($server, 'key_gone');

        return $this->index($request, $server);
    }

    // The settings of the mods

    /** @return array<string, mixed>|null null: there is no such file */
    private function settings(ServerFiles $files, Place $place): ?array
    {
        $size = $files->size($place->mods().'/mod-settings.dat');
        if ($size === null) {
            return null;
        }
        $text = $size > 2_000_000 ? '' : (string) $files->head($place->mods().'/mod-settings.dat', 2_000_000);
        $all = strlen($text) === $size ? ModSettings::read($text) : null;

        return ['readable' => $all !== null, 'back' => (new History($files))->last(self::SETTINGS), 'sum' => sha1($text), 'values' => (object) ($all === null ? [] : ModSettings::values($all))];
    }

    public function configure(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', ...self::WRITE);
        $data = $request->validate(['sum' => ['required', 'string', 'size:40'], 'values' => ['required', 'array:startup,runtime-global,runtime-per-user'], 'values.*' => ['array', 'max:2000']]);

        return $this->put($request, $server, $place, $data['values'], $data['sum']);
    }

    public function unconfigure(Request $request, Server $server): JsonResponse
    {
        $place = $this->may($request, $server, 'mods', 'file.delete', ...self::WRITE);

        return $this->put($request, $server, $place, (new History(new ServerFiles($server)))->values(self::SETTINGS), null);
    }

    /** @param array<string, array<string, mixed>> $given  @param string|null $sum of the file it was read from; null: the way back */
    private function put(Request $request, Server $server, Place $place, array $given, ?string $sum): JsonResponse
    {
        $this->off($server);
        $count = $this->alone($server, function () use ($server, $place, $given, $sum): int {
            $files = new ServerFiles($server);
            $path = $place->mods().'/mod-settings.dat';
            $text = (string) $files->head($path, 2_000_001);
            throw_unless($sum === null || sha1($text) === $sum, new Refused('changed'));
            // The game writes this file anew when it starts or saves its settings.
            $all = ModSettings::read($text) ?? throw new Refused('unreadable');
            $now = ModSettings::values($all);
            foreach ($given as $group => $values) {
                foreach ($values as $name => $value) {
                    $is = $now[$group][$name] ?? null;
                    // The way back does not bring what a mod no longer has.
                    if ($sum === null && $is === null) {
                        unset($given[$group][$name]);

                        continue;
                    }
                    $value = is_string($is) ? $value ?? '' : $value;
                    $good = match (true) {
                        is_bool($is) => is_bool($value), is_int($is) => is_int($value), is_float($is) => (is_int($value) || is_float($value)) && is_finite((float) $value),
                        is_string($is) => is_string($value) && mb_strlen($value) <= 10_000 && mb_check_encoding($value, 'UTF-8') && (preg_match('/^#[0-9a-f]{8}$/D', $is) !== 1 || preg_match('/^#[0-9a-f]{8}$/D', $value) === 1), default => false
                    };
                    throw_unless($good, new Refused('value', 422, ['name' => mb_substr((string) $name, 0, 60)]));
                    $given[$group][$name] = $value;
                }
            }
            $new = ModSettings::write(ModSettings::with($all, $given));
            throw_if(ModSettings::read($new) === null, new Refused('unreadable'));
            // Raw bytes in the history would not survive its text; the values from before do.
            $old = [];
            foreach ($given as $group => $values) {
                $old[$group] = array_intersect_key($now[$group], $values);
            }
            $history = new History($files);
            $sum === null || $history->keep(self::SETTINGS, $old);
            $files->write($path, $new);
            $sum === null && $history->used(self::SETTINGS);

            return array_sum(array_map(count(...), $given));
        });
        $this->log($server, 'mod_settings', ['count' => $count]);

        return $this->index($request, $server);
    }

    private function keep(Request $request, Server $server, Place $place): void
    {
        $saves = SavesController::saves($server, $place);
        $saves->guard($request->user()->username);
        $saves->tidy(SavesController::kept());
    }

    private function allowed(Server $server): void
    {
        throw_if(Allowed::limit($server, 'mods', true) === false, new Refused('plan', 403));
    }
}
