<?php

declare(strict_types=1);

namespace Factorio;

/**
 * mod-settings.dat: the version that wrote it, one byte, then a tree of values. It is taken apart and put together again without a loss: what was
 * not changed comes out byte for byte as it was, and a file for which that is not so is not offered to be changed at all.
 */
final class ModSettings
{
    private const int DEEP = 32;

    private int $at = 0;

    private function __construct(private readonly string $data) {}

    /** @return array{head: string, tree: array<string, mixed>}|null null: not a file this can put together again */
    public static function read(string $data): ?array
    {
        if (strlen($data) < 11 || strlen($data) > 4_000_000) {
            return null;
        }
        $file = new self($data);
        $file->at = 9;
        try {
            $tree = $file->node(0);
        } catch (\UnexpectedValueException|\ValueError) {
            return null;
        }
        $all = ['head' => substr($data, 0, 9), 'tree' => $tree];

        return $file->at === strlen($data) && $tree['type'] === 5 && self::write($all) === $data ? $all : null;
    }

    /** @param array{head: string, tree: array<string, mixed>} $all */
    public static function write(array $all): string
    {
        return $all['head'].self::bytes($all['tree']);
    }

    /**
     * What can be set, by group: "startup", "runtime-global" and "runtime-per-user".
     *
     * @return array<string, array<string, bool|int|float|string>> colours as #rrggbbaa
     */
    public static function values(array $all): array
    {
        $found = [];
        foreach (['startup', 'runtime-global', 'runtime-per-user'] as $group) {
            foreach (self::child($all['tree'], $group)['value'] ?? [] as [$key, $node]) {
                $value = $node['type'] === 5 ? self::child($node, 'value') : null;
                $colour = $value === null ? null : self::colour($value);
                if ($value !== null && ($colour !== null || in_array($value['type'], [1, 2, 3, 6, 7], true)) && ! ($value['type'] === 2 && ! is_finite($value['value']))) {
                    $found[$group][(string) $key] = $colour ?? $value['value'];
                }
            }
        }

        return $found;
    }

    /** @param array<string, array<string, mixed>> $values only what changes. The kind of a value stays the one it has. */
    public static function with(array $all, array $values): array
    {
        foreach ($all['tree']['value'] as &$part) {
            foreach ($part[1]['type'] === 5 ? array_keys($part[1]['value']) : [] as $n) {
                $name = (string) $part[1]['value'][$n][0];
                if (! array_key_exists($name, $values[$part[0]] ?? [])) {
                    continue;
                }
                $to = $values[$part[0]][$name];
                foreach ($part[1]['value'][$n][1]['value'] as &$inner) {
                    if ($inner[0] !== 'value') {
                        continue;
                    }
                    if ($inner[1]['type'] === 5) {
                        $shades = array_combine(['r', 'g', 'b', 'a'], array_map(hexdec(...), str_split(str_pad(substr((string) $to, 1), 8, 'f'), 2)));
                        foreach ($inner[1]['value'] as &$shade) {
                            $shade[1]['value'] = $shades[$shade[0]] / 255;
                        }
                        unset($shade);
                    } else {
                        $inner[1]['value'] = match ($inner[1]['type']) {
                            1 => (bool) $to, 2 => (float) $to, 3 => (string) $to, default => (int) $to
                        };
                        // A text that was not there at all is there now.
                        unset($inner[1]['none']);
                    }
                }
                unset($inner);
            }
        }
        unset($part);

        return $all;
    }

    private static function child(array $node, string $name): ?array
    {
        return array_find($node['value'], fn (array $one): bool => $one[0] === $name)[1] ?? null;
    }

    private static function colour(array $node): ?string
    {
        if ($node['type'] !== 5) {
            return null;
        }
        $shades = [];
        foreach ($node['value'] as [$name, $one]) {
            if (! in_array($name, ['r', 'g', 'b', 'a'], true) || $one['type'] !== 2 || ! ($one['value'] >= 0 && $one['value'] <= 1)) {
                return null;
            }
            $shades[$name] = (int) round($one['value'] * 255);
        }

        return count($shades) !== 4 ? null : sprintf('#%02x%02x%02x%02x', $shades['r'], $shades['g'], $shades['b'], $shades['a']);
    }

    /** @return array{type: int, any: string, value: mixed} */
    private function node(int $deep): array
    {
        throw_if($deep > self::DEEP, \UnexpectedValueException::class);
        [$type, $any] = [ord($this->take(1)), $this->take(1)];
        $node = ['type' => $type, 'any' => $any, 'value' => null];
        switch ($type) {
            case 0:
                break;
            case 1:
                $byte = ord($this->take(1));
                throw_if($byte > 1, \UnexpectedValueException::class);
                $node['value'] = $byte === 1;
                break;
            case 2:
                $node['value'] = unpack('e', $this->take(8))[1];
                break;
            case 3:
                $text = $this->text();
                $node['value'] = $text ?? '';
                $text === null && $node['none'] = true;
                break;
            case 4:
            case 5:
                $count = unpack('V', $this->take(4))[1];
                throw_if($count > 100_000, \UnexpectedValueException::class);
                $node['value'] = [];
                for ($n = 0; $n < $count; $n++) {
                    $name = $this->text();
                    $node['value'][] = [$name, $this->node($deep + 1)];
                }
                break;
            case 6:
            case 7:
                $node['value'] = unpack('P', $this->take(8))[1];
                break;
            default:
                throw new \UnexpectedValueException;
        }

        return $node;
    }

    private static function bytes(array $node): string
    {
        $value = $node['value'];

        return chr($node['type']).$node['any'].match ($node['type']) {
            0 => '',
            1 => $value ? "\1" : "\0",
            2 => pack('e', $value),
            3 => self::string(($node['none'] ?? false) ? null : $value),
            4, 5 => pack('V', count($value)).implode('', array_map(fn (array $one): string => self::string($one[0]).self::bytes($one[1]), $value)),
            6, 7 => pack('P', $value),
        };
    }

    private function text(): ?string
    {
        if ($this->take(1) !== "\0") {
            return null;
        }
        $length = ord($this->take(1));

        return $this->take($length === 255 ? unpack('V', $this->take(4))[1] : $length);
    }

    private static function string(?string $text): string
    {
        return $text === null ? "\1" : "\0".(strlen($text) < 255 ? chr(strlen($text)) : "\xff".pack('V', strlen($text))).$text;
    }

    private function take(int $bytes): string
    {
        $part = substr($this->data, $this->at, $bytes);
        throw_if(strlen($part) !== $bytes, \UnexpectedValueException::class);
        $this->at += $bytes;

        return $part;
    }
}
