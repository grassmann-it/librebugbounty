<?php

namespace App\Repository;

use App\Entity\Evidence;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Evidence>
 */
class EvidenceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Evidence::class);
    }

    public function hasArtifactPath(string $relativePath): bool
    {
        // Historical records may include the storage prefix or Windows separators.
        return $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT 1 FROM evidence WHERE REPLACE(file_path, CHAR(92), '/') IN (?, ?) LIMIT 1",
            [$relativePath, 'storage/artifacts/'.$relativePath],
        ) !== false;
    }
}
