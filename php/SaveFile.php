<?php

declare(strict_types=1);

namespace Factorio;

/**
 * What a save says about itself: the version of the game that wrote it and the mods it was played with. Both stand at the beginning of "level.dat0".
 * The first file in the archive, "level-init.dat", looks just the same but is the map on its first day: it keeps the version and the mods from then.
 * See docs/facts.md for the format and what it was tried with.
 */
final class SaveFile
{
    /** So much of the file inside is unpacked. The list of some thousand mods fits well into it. */
    public const int HEAD = 262_144;

    /** So much of the archive has to be there from the found place on. */
    private const int ENOUGH = 400_000;

    private int $at = 0;

    private function __construct(private readonly string $data) {}

    /**
     * The file lies near the end of the archive, and the node hands archives out only from the beginning. So it goes by in pieces until it is there.
     *
     * @param  callable(callable(string): bool): void  $pour  gives one piece after the other, until the answer is no
     * @return array{version: string, mods: list<array{name: string, version: string}>|null}|null null: no save
     */
    public static function read(callable $pour): ?array
    {
        $first = $found = '';
        $rest = '';
        $here = false;
        $pour(function (string $more) use (&$first, &$found, &$rest, &$here): bool {
            strlen($first) < self::ENOUGH && $first .= $more;
            if ($here) {
                $found .= $more;

                return strlen($found) < self::ENOUGH;
            }
            $rest .= $more;
            if (! str_starts_with($first, "PK\x03\x04")) {
                return false;
            }
            for ($at = 0; ($at = strpos($rest, '/level.dat0', $at)) !== false; $at++) {
                $head = strrpos(substr($rest, 0, $at), "PK\x03\x04");
                if ($head !== false && $at - $head < 300 && unpack('v', $rest, $head + 26)[1] === $at + 11 - $head - 30) {
                    $here = true;
                    $found = substr($rest, $head);
                    $rest = '';

                    return strlen($found) < self::ENOUGH;
                }
            }
            $rest = substr($rest, -400);

            return true;
        });
        $data = $here ? Beginning::find($found, '#/level\.dat0$#D', self::ENOUGH) : null;
        if ($data !== null) {
            $inflate = inflate_init(ZLIB_ENCODING_DEFLATE);
            $plain = '';
            foreach (str_split($data, 4096) as $piece) {
                $more = @inflate_add($inflate, $piece);
                if ($more === false || strlen($plain .= $more) >= self::HEAD) {
                    break;
                }
            }
            $data = $plain;
        }
        // Without it, it is a map nobody has played yet, or no save at all. A folder before the name is normal.
        $data ??= Beginning::find($first, '#^(?:[^/]{1,250}/)?level-init\.dat$#D', self::HEAD);

        return $data === null ? null : self::header($data);
    }

    /** @return array{version: string, mods: list<array{name: string, version: string}>|null}|null */
    private static function header(string $data): ?array
    {
        $file = new self($data);
        try {
            [$major, $minor, $patch] = [$file->number(2), $file->number(2), $file->number(2)];
            $file->number(2);
            // Older saves than 0.18 begin in another way; nobody plays them on a server of today.
            if ($major > 20 || $minor > 100 || $patch > 2000 || $major === 0 && $minor < 18) {
                return null;
            }

            return ['version' => "$major.$minor.$patch", 'mods' => $file->mods()];
        } catch (\UnderflowException) {
            return null;
        }
    }

    /** @return list<array{name: string, version: string}>|null null: not understood */
    private function mods(): ?array
    {
        try {
            $this->at++;
            $this->text();
            $this->text();
            $this->text();
            $this->at += 3;
            $this->text();
            $this->at += 4;
            $this->short();
            $this->short();
            $this->short();
        } catch (\UnderflowException) {
            return null;
        }
        // Between this and the list lie a few numbers whose count changed from version to version. The list always begins with "base".
        $from = $this->at;
        for ($gap = 2; $gap < 16; $gap++) {
            $this->at = $from + $gap;
            $found = $this->list();
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @return list<array{name: string, version: string}>|null */
    private function list(): ?array
    {
        try {
            $count = $this->long();
            if ($count < 1 || $count > 5000) {
                return null;
            }
            $all = [];
            for ($n = 0; $n < $count; $n++) {
                $name = $this->text();
                if (preg_match(Mods::NAME, $name) !== 1 || $n === 0 && $name !== 'base') {
                    return null;
                }
                $all[] = ['name' => $name, 'version' => $this->short().'.'.$this->short().'.'.$this->short()];
                $this->number(4);
            }

            return $all;
        } catch (\UnderflowException) {
            return null;
        }
    }

    private function number(int $bytes): int
    {
        $part = substr($this->data, $this->at, $bytes);
        throw_if(strlen($part) < $bytes, \UnderflowException::class);
        $this->at += $bytes;

        return unpack(['', 'C', 'v', '', 'V'][$bytes], $part)[1];
    }

    /** One byte, or two behind an 0xff. */
    private function short(): int
    {
        $first = $this->number(1);

        return $first === 255 ? $this->number(2) : $first;
    }

    /** One byte, or four behind an 0xff. */
    private function long(): int
    {
        $first = $this->number(1);

        return $first === 255 ? $this->number(4) : $first;
    }

    private function text(): string
    {
        $length = $this->long();
        $text = substr($this->data, $this->at, $length);
        throw_if(strlen($text) < $length, \UnderflowException::class);
        $this->at += $length;

        return $text;
    }
}
