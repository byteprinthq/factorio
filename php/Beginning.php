<?php

declare(strict_types=1);

namespace Factorio;

/** Looks for a file in the first bytes of a zip, so that a large archive does not have to be fetched for a few words in it. */
final class Beginning
{
    /** Null: not in these bytes. Sizes in the archive are not believed: never more than $most is unpacked. */
    public static function find(string $head, string $pattern, int $most): ?string
    {
        $at = 0;
        while (substr($head, $at, 4) === "PK\x03\x04" && strlen($head) >= $at + 30) {
            $entry = unpack('vneeds/vflags/vhow/vtime/vdate/Vsum/Vpacked/Vsize/vname/vextra', $head, $at + 4);
            $name = substr($head, $at + 30, $entry['name']);
            $from = $at + 30 + $entry['name'] + $entry['extra'];
            if (preg_match($pattern, $name) === 1) {
                $packed = substr($head, $from);

                return match ($entry['how']) {
                    0 => substr($packed, 0, min($most, $entry['size'] ?: $most)),
                    8 => self::inflated($packed, $most),
                    default => null,
                };
            }
            // Its size stands behind it, not here: what follows cannot be found.
            if (($entry['flags'] & 8) !== 0 && $entry['packed'] === 0 && ! str_ends_with($name, '/') || $entry['packed'] === 0xFFFFFFFF) {
                return null;
            }
            $at = $from + $entry['packed'];
        }

        return null;
    }

    private static function inflated(string $packed, int $most): ?string
    {
        $inflate = inflate_init(ZLIB_ENCODING_RAW);
        $out = '';
        foreach (str_split($packed, 4096) as $piece) {
            $more = @inflate_add($inflate, $piece);
            if ($more === false) {
                break;
            }
            $out .= $more;
            if (strlen($out) >= $most || inflate_get_status($inflate) === ZLIB_STREAM_END) {
                break;
            }
        }

        return $out === '' ? null : substr($out, 0, $most);
    }
}
