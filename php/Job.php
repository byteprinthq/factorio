<?php

declare(strict_types=1);

namespace Factorio;

/**
 * One run of the program that is not the game: it draws a picture of a map or makes a new one. The node can only start a server, so for this one start a
 * script stands before the game. It deletes itself first, so nothing is left that could run a second time.
 */
final class Job
{
    public const string PREFIX = '[ -f .factorio/job.sh ] && exec bash .factorio/job.sh; ';

    public const string SCRIPT = ServerFiles::OURS.'/job.sh';

    public const string FOLDER = ServerFiles::OURS.'/job';

    /** Seconds the program may take. */
    public const int LONGEST = 300;

    public static function script(string $program): string
    {
        $longest = self::LONGEST;

        return <<<BASH
            #!/bin/bash
            # Written by the extension Factorio for one start: draws a picture of a map, or makes a map. The game itself does not run meanwhile.
            cd /home/container || exit 1
            rm -f .factorio/job.sh
            here=.factorio/job
            # One argument on each line, so nothing in them is ever read as a command.
            mapfile -t args < "\$here/args"
            echo "The Factorio program works on a map. This takes up to a few minutes, then the server is off again."
            timeout -k 5 $longest nice -n 5 $program "\${args[@]}" > "\$here/out.txt" 2>&1 < /dev/null
            echo "\$?" > "\$here/code.new" && mv "\$here/code.new" "\$here/code"
            echo "Done. The server is switched off now."
            # The node would take an end by itself for a crash, so the panel is waited for.
            for (( n = 0; n < 900; n++ )); do
                IFS= read -r -t 1 line
                [ \$? -eq 1 ] && sleep 1
                [ "\$line" = "/quit" ] && break
            done
            exit 0

            BASH;
    }

    /** A folder of its own to write in, so that neither the log nor the lock of the game is touched. */
    public static function config(): string
    {
        return "[path]\nread-data=__PATH__executable__/../../data\nwrite-data=".Place::HOME.'/'.self::FOLDER."/write\n";
    }

    public static function in(string $startup): bool
    {
        return str_contains($startup, self::PREFIX);
    }

    public static function without(string $startup): string
    {
        return str_replace(self::PREFIX, '', $startup);
    }

    /**
     * What went wrong, in the words of the program.
     */
    public static function reason(string $out): string
    {
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", mb_scrub($out)))));
        $line = array_find(array_reverse($lines), fn (string $one): bool => preg_match('/\bError\b/', $one) === 1) ?? end($lines) ?: '';
        $line = (string) preg_replace('/^\s*[\d.]+\s+(?:Error\s+)?(?:[\w.]+:\d+:\s*)?/', '', $line);

        return Say::line($line, 200);
    }

    /** "coal: totalEntityCount=347, totalRichness=286053, ..." @return array<string, int> name => how much of it */
    public static function amounts(string $out): array
    {
        preg_match_all('/([a-z][a-z0-9_-]{1,60}): totalEntityCount=\d+, totalRichness=(\d{1,18})/', $out, $all, PREG_SET_ORDER);

        return array_column(array_map(fn (array $one): array => [$one[1], (int) $one[2]], $all), 1, 0);
    }
}
