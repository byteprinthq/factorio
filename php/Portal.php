<?php

declare(strict_types=1);

namespace Factorio;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/** mods.factorio.com. Its list and its pages are open to everybody; the files only to an account that owns the game. */
final class Portal
{
    private const string HOME = 'https://mods.factorio.com';

    /** So many lie in one part of the list. */
    private const int PART = 2000;

    private const string INDEX = 'factorio:portal:v1';

    /** @return array<string, mixed>|null everything about one mod; null: there is none */
    public static function mod(string $name): ?array
    {
        throw_unless(preg_match(Mods::NAME, $name) === 1, new Refused('no_mod', 404));

        return self::remember('mod:'.sha1($name), 900, function () use ($name): ?array {
            $answer = self::ask('/api/mods/'.rawurlencode($name).'/full');

            return $answer === null ? null : self::one($answer) + ['description' => Say::line(self::text($answer, 'summary'), 500), 'changelog' => mb_substr(mb_scrub(self::text($answer, 'changelog')), 0, 6000),
                'updated' => self::text($answer, 'updated_at'), 'licence' => Say::line(self::text(is_array($answer['license'] ?? null) ? $answer['license'] : [], 'title'), 80)];
        });
    }

    /** The releases of several mods at once, without what they need: the portal leaves that out here. @param list<string> $names @return array<string, array<string, mixed>> */
    public static function several(array $names): array
    {
        sort($names);
        $all = [];
        foreach (array_chunk($names, 50) as $some) {
            $all += self::remember('some:'.sha1(implode("\0", $some)), 3600, function () use ($some): array {
                $found = [];
                foreach (self::ask('/api/mods?page_size=max&hide_deprecated=false&'.implode('&', array_map(fn (string $name): string => 'namelist='.rawurlencode($name), $some)))['results'] ?? [] as $one) {
                    is_array($one) && ($one = self::one($one)) && $found[$one['name']] = $one;
                }

                return $found;
            });
        }

        return $all;
    }

    /** @return array<string, mixed> only what is used, and only what looks as it should */
    private static function one(array $data): array
    {
        $all = [];
        foreach (is_array($data['releases'] ?? null) ? $data['releases'] : [] as $one) {
            if (! is_array($one) || ! is_string($one['version'] ?? null) || preg_match('/^\d{1,5}\.\d{1,5}\.\d{1,5}$/D', $one['version']) !== 1 || preg_match('/^[0-9a-f]{40}$/D', self::text($one, 'sha1')) !== 1
                || preg_match('#^/download/[^\x00-\x20?\#\\\\]{1,250}$#D', self::text($one, 'download_url')) !== 1) {
                continue;
            }
            $info = is_array($one['info_json'] ?? null) ? $one['info_json'] : [];
            $all[] = ['version' => $one['version'], 'line' => Program::line(self::text($info, 'factorio_version')), 'needs' => array_values(array_filter(is_array($info['dependencies'] ?? null) ? $info['dependencies'] : [], is_string(...))),
                'at' => self::text($one, 'released_at'), 'sha1' => $one['sha1'], 'from' => $one['download_url']];
        }
        usort($all, fn (array $a, array $b): int => version_compare($b['version'], $a['version']));

        return ['name' => self::text($data, 'name'), 'title' => Say::line(self::text($data, 'title'), 100) ?: self::text($data, 'name'), 'owner' => Say::line(self::text($data, 'owner'), 60), 'downloads' => (int) ($data['downloads_count'] ?? 0), 'releases' => $all];
    }

    /**
     * The search of the portal itself needs an account, its list does not. So the list is kept here, a day at a time, and looked through here.
     *
     * @return array{list: list<array<string, mixed>>, more: bool, state: string} state: ready, coming, away
     */
    public static function search(string $words, ?string $line, int $page): array
    {
        $about = Cache::get(self::INDEX);
        if ($about === null || $about['at'] < time() - 86_400) {
            // Not again and again when the portal does not answer.
            Cache::add(self::INDEX.':asked', time(), 300) && Index::dispatch();
        }
        if ($about === null) {
            return ['list' => [], 'more' => false, 'state' => Cache::get(self::INDEX.':away') ? 'away' : 'coming'];
        }
        $needles = array_filter(explode(' ', mb_strtolower(Say::line($words, 80))));
        $hits = [];
        for ($part = 0; $part < $about['parts']; $part++) {
            $text = Cache::get(self::INDEX.":$about[mark]:$part");
            foreach (is_string($text) ? json_decode((string) gzdecode($text), true) ?? [] : [] as [$name, $title, $owner, $summary, $downloads, $made]) {
                if ($line !== null && $made !== $line) {
                    continue;
                }
                $near = mb_strtolower("$name $title");
                $far = mb_strtolower("$owner $summary");
                $score = 0;
                foreach ($needles as $needle) {
                    $hit = str_contains($near, $needle) ? 2 : (str_contains($far, $needle) ? 1 : 0);
                    if ($hit === 0) {
                        continue 2;
                    }
                    $score += $hit;
                }
                // The whole word as the name of the mod comes first.
                $score += $needles !== [] && (mb_strtolower($title) === implode(' ', $needles) || mb_strtolower($name) === implode(' ', $needles)) ? 100 : 0;
                $hits[] = [$score, $downloads, $name, $title, $owner, $summary, $made];
            }
        }
        usort($hits, fn (array $a, array $b): int => $b[0] <=> $a[0] ?: $b[1] <=> $a[1]);

        return ['list' => array_map(fn (array $one): array => ['name' => $one[2], 'title' => $one[3], 'owner' => $one[4], 'summary' => $one[5], 'downloads' => $one[1], 'line' => $one[6]], array_slice($hits, 20 * ($page - 1), 20)),
            'more' => count($hits) > 20 * $page, 'state' => 'ready'];
    }

    /** One part of the list after the other, in the queue: all at once would not fit into the memory of a worker. */
    public static function index(): void
    {
        $mark = bin2hex(random_bytes(4));
        try {
            for ($page = 1, $pages = 1; $page <= $pages && $page <= 60; $page++) {
                $answer = self::ask('/api/mods?sort=name&sort_order=asc&page_size='.self::PART."&page=$page", 40);
                throw_unless(is_array($answer['results'] ?? null), RuntimeException::class, 'The list of the portal could not be read.');
                $pages = (int) ($answer['pagination']['page_count'] ?? 1);
                $part = [];
                foreach ($answer['results'] as $one) {
                    if (is_array($one) && preg_match(Mods::NAME, self::text($one, 'name')) === 1) {
                        $part[] = [$one['name'], Say::line(self::text($one, 'title'), 100) ?: $one['name'], Say::line(self::text($one, 'owner'), 60), Say::line(self::text($one, 'summary'), 200), (int) ($one['downloads_count'] ?? 0),
                            Program::line(self::text(is_array($one['latest_release']['info_json'] ?? null) ? $one['latest_release']['info_json'] : [], 'factorio_version'))];
                    }
                }
                unset($answer);
                // A day longer than it is asked for anew, so that an old list serves while the new one comes.
                Cache::put(self::INDEX.":$mark:".($page - 1), gzencode((string) json_encode($part, JSON_UNESCAPED_UNICODE), 6), 8 * 86_400);
            }
            $old = Cache::get(self::INDEX);
            Cache::put(self::INDEX, ['at' => time(), 'mark' => $mark, 'parts' => $page - 1], 7 * 86_400);
            for ($n = 0; $n < ($old['parts'] ?? 0); $n++) {
                Cache::forget(self::INDEX.":$old[mark]:$n");
            }
            Cache::forget(self::INDEX.':away');
        } catch (Throwable $problem) {
            logger()->info('factorio: the list of the mod portal could not be fetched', ['problem' => $problem->getMessage()]);
            Cache::put(self::INDEX.':away', true, 300);
        }
    }

    /** Whether the portal knows this name and key: it says which mods they marked. */
    public static function knows(string $name, string $token): bool
    {
        $answer = self::signed('/api/bookmarks', ['username' => $name, 'token' => $token]);
        throw_if($answer->serverError() || $answer->status() === 429, new Refused('portal_away', 503));

        return $answer->successful() && is_array($answer->json());
    }

    /**
     * Where the file of a release really lies. The portal answers a signed question with an address of its own that is good for a while; only that one
     * is given to the node, so the key of the person stays in the panel.
     *
     * @return array{url: string, size: int}
     */
    public static function file(string $from, Account $account): array
    {
        $answer = self::signed($from, $account->sign() ?? throw new Refused('key_lost'));
        $url = $answer->redirect() ? $answer->header('Location') : '';
        // Without a good key the portal sends the person to its page for signing in.
        throw_if($answer->status() === 403 || $answer->status() === 401 || str_starts_with($url, '/') || str_starts_with($url, self::HOME.'/login'), new Refused('key_refused'));
        throw_if($url === '', new Refused('portal_away', 503));
        for ($step = 0; $step < 4; $step++) {
            try {
                $head = Outside::to($url)->head($url);
            } catch (ConnectionException) {
                throw new Refused('portal_away', 503);
            }
            if (! $head->redirect()) {
                $size = (int) $head->header('Content-Length');
                throw_unless($head->successful() && $size > 0 && $size <= Mods::LARGEST, new Refused('portal_away', 503));

                return ['url' => $url, 'size' => $size];
            }
            $url = $head->header('Location');
        }
        throw new Refused('portal_away', 503);
    }

    /** The key stands in the address, because the portal takes it no other way. So no error of this request is passed on: it would carry the address. */
    private static function signed(string $path, array $sign): \Illuminate\Http\Client\Response
    {
        try {
            return Outside::to(self::HOME)->get(self::HOME.$path, $sign);
        } catch (Throwable) {
            throw new Refused('portal_away', 503);
        }
    }

    private static function ask(string $path, int $seconds = 15): ?array
    {
        try {
            $answer = Outside::to(self::HOME, $seconds)->get(self::HOME.$path);
        } catch (Throwable $problem) {
            logger()->info('factorio: the mod portal did not answer', ['problem' => $problem->getMessage()]);
            throw new Refused('portal_away', 503);
        }
        if ($answer->status() === 404) {
            return null;
        }
        $body = $answer->successful() ? $answer->body() : '';
        $data = strlen($body) > 12_000_000 ? null : json_decode($body, true, 32);
        throw_unless(is_array($data), new Refused('portal_away', 503));

        return $data;
    }

    private static function remember(string $key, int $seconds, \Closure $ask): mixed
    {
        $found = Cache::get("factorio:portal:$key");
        if ($found === null) {
            $found = ['is' => $ask()];
            Cache::put("factorio:portal:$key", $found, $seconds);
        }

        return $found['is'];
    }

    private static function text(array $from, string $key): string
    {
        return is_string($from[$key] ?? null) ? $from[$key] : '';
    }
}
