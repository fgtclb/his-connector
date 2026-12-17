<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Sync;

use FGTCLB\HisConnector\Configuration\MappingConfiguration;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;

#[AsAlias(SyncRecordStatusCheckerInterface::class)]
final readonly class SyncRecordStatusChecker implements SyncRecordStatusCheckerInterface
{
    public function __construct(private ConnectionPool $connectionPool) {}

    public function recordShouldBeSkipped(SyncRecord $syncRecord, MappingConfiguration $mappingConfig): bool
    {
        if (!$mappingConfig->skipField || $this->isRelatedToNewRecord($syncRecord)) {
            return false;
        }
        $queryBuilder = $this->getQueryBuilderForTable($syncRecord->tableName);
        $constraints = [];
        foreach ($syncRecord->getIdentifyingFields() as $field) {
            $constraints[] = $queryBuilder->expr()->eq($field->getName(), $queryBuilder->createNamedParameter($field->getValue()));
        }
        $existingRecord = $queryBuilder
            ->select($mappingConfig->skipField)
            ->from($syncRecord->tableName)
            ->where(...$constraints)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();
        return (bool)($existingRecord[$mappingConfig->skipField] ?? false);
    }

    public function determineInsertUpdateIdFromDatabase(SyncRecord $syncRecord): ?int
    {
        if ($this->isRelatedToNewRecord($syncRecord)) {
            return null;
        }
        $queryBuilder = $this->getQueryBuilderForTable($syncRecord->tableName);
        $constraints = [];
        foreach ($syncRecord->getIdentifyingFields() as $field) {
            $constraints[] = $queryBuilder->expr()->eq($field->getName(), $queryBuilder->createNamedParameter($field->getValue()));
        }
        $existingRecord = $queryBuilder
            ->select('uid')
            ->from($syncRecord->tableName)
            ->where(...$constraints)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();
        return $existingRecord['uid'] ?? null;
    }

    /**
     * The parent of the record is created in this run, so the relation holds its
     * "NEW…" placeholder and the record cannot exist yet. Comparing the
     * placeholder with an integer column fails on PostgreSQL, and matches
     * records without parent on MySQL and MariaDB.
     */
    private function isRelatedToNewRecord(SyncRecord $syncRecord): bool
    {
        $relationValue = $syncRecord->relation?->getValue();
        return is_string($relationValue) && str_starts_with($relationValue, 'NEW');
    }

    private function getQueryBuilderForTable(string $tableName): QueryBuilder
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($tableName);
        $queryBuilder->getRestrictions()->removeAll()->add(new DeletedRestriction());
        return $queryBuilder;
    }
}
