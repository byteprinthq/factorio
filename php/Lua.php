<?php

declare(strict_types=1);

namespace Factorio;

/**
 * Reads the tables the game itself describes its presets and resources with. Nothing is run: only tables, texts, numbers, sums of numbers and names are
 * understood, and what else stands there comes back as nothing.
 */
final class Lua
{
    /** The only names with a value that stand in the presets, all from before 2.0. */
    private const array KNOWN = ['defines.difficulty_settings.recipe_difficulty.normal' => 0, 'defines.difficulty_settings.recipe_difficulty.expensive' => 1,
        'defines.difficulty_settings.technology_difficulty.normal' => 0, 'defines.difficulty_settings.technology_difficulty.expensive' => 1];

    /** @var list<string> */
    private array $words;

    private int $at = 0;

    private function __construct(string $text)
    {
        $text = (string) preg_replace('/--\[\[.*?\]\]|--[^\n]*/s', '', $text);
        preg_match_all('/"(?:[^"\\\\\n]|\\\\.)*"|\'(?:[^\'\\\\\n]|\\\\.)*\'|\d+(?:\.\d+)?(?:[eE][+-]?\d+)?|[A-Za-z_][\w.]*|\S/', $text, $all);
        $this->words = $all[0];
    }

    /** What is given to "data:extend". @return list<array<array-key, mixed>> */
    public static function extended(string $text): array
    {
        if (strlen($text) > 1_000_000) {
            return [];
        }
        $lua = new self($text);
        $found = [];
        foreach ($lua->words as $at => $word) {
            if ($word === 'extend' && ($lua->words[$at + 1] ?? '') === '(' && ($lua->words[$at + 2] ?? '') === '{') {
                $lua->at = $at + 2;
                try {
                    $found = [...$found, ...array_values(array_filter($lua->value(0), is_array(...)))];
                } catch (\UnexpectedValueException) {
                    // Another part of the file may still be plain.
                }
            }
        }

        return $found;
    }

    private function value(int $deep): mixed
    {
        throw_if($deep > 20, \UnexpectedValueException::class);
        $word = $this->words[$this->at++] ?? throw new \UnexpectedValueException;
        if ($word === '{') {
            return $this->table($deep);
        }
        if ($word[0] === '"' || $word[0] === "'") {
            return stripslashes(substr($word, 1, -1));
        }
        $sign = 1;
        if ($word === '-') {
            [$sign, $word] = [-1, $this->words[$this->at++] ?? ''];
        }
        if (is_numeric($word)) {
            $number = $sign * ($word + 0);
            while (in_array($this->words[$this->at] ?? '', ['*', '/'], true) && is_numeric($next = $this->words[$this->at + 1] ?? '')) {
                $number = $this->words[$this->at] === '*' ? $number * ($next + 0) : ((float) $next === 0.0 ? throw new \UnexpectedValueException : $number / ($next + 0));
                $this->at += 2;
            }

            return $number;
        }
        if ($word === 'true' || $word === 'false') {
            return $word === 'true';
        }
        // Everything else is worked out by the game: passed over up to the end of this value.
        for ($open = 0; isset($this->words[$this->at]); $this->at++) {
            $next = $this->words[$this->at];
            if ($open === 0 && in_array($next, [',', ';', '}'], true)) {
                break;
            }
            $open += in_array($next, ['{', '(', '['], true) ? 1 : (in_array($next, ['}', ')', ']'], true) ? -1 : 0);
        }

        return self::KNOWN[$word] ?? null;
    }

    /** @return array<array-key, mixed> */
    private function table(int $deep): array
    {
        $all = [];
        while (true) {
            $word = $this->words[$this->at] ?? throw new \UnexpectedValueException;
            if ($word === '}') {
                $this->at++;

                return $all;
            }
            if ($word === ',' || $word === ';') {
                $this->at++;

                continue;
            }
            if ($word === '[') {
                $this->at++;
                $key = $this->value($deep + 1);
                throw_unless((is_string($key) || is_int($key)) && ($this->words[$this->at++] ?? '') === ']' && ($this->words[$this->at++] ?? '') === '=', \UnexpectedValueException::class);
                $all[$key] = $this->value($deep + 1);
            } elseif (preg_match('/^[A-Za-z_]\w*$/D', $word) === 1 && ($this->words[$this->at + 1] ?? '') === '=') {
                $this->at += 2;
                $all[$word] = $this->value($deep + 1);
            } else {
                $all[] = $this->value($deep + 1);
            }
        }
    }
}
