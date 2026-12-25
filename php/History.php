<?php

declare(strict_types=1);

namespace Factorio;

/** What settings were before they were changed, so that the last change can be taken back. Passwords are never written down here. */
final readonly class History
{
    public const string FOLDER = ServerFiles::OURS.'/history';

    private const int MOST = 30;

    public function __construct(private ServerFiles $files) {}

    /** @param array<string, mixed> $values the old ones; null: it was not there */
    public function keep(string $sheet, array $values): void
    {
        if ($values === []) {
            return;
        }
        $this->files->folder(self::FOLDER);
        $this->files->write(self::FOLDER.'/'.self::part($sheet).'-'.(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Ymd-His-u').'.json', (string) json_encode(['sheet' => $sheet, 'values' => $values], JSON_PRESERVE_ZERO_FRACTION));
        $old = array_slice($this->all($sheet), self::MOST);
        $old === [] || $this->files->remove(...array_map(fn (string $name): string => self::FOLDER."/$name", $old));
    }

    /** When the last change was made that can be taken back. */
    public function last(string $sheet): ?int
    {
        $name = $this->all($sheet)[0] ?? null;

        return $name === null ? null : (int) \DateTimeImmutable::createFromFormat('Ymd-His', substr($name, strlen(self::part($sheet)) + 1, 15), new \DateTimeZone('UTC'))->getTimestamp();
    }

    /** @return array<string, mixed> */
    public function values(string $sheet): array
    {
        $name = $this->all($sheet)[0] ?? throw new Refused('no_history', 404);
        $note = json_decode((string) $this->files->text(self::FOLDER."/$name", 200_000), true);
        throw_unless(is_array($note) && ($note['sheet'] ?? null) === $sheet && is_array($note['values'] ?? null), new Refused('no_history', 404));

        return $note['values'];
    }

    public function used(string $sheet): void
    {
        $name = $this->all($sheet)[0] ?? null;
        $name === null || $this->files->remove(self::FOLDER."/$name");
    }

    /** @return list<string> the newest first */
    private function all(string $sheet): array
    {
        $names = array_values(array_filter(array_map(strval(...), array_keys($this->files->in(self::FOLDER))), fn (string $name): bool => preg_match('/^'.self::part($sheet).'-\d{8}-\d{6}-\d+\.json$/D', $name) === 1));
        rsort($names);

        return $names;
    }

    private static function part(string $sheet): string
    {
        return substr(sha1($sheet), 0, 12);
    }
}
