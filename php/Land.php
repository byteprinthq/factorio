<?php

declare(strict_types=1);

namespace Factorio;

/**
 * What a new map can be like. The values to begin with, the presets and the resources are read from the files of the game on the server, so they are
 * the ones of exactly this version.
 */
final class Land
{
    /** What the words in the presets mean, as the game reads them. */
    private const array WORDS = ['none' => 0.0, 'very-low' => 0.5, 'very-small' => 0.5, 'very-poor' => 0.5, 'low' => M_SQRT1_2, 'small' => M_SQRT1_2, 'poor' => M_SQRT1_2, 'normal' => 1.0, 'medium' => 1.0, 'regular' => 1.0,
        'high' => M_SQRT2, 'big' => M_SQRT2, 'good' => M_SQRT2, 'very-high' => 2.0, 'very-big' => 2.0, 'very-good' => 2.0];

    public const array PLANETS = ['nauvis', 'vulcanus', 'gleba', 'fulgora', 'aquilo'];

    /** @var array{gen: array<string, mixed>, map: array<string, mixed>}|null */
    private ?array $plain = null;

    public function __construct(private readonly ServerFiles $files, private readonly Place $place) {}

    /** All the game's own defaults. @return array{gen: array<string, mixed>, map: array<string, mixed>} */
    public function plain(): array
    {
        return $this->plain ??= ['gen' => array_diff_key(Plain::of('gen', $this->files), ['seed' => 1, 'starting_points' => 1]), 'map' => Plain::of('map', $this->files)];
    }

    /** Every name there is, each with a value of its kind: the presets use some that the examples do not have. @return array{gen: array<string, mixed>, map: array<string, mixed>} */
    private function words(): array
    {
        $all = $this->plain();
        foreach ($this->presets() as $one) {
            $all = ['gen' => self::over($all['gen'], $one['gen']), 'map' => self::over($all['map'], $one['map'])];
        }

        return $all;
    }

    /** What stands in the files of this server now, over the defaults. @return array{gen: array<string, mixed>, map: array<string, mixed>, readable: bool} */
    public function mine(): array
    {
        $plain = $this->plain();
        $words = $this->words();
        $readable = true;
        foreach (['gen' => $this->place->mapGen(), 'map' => $this->place->map()] as $part => $path) {
            $text = $this->files->text($path, 200_000);
            $own = $text === null ? [] : json_decode($text, true, 32);
            if (! is_array($own)) {
                $readable = false;

                continue;
            }
            $plain[$part] = self::over($plain[$part], self::known($part, self::numbers(Plain::clean($own)), $words[$part], array_keys($this->controls())));
        }

        return $plain + ['readable' => $readable];
    }

    /** @return list<array{name: string, gen: array<string, mixed>, map: array<string, mixed>}> */
    public function presets(): array
    {
        $plain = $this->plain();
        $all = [];
        foreach (Lua::extended((string) $this->files->text('data/base/prototypes/map-gen-presets.lua', 500_000)) as $one) {
            if (($one['type'] ?? null) !== 'map-gen-presets') {
                continue;
            }
            foreach ($one as $name => $preset) {
                if (! is_array($preset)) {
                    continue;
                }
                $all[] = ['name' => (string) $name, 'order' => (string) ($preset['order'] ?? ''), 'gen' => self::over($plain['gen'], self::numbers($preset['basic_settings'] ?? [])), 'map' => self::over($plain['map'], $preset['advanced_settings'] ?? [])];
            }
        }
        usort($all, fn (array $a, array $b): int => strcmp($a['order'], $b['order']));

        return array_map(fn (array $one): array => array_diff_key($one, ['order' => 1]), $all);
    }

    /** @return array<string, array{richness: bool, kind: string, planet: string}> resources, water, trees and enemies, by their name in the game */
    public function controls(): array
    {
        $all = [];
        foreach (['base', 'space-age'] as $part) {
            if ($part !== 'base' && ! $this->space()) {
                continue;
            }
            foreach (Lua::extended((string) $this->files->text("data/$part/prototypes/autoplace-controls.lua", 200_000)) as $one) {
                if (($one['type'] ?? null) === 'autoplace-control' && is_string($one['name'] ?? null) && preg_match('/^[\w-]{1,60}$/D', $one['name']) === 1) {
                    $kind = is_string($one['category'] ?? null) ? $one['category'] : 'terrain';
                    $all[$one['name']] = ['richness' => ($one['richness'] ?? false) === true, 'kind' => in_array($kind, ['resource', 'terrain', 'enemy', 'cliff'], true) ? $kind : 'terrain', 'planet' => self::planet($part, $one['name'], $one['order'] ?? '')];
                }
            }
        }

        return $all;
    }

    /** The planets of Space Age are there when the server has it and has not switched it off. */
    public function space(): bool
    {
        return $this->files->has('data/space-age') && (new Mods($this->files, $this->place))->on('space-age');
    }

    /** Whether this version of the program takes a map exchange string when it makes a map; the first one that does is named in docs/facts.md. */
    public function exchange(): bool
    {
        $version = Program::version($this->files);

        return $version !== null && version_compare($version, '2.1.7', '>=');
    }

    /** The planet of a resource stands nowhere as such; the names and the order carry it. */
    private static function planet(string $part, string $name, mixed $order): string
    {
        if ($part === 'base') {
            return 'nauvis';
        }
        foreach (array_slice(self::PLANETS, 1) as $planet) {
            if (str_contains($name, $planet)) {
                return $planet;
            }
        }

        return ['tungsten_ore' => 'vulcanus', 'calcite' => 'vulcanus', 'sulfuric_acid_geyser' => 'vulcanus', 'scrap' => 'fulgora', 'fluorine_vent' => 'aquilo', 'lithium_brine' => 'aquilo'][$name] ?? 'nauvis';
    }

    /**
     * What a person chose, checked against what the game knows: only names it has, every value of the kind it has there.
     *
     * @return array{gen: array<string, mixed>, map: array<string, mixed>}
     */
    public function checked(mixed $gen, mixed $map): array
    {
        throw_unless(is_array($gen) && is_array($map), new Refused('value', 422));
        $plain = $this->words();
        // Where the list of the game cannot be read, the names in its example count.
        $controls = array_keys($this->controls()) ?: array_keys($plain['gen']['autoplace_controls'] ?? []);
        $all = ['gen' => self::known('gen', $gen, $plain['gen'], $controls), 'map' => self::known('map', $map, $plain['map'], [])];
        throw_unless(self::count($all['gen']) === self::count($gen) && self::count($all['map']) === self::count($map), new Refused('value', 422));

        return $all;
    }

    /**
     * The files for the program: what a person has in theirs stays, with the chosen values over it.
     *
     * @param  array{gen: array<string, mixed>, map: array<string, mixed>}  $chosen
     * @return array{gen: string, map: string}
     */
    public function files(array $chosen): array
    {
        $done = [];
        foreach (['gen' => $this->place->mapGen(), 'map' => $this->place->map()] as $part => $path) {
            // The file can be from another version of the game: what this one asks for is there, and a resource it does not have would stop it.
            $own = self::over(Plain::of($part, $this->files), $this->json($path) ?? []);
            if ($part === 'gen' && is_array($own['autoplace_controls'] ?? null) && ($controls = $this->controls()) !== []) {
                $own['autoplace_controls'] = array_intersect_key($own['autoplace_controls'], $controls);
            }
            // This one is a whole: a name left over from another shape of the land would change it.
            if ($part === 'gen' && isset($chosen['gen']['property_expression_names'])) {
                $own['property_expression_names'] = [];
            }
            $own = self::over($own, $chosen[$part]);
            if (isset($own['property_expression_names'])) {
                $own['property_expression_names'] = (object) $own['property_expression_names'];
            }
            $json = json_encode($own, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
            $done[$part] = (string) preg_replace_callback('/^ +/m', fn (array $gap): string => str_repeat(' ', intdiv(strlen($gap[0]), 2)), $json);
        }

        return $done;
    }

    /** @param list<string> $controls @return array<string, mixed> */
    private static function known(string $part, array $given, array $plain, array $controls): array
    {
        $all = [];
        foreach ($given as $key => $value) {
            $key = (string) $key;
            if ($part === 'gen' && $key === 'autoplace_controls' && is_array($value)) {
                foreach ($value as $name => $three) {
                    if (in_array((string) $name, $controls, true) && is_array($three)) {
                        $all[$key][$name] = array_filter(array_intersect_key($three, ['frequency' => 1, 'size' => 1, 'richness' => 1]), fn (mixed $one): bool => self::number($one) && $one >= 0 && $one <= 100);
                    }
                }
            } elseif ($part === 'gen' && $key === 'property_expression_names' && is_array($value)) {
                $all[$key] = array_filter($value, fn (mixed $one, int|string $name): bool => preg_match('/^[\w:. -]{1,100}$/D', (string) $name) === 1 && (self::number($one) || is_string($one) && preg_match('/^[\w:. -]{1,100}$/D', $one) === 1), ARRAY_FILTER_USE_BOTH);
            } elseif ($part === 'gen' && in_array($key, ['width', 'height'], true)) {
                is_int($value) && $value >= 0 && $value <= 2_000_000 && $all[$key] = $value;
            } elseif ($part === 'gen' && $key === 'seed') {
                // The seed goes its own way.
                continue;
            } elseif (array_key_exists($key, $plain)) {
                if (is_array($plain[$key]) && ! array_is_list($plain[$key])) {
                    is_array($value) && $all[$key] = self::known('', $value, $plain[$key], []);
                } elseif (is_array($plain[$key])) {
                    is_array($value) && array_is_list($value) && count($value) === count($plain[$key]) && array_all($value, self::number(...)) && $all[$key] = $value;
                } elseif (is_bool($plain[$key]) ? is_bool($value) : (is_int($plain[$key]) || is_float($plain[$key]) ? self::number($value) && $value >= 0 && $value <= 1e9 : is_string($plain[$key]) && is_string($value) && preg_match('/^[\w-]{1,60}$/D', $value) === 1)) {
                    $all[$key] = $value;
                }
            }
        }

        return $all;
    }

    private static function count(array $all): int
    {
        $count = 0;
        array_walk_recursive($all, function () use (&$count): void {
            $count++;
        });

        return $count;
    }

    private static function number(mixed $one): bool
    {
        return is_int($one) || is_float($one) && is_finite($one);
    }

    /** Words like "very-good" as the numbers they are. */
    private static function numbers(array $all): array
    {
        foreach ($all as $key => $value) {
            if ($key === 'property_expression_names') {
                continue;
            }
            $all[$key] = is_array($value) ? self::numbers($value) : (is_string($value) ? self::WORDS[$value] ?? $value : $value);
        }

        return $all;
    }

    private static function over(array $all, array $more): array
    {
        foreach ($more as $key => $value) {
            $all[$key] = $key !== 'property_expression_names' && is_array($value) && is_array($all[$key] ?? null) && ! array_is_list($value) ? self::over($all[$key], $value) : $value;
        }

        return $all;
    }

    private function json(string $path): ?array
    {
        $data = json_decode((string) $this->files->text($path, 200_000), true, 32);

        return is_array($data) ? $data : null;
    }
}
