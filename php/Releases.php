<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Support\Facades\Cache;
use Throwable;

/** Which versions of the server there are, from factorio.com, which hands it out without an account. Asked at most every six hours. */
final class Releases
{
    private const string LATEST = 'https://factorio.com/api/latest-releases';

    private const string ALL = 'https://updater.factorio.com/get-available-versions';

    private const string SUMS = 'https://factorio.com/download/sha256sums/';

    /** Older ones have other files and other settings, and nothing here was tried with them. */
    private const string OLDEST = '1.1.0';

    /** @return array{stable: string|null, experimental: string|null, all: list<string>}|null the newest first; null: factorio.com does not answer */
    public static function all(): ?array
    {
        $found = Cache::get('factorio:releases');
        if (is_array($found)) {
            return $found;
        }
        try {
            $latest = self::json(self::LATEST);
            $versions = [];
            foreach (self::json(self::ALL)['core-linux_headless64'] ?? [] as $step) {
                foreach (['from', 'to'] as $end) {
                    is_array($step) && self::is($step[$end] ?? null) && $versions[$step[$end]] = true;
                }
            }
            $found = [];
            foreach (['stable', 'experimental'] as $which) {
                $version = $latest[$which]['headless'] ?? null;
                $found[$which] = self::is($version) ? $version : null;
                $found[$which] === null || $versions[$version] = true;
            }
            throw_if($found['stable'] === null, \RuntimeException::class, 'factorio.com names no stable version.');
            $versions = array_values(array_filter(array_map(strval(...), array_keys($versions)), fn (string $one): bool => version_compare($one, self::OLDEST, '>=')));
            usort($versions, fn (string $a, string $b): int => version_compare($b, $a));
            $found['all'] = $versions;
            Cache::put('factorio:releases', $found, 6 * 3600);
            Cache::put('factorio:releases:good', $found, 30 * 86_400);

            return $found;
        } catch (Throwable $problem) {
            logger()->info('factorio: the list of versions could not be fetched', ['problem' => $problem->getMessage()]);
            // The last list that was good serves for a while, instead of asking again with every page.
            $found = Cache::get('factorio:releases:good');
            $found === null || Cache::put('factorio:releases', $found, 600);

            return $found;
        }
    }

    /** Only what is known already: a page of the panel does not wait for factorio.com. */
    public static function known(): ?array
    {
        $found = Cache::get('factorio:releases') ?? Cache::get('factorio:releases:good');

        return is_array($found) ? $found : null;
    }

    /** @return array{url: string, size: int} where the archive of a version lies now */
    public static function file(string $version): array
    {
        throw_unless(self::is($version), new Refused('no_version', 404));
        $url = "https://factorio.com/get-download/$version/headless/linux64";
        for ($step = 0; $step < 5; $step++) {
            $answer = Outside::to($url)->head($url);
            if ($answer->redirect()) {
                $next = $answer->header('Location');
                $url = str_starts_with($next, '/') ? 'https://'.parse_url($url, PHP_URL_HOST).$next : $next;

                continue;
            }
            $size = (int) $answer->header('Content-Length');
            throw_unless($answer->successful() && $size > 1_000_000 && $size < 1_500_000_000, new Refused('no_version', 404));

            return ['url' => $url, 'size' => $size];
        }
        throw new Refused('no_version', 404);
    }

    /** The checksum factorio.com publishes for this archive. Null: it names none for it. */
    public static function sum(string $version): ?string
    {
        $text = Outside::to(self::SUMS)->get(self::SUMS)->throw()->body();
        throw_unless(preg_match('/[0-9a-f]{64}\s+factorio/', $text) === 1, \RuntimeException::class, 'The list of checksums could not be read.');

        return preg_match('/^([0-9a-f]{64})\s+factorio[-_]headless[-_](?:linux|linux64|x64)[-_]'.preg_quote($version, '/').'\.tar\.xz\s*$/m', $text, $part) === 1 ? $part[1] : null;
    }

    private static function is(mixed $version): bool
    {
        return is_string($version) && preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,4}$/D', $version) === 1;
    }

    private static function json(string $url): array
    {
        $answer = Outside::to($url)->get($url)->throw();
        throw_if(strlen($answer->body()) > 3_000_000, \RuntimeException::class, 'The answer is too large.');

        return $answer->json() ?? throw new \RuntimeException('The answer could not be read.');
    }
}
