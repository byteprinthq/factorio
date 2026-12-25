<?php

// The extension on a real panel and node with a pretended program of the game (game.py): tests/run.sh <panel>
declare(strict_types=1);

use Factorio\Account;
use Factorio\Change;
use Factorio\Job;
use Factorio\Plan;
use Factorio\Saves;
use Factorio\ServerFiles;
use Factorio\Watch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;

require __DIR__.'/setup.php';
$text = fn (string $path): string => (string) rescue(fn () => $files->getContent('/'.$path), '', false);
$names = function (string $folder) use ($files): array {
    $all = rescue(fn () => array_column($files->getDirectory('/'.$folder), 'name'), [], false);
    sort($all);

    return $all;
};
$field = fn (string $key): array => collect($json('sheet.fields'))->firstWhere('key', $key) ?? [];
$variable = fn (string $name): string => (string) $server->fresh()->resolvedVariables()->firstWhere('env_variable', $name)?->server_value;
$logged = fn (): array => array_map(fn (string $event): string => str_replace('server:factorio.', '', $event), DB::table('activity_logs')->where('event', 'like', 'server:factorio.%')->whereIn('id', DB::table('activity_log_subjects')->where('subject_id', $server->id)->where('subject_type', 'server')->pluck('activity_log_id'))->orderBy('id')->pluck('event')->all());
$rights = fn (object $user, array $list) => Subuser::query()->where('user_id', $user->id)->where('server_id', $server->id)->update(['permissions' => ['websocket.connect', ...array_values($list)]]);
$said = $last;

// factorio.com and the portal, as they answer; what goes to the node passes.
$archive = (string) file_get_contents(__DIR__.'/program.tar.xz');
$good = 'goodtoken1234567890abcdefabcd';
$sums = hash('sha256', $archive).'  factorio-headless_linux_2.0.76.tar.xz'."\n";
$zips = [];
$release = function (string $name, string $version, array $needs = ['base'], string $line = '2.1', array $more = []) use (&$zips): array {
    $zip = $zips["$name-$version"] = mod(['name' => $name, 'version' => $version, 'dependencies' => $needs, 'factorio_version' => $line], $more);

    return ['version' => $version, 'released_at' => '2026-01-01T00:00:00Z', 'sha1' => sha1($zip), 'download_url' => "/download/$name/$version", 'info_json' => ['factorio_version' => $line, 'dependencies' => $needs]];
};
$market = ['zz-top' => [$release('zz-top', '1.0.0', ['base >= 2.1', 'zz-lib >= 1.1.0', '? zz-foe']), $release('zz-top', '0.9.0', ['base'], '2.0')], 'zz-lib' => [$release('zz-lib', '1.0.0'), $release('zz-lib', '1.2.0'), $release('zz-lib', '2.0.0', ['base'], '2.0')],
    'zz-foe' => [$release('zz-foe', '1.0.0', ['! zz-lib'])], 'zz-lost' => [$release('zz-lost', '1.0.0', ['zz-nowhere'])]];
$world = (object) ['damaged' => false, 'leak' => false, 'away' => false, 'headless' => true];
Http::fake(function ($request) use ($market, &$zips, $files, $archive, &$sums, $good, $world) {
    $url = $request->url();
    $part = parse_url($url);
    parse_str($part['query'] ?? '', $query);
    $path = $part['path'] ?? '';
    if (str_ends_with($path, '/files/pull')) {
        $body = $request->data();
        $world->leak = $world->leak || str_contains((string) json_encode($body), $good);
        $what = str_contains($body['url'], '.tar.xz') ? $archive : $zips[basename((string) parse_url($body['url'], PHP_URL_PATH))];
        $files->putContent('/'.trim((string) ($body['root'] ?? $body['directory'] ?? ''), '/').'/'.$body['file_name'], $world->damaged ? strrev($what) : $what);

        return Http::response('', 204);
    }
    if ($world->away && in_array($part['host'] ?? '', ['mods.factorio.com', 'factorio.com', 'updater.factorio.com'], true)) {
        return Http::response('', 503);
    }

    return match ($part['host'] ?? '') {
        'mods.factorio.com' => match (true) {
            $path === '/api/bookmarks' => ($query['token'] ?? '') === $good ? Http::response([]) : Http::response(['message' => 'no'], 403),
            preg_match('#^/download/([^/]+)/(.+)$#', $path, $m) === 1 => ($query['token'] ?? '') === $good ? Http::response('', 302, ['Location' => "https://assets-mod.factorio.com/$m[1]-$m[2]"]) : Http::response('', 302, ['Location' => '/login?next=x']),
            preg_match('#^/api/mods/([^/]+)/full$#', $path, $m) === 1 => isset($market[$m[1]]) ? Http::response(['name' => $m[1], 'title' => strtoupper($m[1]), 'owner' => 'Test', 'downloads_count' => 1, 'summary' => "Line\none", 'releases' => $market[$m[1]]]) : Http::response([], 404),
            // The list leaves out what a mod needs.
            default => Http::response(['results' => array_map(fn (string $name): array => ['name' => $name, 'title' => $name, 'releases' => array_map(fn (array $one): array => ['info_json' => ['factorio_version' => $one['info_json']['factorio_version']]] + $one, $market[$name])], array_keys($market))]),
        },
        'assets-mod.factorio.com' => Http::response('', 200, ['Content-Length' => strlen($zips[basename($path)])]),
        'dl.factorio.com' => Http::response('', 200, ['Content-Length' => strlen($archive)]),
        'updater.factorio.com' => Http::response(['core-linux_headless64' => [['from' => '2.0.76', 'to' => '2.1.28'], ['from' => '0.12.0', 'to' => '1.0.0'], ['stable' => '2.1.28']]]),
        'factorio.com' => match (true) {
            str_contains($path, 'latest-releases') => Http::response(['stable' => ['headless' => '2.1.28'], 'experimental' => ['headless' => '2.1.28']]),
            str_contains($path, 'sha256sums') => Http::response($sums),
            $path === '/get-download/2.0.76/headless/linux64' => Http::response('', 302, ['Location' => 'https://dl.factorio.com/factorio-headless_linux_2.0.76.tar.xz?key=x']),
            default => Http::response('', 404),
        },
        default => null,
    };
});

try {
    // Who gets in, on every route. A viewer has only "view" and may list files.
    $copy = '20260101-000000-abcd';
    $sum = str_repeat('a', 40);
    $routes = [['GET', '/here', [], 200], ['GET', '/overview', [], 200], ['GET', '/now', [], 200], ['GET', '/newest', [], 200], ['GET', '/online', [], 403], ['GET', '/world', [], 403], ['POST', '/save', [], 403], ['POST', '/say', ['text' => 'x'], 403], ['GET', '/plans', [], 403], ['POST', '/plans', ['what' => 'restart', 'minutes' => 5], 403], ['DELETE', '/plans/1', [], 403],
        ['GET', '/settings', [], 403], ['PUT', '/settings', ['values' => ['name' => 'x'], 'sum' => $sum], 403], ['POST', '/settings/undo', [], 403], ['GET', '/map', [], 403], ['GET', '/map/now', [], 403], ['GET', '/map/pictures/1', [], 403], ['POST', '/map/preview', ['gen' => [], 'map' => [], 'wide' => 512, 'planet' => 'nauvis'], 403], ['POST', '/map', ['gen' => [], 'map' => [], 'name' => 'x'], 403],
        ['GET', '/saves', [], 403], ['POST', '/saves/choose', ['file' => 'x'], 403], ['POST', '/saves/keep', ['file' => 'x'], 403], ['POST', '/saves/double', ['file' => 'x', 'to' => 'y'], 403], ['POST', '/saves/rename', ['file' => 'x', 'to' => 'y'], 403], ['POST', '/saves/away', ['file' => 'x'], 403], ['POST', '/saves/upload', [], 403], ['POST', '/saves/take', ['file' => 'x.zip', 'to' => 'y'], 403], ['POST', '/saves/link', ['file' => 'x'], 403],
        ['POST', "/copies/$copy/back", [], 403], ['DELETE', "/copies/$copy", [], 403], ['GET', '/players', [], 403], ['POST', '/players', ['list' => 'ban', 'name' => 'x', 'in' => true], 403], ['POST', '/players/kick', ['name' => 'x'], 403], ['POST', '/players/whitelist', ['on' => true], 403],
        ['GET', '/mods', [], 403], ['GET', '/mods/search', [], 403], ['GET', '/mods/one', ['name' => 'x'], 403], ['GET', '/mods/updates', [], 403], ['POST', '/mods/plan', ['how' => 'updates'], 403], ['POST', '/mods/get', ['how' => 'updates'], 403], ['POST', '/mods/drop', ['name' => 'x'], 403], ['POST', '/mods/back', [], 403], ['POST', '/mods/turn', ['name' => 'x', 'on' => true], 403], ['POST', '/mods/upload', [], 403], ['POST', '/mods/take', ['file' => 'x.zip'], 403],
        ['POST', '/mods/key', ['name' => 'x', 'token' => $good], 403], ['DELETE', '/mods/key', [], 403], ['PUT', '/mods/settings', ['sum' => $sum, 'values' => ['startup' => []]], 403], ['POST', '/mods/settings/undo', [], 403], ['GET', '/version', [], 403], ['POST', '/version', ['version' => '2.0.76'], 403], ['POST', '/version/back', [], 403]];
    $file = (string) file_get_contents(__DIR__.'/../routes/server.php');
    // "resume" asks for the rights of the work it finds, and is tried further down.
    $is('every route is in this list', preg_match_all('/^Route::/m', $file), count($routes) + 1);
    $is('no limit without a name', 0, preg_match_all("/throttle:\d+,\d+'/", $file));
    foreach ($routes as [$method, $path, $body, $want]) {
        $is("viewer $method $path", $want, $ask($viewer, $method, $path, $body));
        $is("stranger $method $path", 404, $ask($stranger, $method, $path, $body));
        $is("nobody $method $path", 401, $ask(null, $method, $path, $body));
        if ($path !== '/here') {
            \Plans\Plans::$open = false;
            $is("closed $method $path", 403, $ask($full, $method, $path, $body));
            \Plans\Plans::$open = true;
        }
    }
    $is('nothing was logged', [], $logged());

    // Never started
    $is('first look', [200, 'offline', '2.1.28', 'world', ['save_new']], [$ask($full, 'GET', '/overview'), $json('state'), $json('version'), $json('save.name'), array_column($json('problems'), 'id')]);
    $is('without reading files', [200, false, null, []], [$ask($viewer, 'GET', '/overview'), $json('reads'), $json('version'), $json('problems')]);

    // Settings with the server off
    $is('settings', [200, true, ['my_own_key'], 20, false], [$ask($full, 'GET', '/settings'), $json('sheet.readable'), $json('sheet.others'), $field('max_players')['value'], $field('max_players')['open']]);
    $is('secrets stay on the server', [false, true, null], [str_contains((string) $last->getContent(), 'Old-Secret-1'), $field('game_password')['set'], $field('game_password')['value'] ?? null]);
    $sum = $json('sheet.sum');
    $is('save', [200, ['name', 'tags', 'auto_pause', 'game_password'], []], [$ask($full, 'PUT', '/settings', ['sum' => $sum, 'values' => ['name' => 'Ünï "x" $(id) ❤', 'tags' => ['one', 'two'], 'auto_pause' => false, 'game_password' => 'New-Secret-2']]), array_values(array_intersect(['name', 'tags', 'auto_pause', 'game_password'], $json('names'))), $json('later')]);
    $now = json_decode($text('data/server-settings.json'));
    $is('written, the rest is kept', [['one', 'two'], false, 'New-Secret-2', 'kept', '{"deep":1.0}'], [$now->tags, $now->auto_pause, $now->game_password, $now->_comment_name, json_encode($now->my_own_key, JSON_PRESERVE_ZERO_FRACTION)]);
    $is('the name belongs to the start', 'Ünï "x" $(id) ❤', $variable('SERVER_NAME'));
    $is('no password in the activity', false, str_contains((string) DB::table('activity_logs')->orderByDesc('id')->value('properties'), 'Secret'));
    $is('somebody else was faster', [409, 'changed'], [$ask($full, 'PUT', '/settings', ['sum' => $sum, 'values' => ['auto_pause' => true]]), $json('stop')]);
    $ask($full, 'GET', '/settings');
    $sum = $json('sheet.sum');
    foreach ([['max_players' => 5], ['autosave_interval' => -1], ['autosave_interval' => '5'], ['auto_pause' => 'yes'], ['allow_commands' => 'all'], ['tags' => ["a\nb"]], ['name' => "a\nb"], ['my_own_key' => 1], ['nothing' => 1], ['game_password' => str_repeat('x', 101)]] as $bad) {
        $code = $ask($full, 'PUT', '/settings', ['sum' => $sum, 'values' => $bad]);
        $is('refused '.json_encode($bad), true, in_array($code, [403, 422], true));
    }
    $is('nothing of that was written', $sum, sha1($text('data/server-settings.json')));
    $is('without the right for the start', [403, true], [$ask($some, 'PUT', '/settings', ['sum' => $sum, 'values' => ['name' => 'Else']]), in_array($json('stop'), ['startup', 'fixed'], true)]);
    $is('but the rest', 200, $ask($some, 'PUT', '/settings', ['sum' => $sum, 'values' => ['auto_pause' => true]]));
    $is('no password in what is kept', [true, false], [$names('.factorio/history') !== [], array_any($names('.factorio/history'), fn (string $one): bool => str_contains($text(".factorio/history/$one"), 'Secret'))]);
    $is('take back', [200, false], [$ask($full, 'POST', '/settings/undo'), json_decode($text('data/server-settings.json'))->auto_pause]);
    // Old passwords are kept nowhere, so the way back leaves the one there is.
    $is('and the one before', [200, ['game'], 'New-Secret-2', 'Factorio Server'], [$ask($full, 'POST', '/settings/undo'), json_decode($text('data/server-settings.json'))->tags, json_decode($text('data/server-settings.json'))->game_password, $variable('SERVER_NAME')]);
    $is('no more', [404, 'no_history'], [$ask($full, 'POST', '/settings/undo'), $json('stop')]);
    $kept = $text('data/server-settings.json');
    $files->putContent('/data/server-settings.json', '{"name": ');
    $is('broken: said and not written over', [200, false, 409], [$ask($full, 'GET', '/settings'), $json('sheet.readable'), $ask($full, 'PUT', '/settings', ['sum' => sha1('{"name": '), 'values' => ['auto_pause' => true]])]);
    $is('and on the overview', true, in_array('settings_broken', array_column($ask($full, 'GET', '/overview') === 200 ? $json('problems') : [], 'id'), true));
    $files->putContent('/data/server-settings.json', $kept);

    // A picture and a new map: only while it is off, and the start command is as before afterwards
    $line = $server->fresh()->startup;
    $is('map', [200, true, 9], [$ask($full, 'GET', '/map'), $json('exchange'), count($json('presets'))]);
    [$gen, $map] = [$json('mine.gen'), $json('mine.map')];
    // A file from another version: a resource this game does not know would stop it.
    $files->putContent('/data/map-gen-settings.json', '{"_comment": "mine", "autoplace_controls": {"coal": {"size": 2}, "old-ore": {"size": 3}}}');
    $is('preview', [200, 'running'], [$ask($full, 'POST', '/map/preview', ['gen' => $gen, 'map' => $map, 'seed' => 777, 'wide' => 512, 'planet' => 'nauvis']), $json('change.state')]);
    $is('one thing at a time', [409, 'changing'], [$ask($full, 'POST', '/map', ['gen' => $gen, 'map' => $map, 'name' => 'new-one', 'load' => true]), $json('stop')]);
    $is('nobody starts it meanwhile', DisplayException::class, rescue(fn () => app(SendsServerPower::class)->send($server, 'start') ?? 'sent', fn ($problem) => $problem::class, false));
    $done = $work();
    $is('drawn', ['done', $line, false], [$done->state, $server->fresh()->startup, in_array('job.sh', $names('.factorio'), true)]);
    $is('and off again', 'offline', $state());
    $given = json_decode($text('given.json'), true);
    $is('resources of another version are left out', [true, false, 'mine'], [isset($given['autoplace_controls']['coal']), isset($given['autoplace_controls']['old-ore']), $given['_comment'] ?? null]);
    $is('the program was told', true, array_any($told(), fn (string $one): bool => str_contains($one, '--generate-map-preview') && str_contains($one, '--map-gen-seed 777')));
    $is('seen', [200, 777, 286053], [$ask($full, 'GET', '/map/now'), $json('pictures.0.seed'), $json('pictures.0.amounts.coal')]);
    $picture = $json('pictures.0.id');
    $is('the picture', [200, 'image/png', true], [$ask($full, 'GET', "/map/pictures/$picture"), $last->headers->get('Content-Type'), str_starts_with((string) $last->getContent(), "\x89PNG")]);
    $is('no other file', [404, 404], [$ask($full, 'GET', '/map/pictures/1'), $ask($full, 'GET', '/map/pictures/..%2f1')]);
    $is('new map', 200, $ask($full, 'POST', '/map', ['gen' => $gen, 'map' => $map, 'name' => 'new-one', 'load' => true]));
    $is('made and chosen', ['done', 'new-one', $line, ['new-one.zip']], [$work()->state, $variable('SAVE_NAME'), $server->fresh()->startup, $names('saves')]);
    $is('the name is there already', [409, 'name_taken'], [$ask($full, 'POST', '/map', ['gen' => $gen, 'map' => $map, 'name' => 'New-One', 'load' => false]), $json('stop')]);
    foreach (['../x', 'a b', '_autosave9', "x\ny", '', str_repeat('a', 200)] as $bad) {
        $is('name of a map '.json_encode($bad), 422, $ask($full, 'POST', '/map', ['gen' => $gen, 'map' => $map, 'name' => $bad, 'load' => false]));
    }
    foreach ([['width' => 'x'], ['starting_area' => 1e99], ['autoplace_controls' => ['coal' => ['size' => 'x; rm -rf /']]]] as $bad) {
        $is('values '.json_encode($bad), 422, $ask($full, 'POST', '/map/preview', ['gen' => $bad + $gen, 'map' => $map, 'wide' => 512, 'planet' => 'nauvis']));
    }
    $is('no exchange string', [422, 'bad_exchange'], [$ask($full, 'POST', '/map/preview', ['exchange' => '>>>$(id)<<<', 'wide' => 512, 'planet' => 'nauvis']), $json('stop')]);
    $is('one of a newer version', 200, $ask($full, 'POST', '/map/preview', ['exchange' => '>>>bad'.str_repeat('A', 40).'<<<', 'wide' => 512, 'planet' => 'nauvis']));
    $done = $work();
    $is('the reason of the program', ['failed', 'job_failed', true, $line], [$done->state, $done->why, str_contains(((array) $done->shown()['about'])['reason'] ?? '', 'newer version'), $server->fresh()->startup]);
    // Somebody switches it off in the middle, or the machine kills it
    $files->putContent('/slow-program', 'x');
    $ask($full, 'POST', '/map/preview', ['gen' => $gen, 'map' => $map, 'wide' => 512, 'planet' => 'nauvis']);
    (new Factorio\Work(Change::query()->where('server_id', $server->id)->latest('id')->value('id')))->handle();
    // The script goes when it begins. A kill before that finds nothing to end, and the node starts it all the same.
    $until(fn (): bool => $state() !== 'offline' && ! in_array('job.sh', $names('.factorio'), true), 60);
    Daemon::server($server)->power('kill');
    $done = $work(60);
    $files->deleteFiles('/', ['slow-program']);
    $is('killed: said and put back', ['failed', 'job_lost', $line, false], [$done->state, $done->why, $server->fresh()->startup, in_array('job.sh', $names('.factorio'), true)]);
    // The person loses the right while it waits
    $ask($full, 'POST', '/map/preview', ['gen' => $gen, 'map' => $map, 'wide' => 512, 'planet' => 'nauvis']);
    $rights($full, array_diff($all, ['ext.factorio.map']));
    $is('the right is gone', ['failed', 'rights'], [($done = $work())->state, $done->why]);
    $rights($full, $all);

    // On
    $power('start');
    $is('running', 'running', $state());
    $is('nothing is wrong', [200, []], [$ask($full, 'GET', '/overview'), array_column($json('problems'), 'id')]);
    if ($ask($full, 'GET', '/online') !== 200 || $json('online') === null) {
        echo 'the console: ', json_encode([array_slice(Daemon::server($server)->logs(40), -12), array_slice($told(), -3), $server->fresh()->startup]), "\n";
    }
    $is('online', [200, ['Mara', 'Tom.K']], [$ask($full, 'GET', '/online'), $json('online.players')]);
    $is('age and evolution', [200, 93784, 0.4512], [$ask($full, 'GET', '/world'), $json('time'), $json('evolution.0.factor')]);
    $is('a map waits for the end of the game', [409, 'running'], [$ask($full, 'POST', '/map/preview', ['gen' => $gen, 'map' => $map, 'wide' => 512, 'planet' => 'nauvis']), $json('stop')]);
    $is('saved', 204, $ask($full, 'POST', '/save'));
    $files->putContent('/no-save', 'x');
    $is('not saved: no copy', [409, 'not_saved', []], [$ask($full, 'POST', '/saves/keep', ['file' => 'saves/new-one']), $json('stop'), $names('.factorio/saves')]);
    $files->deleteFiles('/', ['no-save']);
    $is('said', 204, $ask($full, 'POST', '/say', ['text' => "/quit\n[img=x] hello"]));
    $is('and is no command', '/shout quit (img=x) hello', $told()[array_key_last($told())]);
    $is('nothing to say', 422, $ask($full, 'POST', '/say', ['text' => '/ ']));
    $ask($full, 'GET', '/settings');
    $is('settings while it runs', [200, ['auto_pause', 'autosave_slots']], [$ask($full, 'PUT', '/settings', ['sum' => $json('sheet.sum'), 'values' => ['auto_pause' => false, 'allow_commands' => 'false', 'autosave_slots' => 7, 'game_password' => 'Third-3']]), array_values(array_diff($json('later'), ['game_password']))]);
    $is('told to the game, but no password', [true, false], [in_array('/config set allow-commands false', $told(), true), str_contains(implode($told()), 'Third-3')]);

    // Players
    $is('admin', [200, ['mara']], [$ask($full, 'POST', '/players', ['list' => 'admin', 'name' => 'Mara', 'in' => true]), array_column($json('admin.list'), 'name')]);
    $is('no more', [200, []], [$ask($full, 'POST', '/players', ['list' => 'admin', 'name' => 'Mara', 'in' => false]), $json('admin.list')]);
    $is('ban', [200, 'too loud'], [$ask($full, 'POST', '/players', ['list' => 'ban', 'name' => 'Eve', 'in' => true, 'reason' => "too\nloud"]), $json('ban.list.0.reason')]);
    $is('pardon', [200, 0], [$ask($full, 'POST', '/players', ['list' => 'ban', 'name' => 'Eve', 'in' => false]), $json('ban.count')]);
    $is('kick', [204, 404, 'not_there'], [$ask($full, 'POST', '/players/kick', ['name' => 'Mara', 'reason' => 'bye']), $ask($full, 'POST', '/players/kick', ['name' => 'Mara']), $json('stop')]);
    foreach (['a b', '', '../x', "a\n/quit", 'é'] as $bad) {
        $is('player '.json_encode($bad), 422, $ask($full, 'POST', '/players', ['list' => 'ban', 'name' => $bad, 'in' => true]));
    }
    $is('white list', [200, ['tom.k']], [$ask($full, 'POST', '/players', ['list' => 'white', 'name' => 'Tom.K', 'in' => true]), array_column($json('white.list'), 'name')]);
    $is('switched on', [200, true, true], [$ask($full, 'POST', '/players/whitelist', ['on' => true]), $json('whitelisted'), str_contains($server->fresh()->startup, '--use-server-whitelist')]);
    $is('for whom the start is closed', 403, $ask($some, 'POST', '/players/whitelist', ['on' => false]));
    $is('switched off, the line is as before', [200, $line], [$ask($full, 'POST', '/players/whitelist', ['on' => false]), $server->fresh()->startup]);

    // Saves while it runs
    foreach (['away', 'rename'] as $what) {
        $is("not while it runs: $what", [409, 'running'], [$ask($full, 'POST', "/saves/$what", ['file' => 'saves/new-one', 'to' => 'else']), $json('stop')]);
    }
    $is('double', [200, ['new-one.zip', 'second.zip']], [$ask($full, 'POST', '/saves/double', ['file' => 'saves/new-one', 'to' => 'second']), $names('saves')]);
    $is('choose without the right of the panel', [403, 'startup'], [$ask($some, 'POST', '/saves/choose', ['file' => 'saves/second']), $json('stop')]);
    $is('choose', [200, 'second'], [$ask($full, 'POST', '/saves/choose', ['file' => 'saves/second']), $json('next')]);
    $is('the owner and the administrator', [200, 200], [$ask($owner, 'POST', '/saves/choose', ['file' => 'saves/new-one']), $ask($admin, 'POST', '/saves/choose', ['file' => 'saves/second'])]);
    foreach (['../made', 'data/x', '/etc/passwd', "saves/a\nb", '.factorio/saves/x', 'saves/../made'] as $bad) {
        $is("no way out: $bad", true, in_array($ask($full, 'POST', '/saves/link', ['file' => $bad]), [404, 422], true));
    }
    \Plans\Plans::$limits = ['copies' => 1];
    $is('one copy', 200, $ask($full, 'POST', '/saves/keep', ['file' => 'saves/second']));
    $is('no more than the plan', [409, 'copies_full'], [$ask($full, 'POST', '/saves/keep', ['file' => 'saves/second']), $json('stop')]);
    \Plans\Plans::$limits = [];
    $files->putContent('/saves/_autosave1.zip', save());
    $is('an autosave gets a name of its own', [200, 1], [$ask($full, 'POST', '/saves/choose', ['file' => 'saves/_autosave1']), preg_match('/^autosave1-\d{8}-\d{6}$/', (string) $json('next'))]);
    $ask($full, 'POST', '/saves/choose', ['file' => 'saves/new-one']);
    $is('a link', [200, true], [$ask($full, 'POST', '/saves/link', ['file' => 'saves/second']), str_contains((string) $json('url'), '/download/file?token=')]);

    // What is uploaded is looked at
    $is('where to', [200, '.factorio/arrivals'], [$ask($full, 'POST', '/saves/upload'), $json('folder')]);
    $take = function (string $name, string $what, string $to = 'brought') use ($files, $ask, $full, $json): array {
        $files->putContent("/.factorio/arrivals/$name", $what);

        return [$ask($full, 'POST', '/saves/take', ['file' => $name, 'to' => $to]), $json('stop')];
    };
    $is('newer', [422, 'save_newer'], $take('a.zip', save('2.1.29')));
    $is('no save', [422, 'not_a_save'], $take('b.zip', 'PK'));
    $is('a way out in it', [409, 'archive'], array_replace($take('c.zip', save('2.1.28', ['base' => '2.1.28'], ['more' => ['../../evil' => 'x']])), []));
    $is('a bomb', [409, 'archive'], $take('d.zip', bomb(save())));
    $is('a good one', [200, null], $take('e.zip', save(), 'brought'));
    $is('the name is taken', [409, 'name_taken'], $take('f.zip', save(), 'brought'));
    $is('nothing is left lying', ['f.zip'], $names('.factorio/arrivals'));
    $files->deleteFiles('/.factorio/arrivals', ['f.zip']);

    // While it stops, the game is writing: no copy of half a file
    $files->putContent('/slow-stop', 'x');
    Daemon::server($server)->power('stop');
    $is('stopping', true, $until(fn (): bool => $state() === 'stopping', 15));
    $is('no copy while it stops', [409, 'stopping'], [$ask($full, 'POST', '/saves/keep', ['file' => 'saves/new-one']), $json('stop')]);
    $until(fn (): bool => $state() === 'offline', 60);
    $files->deleteFiles('/', ['slow-stop']);
    $power('start');

    // What is planned
    $is('plan', [200, 1], [$ask($full, 'POST', '/plans', ['what' => 'restart', 'minutes' => 5, 'message' => 'Back "soon"']), count($json('plans'))]);
    $plan = Plan::query()->where('server_id', $server->id)->first();
    Watch::one($plan);
    Watch::one($plan->refresh());
    $is('warned once', 1, count(array_filter($told(), fn (string $one): bool => str_starts_with($one, '/shout ') && str_contains($one, 'Back "soon"'))));
    $is('called off, and that is said', [200, 0, '/shout The restart is called off.'], [$ask($full, 'DELETE', "/plans/$plan->id"), count($json('plans')), $told()[array_key_last($told())]]);
    $due = function (array $with = []) use ($server, $full): Plan {
        Plan::query()->where('server_id', $server->id)->delete();
        $plan = new Plan;
        $plan->forceFill($with + ['server_id' => $server->id, 'user_id' => $full->id, 'at' => time() - 1, 'what' => 'save', 'clock' => null, 'days' => null, 'zone' => null, 'message' => null, 'said' => [], 'note' => null])->save();

        return $plan->refresh();
    };
    $after = fn (): ?Plan => Plan::query()->where('server_id', $server->id)->first();
    $saves = fn (): int => count(array_keys($told(), '/server-save', true));
    $before = $saves();
    $plan = $due();
    $twin = Plan::query()->find($plan->id);
    Watch::one($plan);
    Watch::one($twin);
    $is('two workers, one save, and it is over', [$before + 1, null], [$saves(), $after()]);
    \Plans\Plans::$open = false;
    Watch::one($due(['clock' => '04:00', 'days' => '1234567', 'zone' => 'UTC']));
    \Plans\Plans::$open = true;
    $is('closed: nothing, and tomorrow again', [$before + 1, 'closed', true], [$saves(), $after()->note, $after()->at > time()]);
    Watch::one($due(['at' => time() - 4000]));
    $is('far too late', [$before + 1, 'skipped'], [$saves(), $after()->note]);
    $rights($full, array_diff($all, ['ext.factorio.restart']));
    Watch::one($due());
    $is('the right is gone', [$before + 1, 'rights', null], [$saves(), $after()->note, $after()->at]);
    $rights($full, $all);
    $lock = Cache::lock('factorio:files:'.$server->id, 60);
    $lock->get();
    $is('pressed twice', [409, 'busy'], [$ask($full, 'POST', '/saves/double', ['file' => 'saves/new-one', 'to' => 'again']), $json('stop')]);
    $lock->release();
    $copies = count($names('.factorio/saves'));
    Watch::one($due(['what' => 'copy', 'clock' => '04:00', 'days' => '1', 'zone' => 'Europe/Vienna']));
    $is('a copy by plan', [$copies + 1, null, 1], [count($names('.factorio/saves')), $after()->note, (int) (new DateTimeImmutable('@'.$after()->at))->setTimezone(new DateTimeZone('Europe/Vienna'))->format('N')]);
    $starts = count(array_filter($told(), fn (string $one): bool => str_starts_with($one, 'start ')));
    Watch::one($due(['what' => 'restart']));
    $is('restarted by plan', true, $until(fn (): bool => count(array_filter($told(), fn (string $one): bool => str_starts_with($one, 'start '))) === $starts + 1 && $state() === 'running', 60));
    foreach ([['what' => 'stop', 'minutes' => 1], ['what' => 'message', 'minutes' => 1], ['what' => 'save', 'clock' => '25:00', 'days' => '1', 'zone' => 'UTC'], ['what' => 'save', 'clock' => '04:00', 'days' => '9', 'zone' => 'UTC'], ['what' => 'save', 'clock' => '04:00', 'days' => '1', 'zone' => 'Moon']] as $bad) {
        $is('plan '.json_encode($bad), 422, $ask($full, 'POST', '/plans', $bad));
    }
    Plan::query()->where('server_id', $server->id)->delete();

    // Off: away and back, a full disk
    $is('mods wait for the end of the game', [409, 'running'], [$ask($full, 'POST', '/mods/turn', ['name' => 'space-age', 'on' => false]), $json('stop')]);
    $is('the version too', [409, 'running'], [$ask($full, 'POST', '/version', ['version' => '2.0.76']), $json('stop')]);
    $power('stop');
    $is('away', [200, false], [$ask($full, 'POST', '/saves/away', ['file' => 'saves/second']), in_array('second.zip', $names('saves'), true)]);
    $gone = collect($json('copies'))->firstWhere('why', 'removed')['id'];
    $is('back', [200, true], [$ask($full, 'POST', "/copies/$gone/back"), in_array('second.zip', $names('saves'), true)]);
    $is('the copy goes', [200, 404], [$ask($full, 'DELETE', "/copies/$gone"), $ask($full, 'DELETE', "/copies/$gone")]);
    $is('no such copy', [404, 404], [$ask($full, 'POST', '/copies/..%2f..%2fsaves/back'), $ask($full, 'POST', '/copies/20200101-000000-abcd/back')]);
    $is('renamed, and the start follows', [200, 'better', 'better'], [$ask($full, 'POST', '/saves/rename', ['file' => 'saves/new-one', 'to' => 'better']), $json('next'), $variable('SAVE_NAME')]);
    $files->putContent('/saves/large.zip', save('2.1.28', ['base' => '2.1.28'], ['more' => ['world/x' => random_bytes(8_000_000)]]));
    $limit = function (int $mib) use ($server): void {
        $server->newQuery()->whereKey($server->id)->update(['disk' => $mib]);
        retry(3, fn () => Daemon::server($server->fresh())->sync(), 2000);
    };
    $used = json_decode((string) json_encode(Daemon::server($server)->details()), true)['utilization']['disk_bytes'];
    $limit(intdiv($used, 1048576) + 3);
    $before = [$names('saves'), $names('.factorio/saves')];
    $is('a full disk', [409, 'disk_full'], [$ask($full, 'POST', '/saves/keep', ['file' => 'saves/large']), $json('stop')]);
    $is('nothing is half done', $before, [$names('saves'), $names('.factorio/saves')]);
    $limit(500);
    $files->deleteFiles('/saves', ['large.zip']);

    // Mods
    $is('a wrong token', [422, 'key_refused', 0], [$ask($full, 'POST', '/mods/key', ['name' => 'me', 'token' => 'wrongtoken1234567890']), $json('stop'), Account::query()->whereKey($server->id)->count()]);
    $is('no key: nothing is fetched', [409, 'no_key'], [$ask($full, 'POST', '/mods/get', ['how' => 'one', 'name' => 'zz-top']), $json('stop')]);
    $is('the key', [200, ['name' => 'me', 'good' => true], false], [$ask($full, 'POST', '/mods/key', ['name' => 'me', 'token' => $good]), $json('account'), str_contains((string) $last->getContent(), $good)]);
    $is('kept encrypted, in no log', [false, 0], [str_contains((string) DB::table('factorio_accounts')->where('server_id', $server->id)->value('token'), $good), DB::table('activity_logs')->where('properties', 'like', "%$good%")->count()]);
    $is('what would come', [200, ['zz-lib', 'zz-top'], ['1.2.0', '1.0.0']], [$ask($full, 'POST', '/mods/plan', ['how' => 'one', 'name' => 'zz-top']), collect($json('files'))->sortBy('name')->pluck('name')->all(), collect($json('files'))->sortBy('name')->pluck('version')->all()]);
    \Plans\Plans::$limits = ['mods' => false];
    $is('not in the plan', [403, 'plan'], [$ask($full, 'POST', '/mods/get', ['how' => 'one', 'name' => 'zz-top']), $json('stop')]);
    \Plans\Plans::$limits = [];
    $is('get', 200, $ask($full, 'POST', '/mods/get', ['how' => 'one', 'name' => 'zz-top']));
    $is('no start while the mods change', DisplayException::class, rescue(fn () => app(SendsServerPower::class)->send($server, 'start') ?? 'sent', fn ($problem) => $problem::class, false));
    $is('there', ['done', ['mod-list.json', 'zz-lib_1.2.0.zip', 'zz-top_1.0.0.zip'], false], [$work()->state, $names('mods'), $world->leak]);
    $is('what does not go together', [409, 'against'], [$ask($full, 'POST', '/mods/get', ['how' => 'one', 'name' => 'zz-foe']), $json('stop')]);
    $is('what is not in the portal', [404, 'not_in_portal'], [$ask($full, 'POST', '/mods/get', ['how' => 'one', 'name' => 'zz-lost']), $json('stop')]);
    $is('nothing new', [409, 'nothing_new'], [$ask($full, 'POST', '/mods/get', ['how' => 'updates']), $json('stop')]);
    $on = fn (): array => collect($json('list'))->pluck('on', 'name')->all();
    $is('off', [200, false], [$ask($full, 'POST', '/mods/turn', ['name' => 'zz-lib', 'on' => false]), $on()['zz-lib']]);
    $is('its own parts', [200, false], [$ask($full, 'POST', '/mods/turn', ['name' => 'space-age', 'on' => false]), collect($json('own'))->firstWhere('name', 'space-age')['on']]);
    $is('never base', true, in_array($ask($full, 'POST', '/mods/turn', ['name' => 'base', 'on' => false]), [404, 409, 422], true));
    $before = [$names('mods'), $text('mods/mod-list.json')];
    $world->damaged = true;
    $ask($full, 'POST', '/mods/get', ['how' => 'one', 'name' => 'zz-lib', 'version' => '1.0.0']);
    $is('damaged on the way: nothing changes', ['failed', 'mod_damaged', $before], [($done = $work())->state, $done->why, [$names('mods'), $text('mods/mod-list.json')]]);
    $world->damaged = false;
    $ask($full, 'POST', '/mods/get', ['how' => 'one', 'name' => 'zz-lib', 'version' => '1.0.0']);
    $is('another version', ['done', true, false], [$work()->state, in_array('zz-lib_1.0.0.zip', $names('mods'), true), in_array('zz-lib_1.2.0.zip', $names('mods'), true)]);
    $ask($full, 'POST', '/mods/back');
    $is('and back', ['undone', $before], [$work()->state, [$names('mods'), $text('mods/mod-list.json')]]);
    $bring = function (string $name, string $zip) use ($files, $ask, $full, $json, $work): array {
        $files->putContent("/.factorio/arrivals/$name", $zip);
        $code = $ask($full, 'POST', '/mods/take', ['file' => $name]);
        $why = $json('stop');
        $work();

        return [$code, $why];
    };
    $is('uploaded', [200, null], $bring('mine.zip', mod(['name' => 'mine', 'version' => '3.0.1'])));
    $is('and there', true, in_array('mine_3.0.1.zip', $names('mods'), true));
    $is('for another line', [422, 'mod_other_line'], $bring('old.zip', mod(['name' => 'old', 'version' => '1.0.0', 'factorio_version' => '1.1'])));
    $is('a way out', true, in_array($bring('evil.zip', mod(['name' => 'evil', 'version' => '1.0.0'], ['../../x' => 'y']))[1], ['archive', 'not_a_mod'], true));
    $is('a bomb', [409, 'archive'], $bring('bomb.zip', bomb(mod(['name' => 'boom', 'version' => '1.0.0']))));
    $is('nothing is left lying', [], $names('.factorio/arrivals'));

    // Settings of mods, byte for byte
    $files->putContent('/mods/mod-settings.dat', settings());
    $is('settings of mods', [200, true, true, -7], [$ask($full, 'GET', '/mods'), $json('settings.readable'), data_get($json('settings.values'), ['startup', 'a-switch']), data_get($json('settings.values'), ['startup', 'a-number'])]);
    $first = $json('settings.sum');
    $is('changed', [200, false], [$ask($full, 'PUT', '/mods/settings', ['sum' => $first, 'values' => ['startup' => ['a-switch' => false, 'a-number' => 9]]]), data_get($json('settings.values'), ['startup', 'a-switch'])]);
    $is('somebody else was faster', [409, 'changed'], [$ask($full, 'PUT', '/mods/settings', ['sum' => $first, 'values' => ['startup' => ['a-switch' => false]]]), $json('stop')]);
    $sum = $json('settings.sum') ?? ($ask($full, 'GET', '/mods') === 200 ? $json('settings.sum') : '');
    foreach ([['startup' => ['a-switch' => 1]], ['startup' => ['a-number' => 'x']], ['startup' => ['not-there' => 1]], ['startup' => ['a-colour' => 'red']]] as $bad) {
        $is('refused '.json_encode($bad), 422, $ask($full, 'PUT', '/mods/settings', ['sum' => $sum, 'values' => $bad]));
    }
    $is('taken back, every byte is as before', [200, $first], [$ask($full, 'POST', '/mods/settings/undo'), sha1($text('mods/mod-settings.dat'))]);
    $files->putContent('/mods/mod-settings.dat', substr(settings(), 0, -9));
    $is('not understood: left alone', [200, false, 409], [$ask($full, 'GET', '/mods'), $json('settings.readable'), $ask($full, 'PUT', '/mods/settings', ['sum' => $json('settings.sum'), 'values' => ['startup' => ['a-switch' => false]]])]);
    $files->deleteFiles('/mods', ['mod-settings.dat']);
    $is('drop', [200, 'done', false], [$ask($full, 'POST', '/mods/drop', ['name' => 'mine']), $work()->state, in_array('mine_3.0.1.zip', $names('mods'), true)]);
    $files->putContent('/saves/better.zip', save('2.1.28', ['base' => '2.1.28', 'zz-lib' => '1.0.0']));
    $is('what the save needs', 200, $ask($full, 'POST', '/mods/get', ['how' => 'save']));
    $is('is there and on, the rest is off', ['done', ['zz-lib' => true, 'zz-top' => false]], [$work()->state, $ask($full, 'GET', '/mods') === 200 ? $on() : null]);
    $world->away = true;
    Cache::flush(); // only the one of this process
    $is('the portal is away', [503, 'portal_away'], [$ask($full, 'POST', '/mods/plan', ['how' => 'one', 'name' => 'zz-top']) === 409 ? 503 : $last->getStatusCode(), $json('stop')]);
    $is('and factorio.com', [200, null], [$ask($full, 'GET', '/version'), $json('all')]);
    $world->away = false;
    Cache::flush();
    $is('the key goes', [200, null, 0], [$ask($full, 'DELETE', '/mods/key'), $json('account'), Account::query()->whereKey($server->id)->count()]);

    // Another version, with a copy first and the way back
    $is('versions', [200, '2.1.28', ['2.1.28', '2.0.76']], [$ask($full, 'GET', '/version'), $json('now'), $json('all')]);
    $is('not a version', 404, $ask($full, 'POST', '/version', ['version' => '../2.0.76']));
    $is('one that is not given out', [404, 'no_version'], [$ask($full, 'POST', '/version', ['version' => '2.1.27']), $json('stop')]);
    $is('the same', [409, 'same_version'], [$ask($full, 'POST', '/version', ['version' => '2.1.28']), $json('stop')]);
    $before = [$names('data'), $names('bin/x64'), $names('mods'), $names('saves'), sha1($text('data/server-settings.json')), $text('data/base/info.json'), sha1($text('bin/x64/factorio'))];
    $right = $sums;
    $sums = str_repeat('0', 64).'  factorio-headless_linux_2.0.76.tar.xz'."\n";
    $ask($full, 'POST', '/version', ['version' => '2.0.76']);
    $is('a wrong checksum: nothing changes', ['failed', 'damaged', $before], [($done = $work())->state, $done->why, [$names('data'), $names('bin/x64'), $names('mods'), $names('saves'), sha1($text('data/server-settings.json')), $text('data/base/info.json'), sha1($text('bin/x64/factorio'))]]);
    $sums = $right;
    $copies = count($names('.factorio/saves'));
    $is('begun', 200, $ask($full, 'POST', '/version', ['version' => '2.0.76']));
    $is('viewer may not finish it', 404, $ask($viewer, 'POST', '/resume'));
    $done = $work();
    $is('changed', ['done', '2.0.76', $copies + 1], [$done->state, $ask($full, 'GET', '/version') === 200 ? $json('now') : null, count($names('.factorio/saves'))]);
    $is('the settings are still ours, the newer part of the game is away', [$before[4], false, true], [sha1($text('data/server-settings.json')), in_array('space-age', $names('data'), true), in_array('changelog.txt', $names('data'), true)]);
    $is('the save is newer now: said', [200, true], [$ask($full, 'GET', '/overview'), in_array('save_newer', array_column($json('problems'), 'id'), true)]);
    $is('and not chosen', [409, 'save_newer'], [$ask($full, 'POST', '/saves/choose', ['file' => 'saves/second']), $json('stop')]);
    $is('the way back', 200, $ask($full, 'POST', '/version/back'));
    $work();
    $is('everything is as before', $before, [$names('data'), $names('bin/x64'), $names('mods'), $names('saves'), sha1($text('data/server-settings.json')), $text('data/base/info.json'), sha1($text('bin/x64/factorio'))]);
    $is('no second way back', [404, 409], [$ask($full, 'POST', '/version/back') === 404 ? 404 : ($last->getStatusCode() === 409 ? 404 : $last->getStatusCode()), 409]);

    // A change that broke off while the server runs waits for a person
    $ask($full, 'POST', '/version', ['version' => '2.0.76']);
    $change = Change::query()->where('server_id', $server->id)->latest('id')->first();
    $change->forceFill(['state' => 'halted', 'why' => 'running'])->save();
    $is('halted: seen by all, finished only by who may', [200, 'halted', 403], [$ask($viewer, 'GET', '/now'), $json('change.state'), $ask($viewer, 'POST', '/resume')]);
    $is('go on', [200, 'done'], [$ask($full, 'POST', '/resume'), $work()->state]);
    $ask($full, 'POST', '/version/back');
    $work();

    // Whatever stands in our own folder: nothing of it is believed
    $files->createDirectory('pictures', '/.factorio');
    $files->putContent('/.factorio/pictures/5.png', '<script>');
    $files->putContent('/.factorio/pictures/5.json', '{"seed": "x", "planet": "<b>", "amounts": {"a": "b"}}');
    $files->createDirectory('20260101-000000-abcd', '/.factorio/saves');
    $files->putContent('/.factorio/saves/20260101-000000-abcd/note.json', '[]');
    $is('a wrong picture', [200, 404], [$ask($full, 'GET', '/map/now'), $ask($full, 'GET', '/map/pictures/5')]);
    $is('a half copy', [200, false], [$ask($full, 'GET', '/saves'), collect($json('copies'))->firstWhere('id', '20260101-000000-abcd')['good'] ?? null]);

    // The calendar of Planner asks
    $is('texts of what was done', [], array_values(array_filter(array_unique($logged()), fn (string $one): bool => trans("ext-factorio::activity.server.factorio.$one") === "ext-factorio::activity.server.factorio.$one" && trans("activity.server.factorio.$one") === "activity.server.factorio.$one" && ! array_key_exists($one, (require __DIR__.'/../resources/activity/en/activity.php')['server']['factorio']))));

    // Another game, and nothing at all
    $files->deleteFiles('/', ['bin', 'data', 'mods', 'saves', '.factorio']);
    foreach (['/overview', '/settings', '/map', '/saves', '/players', '/mods', '/version', '/plans'] as $path) {
        $is("nothing there $path", 200, $ask($full, 'GET', $path));
    }
    $server->fresh()->forceFill(['startup' => './other'])->save();
    $is('another game', [[200, false], [404, 'game']], [[$ask($full, 'GET', '/here'), $json('fits')], [$ask($full, 'GET', '/overview'), $json('stop')]]);
    // Removing the server takes its rows along.
    $id = $server->id;
    $clean();
    $is('nothing is left', [0, 0, 0], [Plan::query()->where('server_id', $id)->count(), Change::query()->where('server_id', $id)->count(), Account::query()->whereKey($id)->count()]);
} catch (Throwable $problem) {
    $wrong++;
    echo $problem, "\n";
}
if (($argv[1] ?? '') !== 'keep') {
    $clean();
}
echo $wrong === 0 ? "All $asked right.\n" : "$wrong of $asked wrong.\n";
exit($wrong === 0 ? 0 : 1);
