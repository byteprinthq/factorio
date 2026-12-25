<?php

declare(strict_types=1);

namespace Factorio;

/** Puts words of a person into a command so that they stay words. */
final class Say
{
    /** Names of accounts of the game, as factorio.com gives them out. A name with a space would be a name and a reason. */
    public const string NAME = '/^[A-Za-z0-9_.-]{1,60}$/D';

    /** One line without signs that steer; what is said in the game may be this long. */
    public static function line(string $text, int $most = 200): string
    {
        return mb_substr(trim((string) preg_replace('/[\p{C}\p{Z}\s]+/u', ' ', mb_scrub($text))), 0, $most);
    }

    /** Plain words in the console are said to everybody. A slash in front would make a command of them, square brackets a picture or a link. */
    public static function broadcast(string $text): string
    {
        $text = ltrim(strtr(self::line($text), ['[' => '(', ']' => ')']), '/ ');
        throw_if($text === '', new Refused('value', 422));

        return "/shout $text";
    }

    public static function name(string $name): string
    {
        throw_unless(preg_match(self::NAME, $name) === 1, new Refused('bad_player', 422));

        return $name;
    }
}
