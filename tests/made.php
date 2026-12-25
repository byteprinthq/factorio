<?php

// Files made for the tests, after docs/facts.md: a save with a true beginning and nothing behind it, a mod, and settings of mods.
declare(strict_types=1);

/** @param array<string, string> $mods name => version @param array<string, mixed> $with */
function save(string $version = '2.1.28', array $mods = ['base' => '2.1.28'], array $with = []): string
{
    $short = fn (int $one): string => $one < 255 ? chr($one) : "\xff".pack('v', $one);
    $text = fn (string $one): string => (strlen($one) < 255 ? chr(strlen($one)) : "\xff".pack('V', strlen($one))).$one;
    [$major, $minor, $patch] = array_map(intval(...), explode('.', $version));
    $two = $major >= 2;
    $head = pack('v4', $major, $minor, $patch, 0)."\0".$text('').$text('freeplay').$text('base')."\0\0\0".$text('')."\1\0\0\0".$short($major).$short($minor).$short($patch).($two ? pack('V', 86000).'x'."\0\0\xa0\0" : pack('v', 6000)."\1");
    $head = str_replace("x\0\0", "\2\0\0", $head).chr(count($mods));
    foreach ($mods as $name => $one) {
        $head .= $text((string) $name).implode('', array_map(fn (string $part): string => $short((int) $part), explode('.', $one))).pack('V', crc32((string) $name));
    }

    $head .= pack('V', 0).str_repeat("\0", 40);

    // The first file is the map on its first day; what counts now comes behind the others.
    return zip(['world/level-init.dat' => $with['first'] ?? $head, 'world/control.lua' => str_repeat('-- nothing', $with['long'] ?? 10), 'world/level.dat1' => gzcompress('more')] + (($with['played'] ?? true) ? ['world/level.dat0' => gzcompress($head.str_repeat('level', 500))] : []) + ($with['more'] ?? []), $with['streamed'] ?? true);
}

/** @param array<string, mixed> $info */
function mod(array $info, array $more = []): string
{
    $info += ['title' => $info['name'], 'author' => 'Test', 'factorio_version' => '2.1', 'dependencies' => ['base']];

    return zip(["{$info['name']}_{$info['version']}/info.json" => json_encode($info), "{$info['name']}_{$info['version']}/data.lua" => '-- nothing'] + $more, false);
}

/** @param array<string, string> $files @param bool $streamed the way the game writes: sizes only behind each file */
function zip(array $files, bool $streamed): string
{
    $out = $table = '';
    foreach ($files as $name => $text) {
        $packed = gzdeflate($text);
        $sizes = pack('V3', crc32($text), strlen($packed), strlen($text));
        $flags = $streamed ? 8 : 0;
        $table .= "PK\1\2".pack('v6', 20, 20, $flags, 8, 0, 0).$sizes.pack('v5', strlen($name), 0, 0, 0, 0).pack('VV', 0, strlen($out)).$name;
        $out .= "PK\3\4".pack('v5', 20, $flags, 8, 0, 0).($streamed ? pack('V3', 0, 0, 0) : $sizes).pack('vv', strlen($name), 0).$name.$packed.($streamed ? "PK\7\x08".$sizes : '');
    }

    return $out.$table."PK\5\6".pack('v4', 0, 0, count($files), count($files)).pack('VV', strlen($table), strlen($out)).pack('v', 0);
}

/** Settings of mods with every kind of value there is. */
function settings(): string
{
    $text = fn (string $one): string => "\0".(strlen($one) < 255 ? chr(strlen($one)) : "\xff".pack('V', strlen($one))).$one;
    $all = fn (array $of): string => "\5\0".pack('V', count($of)).implode('', array_map(fn (string $name, string $tree): string => $text($name).$tree, array_keys($of), $of));
    $value = fn (string $tree): string => $all(['value' => $tree]);

    return pack('v4', 2, 1, 28, 0)."\0".$all([
        'startup' => $all(['a-switch' => $value("\1\0\1"), 'a-number' => $value("\6\0".pack('P', -7)), 'a-decimal' => $value("\2\0".pack('e', 0.1)), 'a-text' => $value("\3\0".$text('Grüße')), 'no-text' => $value("\3\0\1"),
            'long' => $value("\3\0".$text(str_repeat('x', 300))), 'a-colour' => $value($all(['r' => "\2\0".pack('e', 1.0), 'g' => "\2\0".pack('e', 0.5), 'b' => "\2\0".pack('e', 0.0), 'a' => "\2\0".pack('e', 1.0)]))]),
        'runtime-global' => $all(['big' => $value("\7\0".pack('P', 42)), 'a-list' => $value("\4\0".pack('V', 1).$text('')."\1\0\0")]),
        'runtime-per-user' => $all([]),
    ]);
}

/** An archive that says of itself it unpacks to more than any server has. */
function bomb(string $zip): string
{
    $table = strrpos($zip, "PK\1\2");

    return substr_replace($zip, pack('V', 4_000_000_000), $table + 24, 4);
}
