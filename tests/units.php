<?php

// Everything that reads and writes files or commands, without a panel: php tests/units.php [folder with an unpacked game]
declare(strict_types=1);

use Factorio\Ask;
use Factorio\Beginning;
use Factorio\Bound;
use Factorio\Checks;
use Factorio\Console;
use Factorio\Job;
use Factorio\Lua;
use Factorio\Mods;
use Factorio\ModSettings;
use Factorio\Needs;
use Factorio\Place;
use Factorio\Plain;
use Factorio\Plan;
use Factorio\PlayersController;
use Factorio\Portal;
use Factorio\Program;
use Factorio\Refused;
use Factorio\SaveFile;
use Factorio\Saves;
use Factorio\Say;
use Factorio\Sheet;

// The panel's vendor folder gives the helpers of the framework; nothing else of the panel is used.
require (getenv('PANEL') ?: '/app').'/vendor/autoload.php';
spl_autoload_register(function (string $class): void {
    $file = __DIR__.'/../php/'.substr($class, 9).'.php';
    str_starts_with($class, 'Factorio\\') && is_file($file) && require_once $file;
}, prepend: true);
require __DIR__.'/made.php';

$asked = $wrong = 0;
$is = function (string $what, mixed $want, mixed $have) use (&$asked, &$wrong): void {
    $asked++;
    if ($want !== $have) {
        $wrong++;
        echo "WRONG $what\n  wanted ", json_encode($want, JSON_INVALID_UTF8_SUBSTITUTE), "\n  got    ", json_encode($have, JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    }
};
$no = function (Closure $work): ?string {
    try {
        $work();
    } catch (Refused $problem) {
        return $problem->getMessage();
    }

    return null;
};

// The start command of the official egg and of the others
$official = 'if [ ! -f "./saves/{{SAVE_NAME}}.zip" ]; then ./bin/x64/factorio --create ./saves/{{SAVE_NAME}}.zip --map-gen-settings data/map-gen-settings.json --map-settings data/map-settings.json; fi; '
    .'./bin/x64/factorio --port {{SERVER_PORT}} --server-settings data/server-settings.json --start-server saves/{{SAVE_NAME}}.zip';
$is('the official command', ['save' => 'saves/{{SAVE_NAME}}.zip', 'settings' => 'data/server-settings.json', 'map_gen' => 'data/map-gen-settings.json', 'map' => 'data/map-settings.json'], Bound::inCommand($official));
$is('quoted paths', ['save' => 'my saves/a b.zip', 'mods' => '/home/container/mods'], Bound::inCommand('./bin/x64/factorio --start-server "my saves/a b.zip" --mod-directory=/home/container/mods'));
$is('the newest', [], Bound::inCommand('./bin/x64/factorio --start-server-load-latest --port 1'));
$is('what the egg writes', ['set.name' => '{{SERVER_NAME}}', 'set.max_players' => '{{MAX_SLOTS}}', 'set.auto' => 'true'],
    Bound::inFile('{"data/server-settings.json": {"parser": "json", "find": {"name": "{{server.build.env.SERVER_NAME}}", "max_players": "{{env.MAX_SLOTS}}", "auto": true, "deep": {"x": 1}}}, "other.json": {"find": {"x": "1"}}}'));
$is('paths', ['x', '', 'saves/a.zip', null, null, null, null], array_map(Place::path(...), ['/home/container/x', './', './saves//a.zip', '../x', 'a/../../b', '/etc/passwd', '']));

// The list of who may join is switched in the command
$on = PlayersController::line($official, true);
$is('switched on', true, str_ends_with((string) $on, '--start-server saves/{{SAVE_NAME}}.zip --use-server-whitelist'));
$is('and off again', $official, PlayersController::line((string) $on, false));
$is('with something behind', './f --start-server a.zip --use-server-whitelist; echo x', PlayersController::line('./f --start-server a.zip; echo x', true));
$is('no such command', null, PlayersController::line('./run.sh', true));

// Commands stay one command and one sentence
$is('a sentence', '/shout Hello (color=red)x(/color) /quit', Say::broadcast("//  Hello [color=red]x[/color]\n/quit"));
$is('nothing to say', 'value', $no(fn () => Say::broadcast(" \n/ ")));
$is('names', [null, null, 'bad_player', 'bad_player', 'bad_player', 'bad_player'], array_map(fn (string $one): ?string => $no(fn () => Say::name($one)), ['Ann_1.x-y', 'a', 'a b', "a\n/quit", '', '[x]']));
$is('fresh lines', ['c'], Console::fresh(['a', 'b'], ['b', 'c']));

// What the game answers
$is('nobody', ['count' => 0, 'players' => []], Ask::online(['x', 'Online players (0):']));
$is('two', ['count' => 2, 'players' => ['Ann', 'Bo']], Ask::online(['Online players (2):', '  Ann (online)', '  Bo (online)', '[CHAT] Ann: Online players (9):']));
$is('not all there yet', null, Ask::online(['Online players (2):', '  Ann (online)']));
$is('evolution', [['place' => 'Nauvis', 'factor' => 0.4512, 'time' => 12, 'pollution' => 60, 'kills' => 27], ['place' => 'Gleba', 'factor' => 0.0, 'time' => 0, 'pollution' => 0, 'kills' => 0]],
    Ask::evolution(['[planet=nauvis] Nauvis - Evolution factor: 0.4512. (Time 12%) (Pollution 60%) (Spawner kills 27%)', '[planet=gleba] Gleba - Evolution factor: 0.0000. (Time 0%) (Pollution 0%) (Spawner kills 0%)']));
$is('evolution before 2.0', [['place' => '', 'factor' => 0.1, 'time' => 100, 'pollution' => 0, 'kills' => 0]], Ask::evolution(['Evolution factor: 0.1000. (Time 100%) (Pollution 0%) (Spawner kills 0%)']));
$is('somebody pretends', null, Ask::evolution(['[CHAT] Ann: Evolution factor: 0.9. (Time 0%)']));
$is('time', [17, 97_325, 3600, null], array_map(fn (string $one): ?int => Ask::time([$one]), ['17 seconds', '1 day, 3 hours, 2 minutes and 5 seconds', '1 hour', '[CHAT] Ann: 5 seconds']));

// Saves
$read = fn (string $zip, int $piece = 1000): ?array => SaveFile::read(function (callable $take) use ($zip, $piece): void {
    foreach (str_split($zip, $piece) as $one) {
        if ($take($one) === false) {
            return;
        }
    }
});
$played = [['name' => 'base', 'version' => '2.1.28'], ['name' => 'big mod', 'version' => '1.300.2']];
$mods = ['base' => '2.1.28', 'big mod' => '1.300.2'];
$is('a save of 2.1', ['version' => '2.1.28', 'mods' => $played], $read(save('2.1.28', $mods)));
$is('not what it was on the first day', ['version' => '2.1.28', 'mods' => $played], $read(save('2.1.28', $mods, ['first' => (string) Beginning::find(save('1.1.110', ['base' => '1.1.110']), '#level-init#', 9999)])));
$is('in pieces of any size', array_fill(0, 40, ['version' => '2.1.28', 'mods' => $played]), array_map(fn (int $piece): ?array => $read(save('2.1.28', $mods, ['long' => 5000]), $piece), range(17, 56)));
$is('never played', ['version' => '2.1.28', 'mods' => $played], $read(save('2.1.28', $mods, ['played' => false])));
$is('a save of 1.1', ['version' => '1.1.110', 'mods' => [['name' => 'base', 'version' => '1.1.110']]], $read(save('1.1.110', ['base' => '1.1.110'])));
$many = ['base' => '2.1.28'];
for ($n = 0; $n < 250; $n++) {
    $many["mod-$n"] = '1.0.0';
}
$is('250 mods', 251, count($read(save('2.1.28', $many))['mods'] ?? []));
$is('no saves', [null, null, null, null, null], array_map($read, ['x', 'PK', zip(['a.txt' => 'x'], false), zip(['w/level-init.dat' => 'xx'], false), zip(['w/level.dat0' => str_repeat('x', 900)], true)]));
$is('a bomb is not unpacked', true, strlen((string) Beginning::find(zip(['w/x' => str_repeat("\0", 50_000_000)], false), '#x$#', 1000)) === 1000);
$is('names of saves', [1, 1, 0, 0, 0, 0], array_map(fn (string $one): int => preg_match(Saves::NAME, $one), ['a', 'My_save-2', '_autosave1', 'a/b', 'a.b', "a\n"]));

// Settings of mods, byte for byte
$dat = settings();
$all = ModSettings::read($dat);
$is('read and written again', true, $all !== null && ModSettings::write($all) === $dat);
$is('values', ['startup' => ['a-switch' => true, 'a-number' => -7, 'a-decimal' => 0.1, 'a-text' => 'Grüße', 'no-text' => '', 'long' => str_repeat('x', 300), 'a-colour' => '#ff8000ff'], 'runtime-global' => ['big' => 42]], ModSettings::values($all));
$same = ModSettings::write(ModSettings::with($all, ['startup' => ['a-switch' => true, 'a-number' => -7]]));
$is('the same value changes nothing', true, $same === $dat);
$new = ModSettings::write(ModSettings::with($all, ['startup' => ['a-switch' => false, 'no-text' => 'now', 'a-colour' => '#00ff0080', 'long' => str_repeat('y', 254)], 'runtime-global' => ['big' => 43]]));
$is('changed', [false, 'now', '#00ff0080', 254, 43, 0.1], (fn (array $v): array => [$v['startup']['a-switch'], $v['startup']['no-text'], $v['startup']['a-colour'], strlen($v['startup']['long']), $v['runtime-global']['big'], $v['startup']['a-decimal']])(ModSettings::values(ModSettings::read($new) ?? [])));
$is('broken files', [null, null, null, null], array_map(ModSettings::read(...), ['', substr($dat, 0, -1), $dat.'x', substr_replace($dat, "\xff\xff\xff\xff", 11, 4)]));
$is('a tree without an end', null, ModSettings::read(pack('v4', 2, 1, 0, 0)."\0".str_repeat("\4\0\1\0\0\0\0\0", 100)."\0\0"));

// What mods say about each other
$is('needs', [['kind' => 'need', 'name' => 'base', 'op' => '>=', 'version' => '2.0'], ['kind' => 'optional', 'name' => 'a b', 'op' => null, 'version' => null], ['kind' => 'optional', 'name' => 'c', 'op' => '>', 'version' => '1.0.0'], ['kind' => 'against', 'name' => 'd', 'op' => null, 'version' => null], ['kind' => 'need', 'name' => 'e', 'op' => '=', 'version' => '1.2.3']],
    Needs::all(['base >= 2.0', '? a b', '(?)c > 1.0.0', '! d', '~ e=1.2.3', 5]));
$is('nonsense', [null, null], [Needs::read(''), Needs::read('a > x/y')]);
$is('met', [true, false, true, true, false], [Needs::met(Needs::read('a >= 2.0'), '2.0.0'), Needs::met(Needs::read('a > 2.0'), '2.0.0'), Needs::met(Needs::read('a'), '0.0.1'), Needs::met(Needs::read('a = 1.10.0'), '1.10.0'), Needs::met(Needs::read('a < 1.9.0'), '1.10.0')]);
$info = Mods::told((string) Beginning::find(mod(['name' => 'x y', 'version' => '1.2.3', 'dependencies' => ['base >= 2.1', 'z']]), '#^[^/]{1,250}/info\.json$#D', 200_000));
$is('info of a mod', ['x y', '1.2.3', '2.1', ['base >= 2.1', 'z']], [$info['name'], $info['version'], $info['line'], $info['needs']]);
$is('a mod the game would not start with is told apart', [false, true], [Mods::told('{"name":"x","version":"1.0.0"}')['whole'], Mods::told('{"name":"x","version":"1.0.0","title":"X","author":""}')['whole']]);
$is('no info', [null, null, null, null], array_map(Mods::told(...), ['', '[]', '{"name":"../x","version":"1.0.0"}', '{"name":"x","version":"1.x"}']));
$is('lines of versions', ['2.1', '1.1', '2.0', null, null], array_map(Program::line(...), ['2.1.28', '1.1', '2.0.76', 'x', null]));

// The game's own tables
$lua = 'local x = 5 data:extend({ --[[ no ]] {type="map-gen-presets", name=\'default\', -- a comment, }'."\n".'default={default=true, order="a"}, ["rail-world"]={order="e", advanced_settings={ enemy_expansion={enabled=false, n = 10 * 60, x = -0.5, y = 1e-3}, d = defines.difficulty_settings.recipe_difficulty.expensive, f = function(a, b) return {a} end, g = 1}}}})';
$is('a table', [['type' => 'map-gen-presets', 'name' => 'default', 'default' => ['default' => true, 'order' => 'a'], 'rail-world' => ['order' => 'e', 'advanced_settings' => ['enemy_expansion' => ['enabled' => false, 'n' => 600, 'x' => -0.5, 'y' => 0.001], 'd' => 1, 'f' => null, 'g' => 1]]]], Lua::extended($lua));
$is('broken tables', [[], [], []], [Lua::extended(''), Lua::extended('data:extend({{'), Lua::extended('data:extend('.str_repeat('{', 5000))]);

// One run of the program
$is('before the game and away again', ['[ -f .factorio/job.sh ] && exec bash .factorio/job.sh; x', 'x'], [Job::PREFIX.'x', Job::without(Job::PREFIX.'x')]);
$is('its reason', 'Couldn\'t read from input file. File could be corrupted.', Job::reason("   0.100 Info x\n   0.200 Error Util.cpp:81: Couldn't read from input file. File could be corrupted.\n   0.3 Info y"));
$is('why a start came to nothing', ['No such save.', null, null], array_map(Checks::ended(...), [
    ['   0.100 Info x', '   0.200 Error Main.cpp:10: No such save.'],
    ['   0.200 Error Main.cpp:10: No such save.', '   9.1 Info ServerMultiplayerManager.cpp:1: changing state from(CreatingGame) to(InGame)'],
    ['2026-12-25 10:00:00 [CHAT] Ann: 0.200 Error Main.cpp:10: No such save.']]));
$is('what the game answers to a setting', [true, false, false, null, null], array_map(fn (array $lines): ?bool => Sheet::taken($lines, '/config set x 1'), [
    ['/config set x 1', 'Autosave interval is now 7 minutes.'], ['<true/false> - x'], ['Value is not valid'], [], ['/config set x 1']]));
$is('without the explanations', ['a' => ['b' => 1], 'list' => [['_c' => 1]]], Plain::clean(['_comment' => 'x', 'a' => ['_comment_b' => 'x', 'b' => 1], 'list' => [['_c' => 1]]]));
$is('its amounts', ['coal' => 286053, 'iron-ore' => 5], Job::amounts("coal: totalEntityCount=347, totalRichness=286053, x=1\niron-ore: totalEntityCount=1, totalRichness=5"));

// The clock, over the days on which it is moved
$zone = 'Europe/Berlin';
$at = fn (string $when): int => (new DateTimeImmutable($when, new DateTimeZone($zone)))->getTimestamp();
$is('tomorrow', $at('2026-12-26 05:00'), Plan::next('05:00', '1234567', $zone, $at('2026-12-25 05:00')));
$is('today', $at('2026-12-25 05:00'), Plan::next('05:00', '1234567', $zone, $at('2026-12-25 04:59')));
$is('only on mondays', $at('2026-12-28 05:00'), Plan::next('05:00', '1', $zone, $at('2026-12-25 04:00')));
$is('the same weekday next week', $at('2027-01-01 05:00'), Plan::next('05:00', '5', $zone, $at('2026-12-25 05:00')));
$is('the night with 23 hours', $at('2027-03-29 05:00'), Plan::next('05:00', '1234567', $zone, $at('2027-03-28 05:00')));
$is('the night with 25 hours', $at('2027-10-31 05:00'), Plan::next('05:00', '1234567', $zone, $at('2027-10-30 05:00')));

// Parts of the game after a change of the version
$parts = [['name' => 'base', 'needs' => []], ['name' => 'elevated-rails', 'needs' => []], ['name' => 'quality', 'needs' => ['recycler']], ['name' => 'recycler', 'needs' => []], ['name' => 'space-age', 'needs' => ['elevated-rails', 'recycler']]];
$is('a world without Space Age stays without', ['elevated-rails', 'quality', 'recycler', 'space-age'], Mods::unwanted($parts, ['base' => true], ['base']));
$is('what the world was played with stays on', [], Mods::unwanted($parts, ['base' => true], ['base', 'elevated-rails', 'quality', 'space-age']));
$is('what a part needs stays on', ['elevated-rails', 'space-age'], Mods::unwanted($parts, ['base' => true], ['base', 'quality']));
$is('what a person chose is not touched', ['elevated-rails', 'recycler'], Mods::unwanted($parts, ['base' => true, 'quality' => false, 'space-age' => false], ['base']));

// With a real game beside it: its own presets and resources
foreach (array_slice($argv, 1) as $game) {
    $presets = Lua::extended((string) file_get_contents("$game/data/base/prototypes/map-gen-presets.lua"))[0] ?? [];
    $is("$game: presets", true, count(array_filter($presets, is_array(...))) >= 7 && isset($presets['rail-world']['basic_settings']['autoplace_controls']['iron-ore']));
    $nothing = [];
    array_walk_recursive($presets, function (mixed $one, int|string $key) use (&$nothing): void {
        $one === null && $nothing[] = $key;
    });
    $is("$game: nothing in them that was not understood", [], $nothing);
    $is("$game: resources", true, count(array_intersect(['iron-ore', 'coal', 'trees'], array_column(Lua::extended((string) file_get_contents("$game/data/base/prototypes/autoplace-controls.lua")), 'name'))) === 3);
}
echo $wrong === 0 ? "$asked asked, 0 wrong\n" : "$asked asked, $wrong WRONG\n";
exit($wrong === 0 ? 0 : 1);
