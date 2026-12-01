<?php

declare(strict_types=1);

namespace App\Pipeline\Profile;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final class ProfileStore
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ProfileValidator $validator,
    ) {
    }

    /** Create a profile from a decoded JSON definition, including an unresolved draft. */
    public function create(\stdClass $definition, string $actor): array
    {
        $this->assertValid($definition);
        $id = Uuid::v7()->toRfc4122();

        return $this->connection->transactional(function () use ($definition, $actor, $id): array {
            $this->connection->insert('pipeline_profile', ['id' => $id, 'name' => $definition->name, 'active_revision' => 1]);

            return $this->append($id, 1, $definition, $actor);
        });
    }

    public function update(string $id, int $expectedRevision, \stdClass $definition, string $actor): array
    {
        $this->assertValid($definition);

        return $this->connection->transactional(function () use ($id, $expectedRevision, $definition, $actor): array {
            $changed = $this->connection->executeStatement(
                'UPDATE pipeline_profile SET name = ?, active_revision = active_revision + 1 WHERE id = ? AND active_revision = ? AND archived_at IS NULL',
                [$definition->name, $id, $expectedRevision],
            );
            $this->assertChanged($changed);

            return $this->append($id, $expectedRevision + 1, $definition, $actor);
        });
    }

    public function archive(string $id, int $expectedRevision): void
    {
        $changed = $this->connection->executeStatement(
            'UPDATE pipeline_profile SET archived_at = ? WHERE id = ? AND active_revision = ? AND archived_at IS NULL',
            [self::now(), $id, $expectedRevision],
        );
        $this->assertChanged($changed);
    }

    /** A running job supplies its exact revision, which remains readable after archive. */
    public function find(string $id, ?int $revision = null): ?array
    {
        $row = $revision === null
            ? $this->connection->fetchAssociative(
                'SELECT r.* FROM pipeline_profile p
                 JOIN pipeline_profile_revision r ON r.profile_id = p.id AND r.revision = p.active_revision
                 WHERE p.id = ? AND p.archived_at IS NULL',
                [$id],
            )
            : $this->connection->fetchAssociative(
                'SELECT * FROM pipeline_profile_revision WHERE profile_id = ? AND revision = ?',
                [$id, $revision],
            );

        return $row === false ? null : $this->decode($row);
    }

    private function append(string $id, int $revision, \stdClass $definition, string $actor): array
    {
        $json = json_encode(self::canonical($definition), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $row = [
            'profile_id' => $id,
            'revision' => $revision,
            'schema_version' => $definition->schemaVersion,
            'payload_json' => $json,
            'sha256' => hash('sha256', $json),
            'created_at' => self::now(),
            'actor' => $actor,
        ];
        $this->connection->insert('pipeline_profile_revision', $row);

        return $this->decode($row);
    }

    private function decode(array $row): array
    {
        return [
            'id' => $row['profile_id'],
            'revision' => (int) $row['revision'],
            'schemaVersion' => (int) $row['schema_version'],
            'definition' => json_decode($row['payload_json'], false, 16, JSON_THROW_ON_ERROR),
            'sha256' => $row['sha256'],
            'createdAt' => $row['created_at'],
            'actor' => $row['actor'],
        ];
    }

    private static function canonical(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $fields = get_object_vars($value);
            ksort($fields, SORT_STRING);

            return (object) array_map(self::canonical(...), $fields);
        }

        return is_array($value) ? array_map(self::canonical(...), $value) : $value;
    }

    private function assertValid(\stdClass $definition): void
    {
        $error = $this->validator->validate($definition)['errors'][0] ?? null;
        if ($error !== null) {
            throw new \InvalidArgumentException(sprintf('Invalid pipeline profile (%s at "%s").', $error['code'], $error['path']));
        }
    }

    private function assertChanged(int $changed): void
    {
        if ($changed !== 1) {
            throw new \RuntimeException('The pipeline profile is missing, archived or has a newer revision.');
        }
    }

    private static function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(DATE_ATOM);
    }
}
