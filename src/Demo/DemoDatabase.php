<?php

declare(strict_types=1);

namespace App\Demo;

use Doctrine\DBAL\Connection;
use PDO;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Uid\Uuid;

final class DemoDatabase
{
    public const MARKER = 'lbb.demo-fixtures';
    private const APPLICATION_ID = 0x4c424244; // LBBD

    public static function path(string $input): string
    {
        if (trim($input) === '' || preg_match('~[\x00-\x1f\\\\]|^[\w+.-]+:~', $input)) {
            throw new \InvalidArgumentException('Specify a local SQLite file with --database or LBB_DEMO_DATABASE.');
        }
        $path = Path::makeAbsolute($input, getcwd());
        if (str_ends_with($path, '/storage/database/app.sqlite')) {
            throw new \InvalidArgumentException('Refusing the live database path (storage/database/app.sqlite).');
        }
        for ($part = $path; $part !== '/'; $part = dirname($part)) {
            clearstatcache(true, $part);
            if (is_link($part)) {
                throw new \InvalidArgumentException('The demo database path must not contain symlinks.');
            }
        }
        if (!is_dir(dirname($path))) {
            throw new \InvalidArgumentException('The demo database needs an existing parent directory.');
        }

        return $path;
    }

    /** @return array<string, int>|null */
    public static function target(string $path): ?array
    {
        clearstatcache(true);
        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            if (file_exists($path.$suffix) || is_link($path.$suffix)) {
                throw new \InvalidArgumentException('Refusing a database with SQLite journal files.');
            }
        }
        if (!file_exists($path) && !is_link($path)) {
            return null;
        }
        $stat = lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
            throw new \InvalidArgumentException('The demo database must be a regular file without links.');
        }

        return array_intersect_key($stat, array_flip(['dev', 'ino', 'size', 'mtime', 'ctime']));
    }

    /** @return array{artifacts: string, reviewId: string, detailId: string, findingCount: int} */
    public static function readMarker(string $path): array
    {
        $target = self::target($path);
        if ($target !== null && $target['size'] > 0) {
            try {
                $pdo = new PDO('sqlite:'.$path, options: [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
                if ((int) $pdo->query('PRAGMA application_id')->fetchColumn() === self::APPLICATION_ID) {
                    $query = $pdo->prepare('SELECT value FROM setting WHERE id = ?');
                    $query->execute([self::MARKER]);
                    $marker = json_decode((string) $query->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
                    if (is_string($marker['artifacts'] ?? null) && preg_match('/^[a-f0-9]{24}$/D', $marker['artifacts'])
                        && is_string($marker['reviewId'] ?? null) && Uuid::isValid($marker['reviewId'])
                        && is_string($marker['detailId'] ?? null) && Uuid::isValid($marker['detailId'])
                        && is_int($marker['findingCount'] ?? null)) {
                        return $marker;
                    }
                }
            } catch (\PDOException|\JsonException) {
                // An arbitrary nonempty file is never eligible for replacement.
            }
        }

        throw new \InvalidArgumentException('Expected a database marked by app:demo:seed.');
    }

    public static function mark(Connection $db, array $marker): void
    {
        $db->executeStatement('PRAGMA application_id = '.self::APPLICATION_ID);
        $db->insert('setting', [
            'id' => self::MARKER,
            'value' => json_encode($marker, JSON_THROW_ON_ERROR),
            'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
    }

    public static function artifacts(string $path, string $generation): string
    {
        return $path.'.artifacts-'.$generation;
    }
}
