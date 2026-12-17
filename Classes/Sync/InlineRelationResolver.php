<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Sync;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\RelationHandler;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Reads 1:n inline relations, which store the parent UID in a foreign field
 * of the child records, based on the TCA schema.
 */
final readonly class InlineRelationResolver
{
    public function __construct(
        private TcaSchemaFactory $tcaSchemaFactory,
        private ConnectionPool $connectionPool,
    ) {}

    /**
     * Whether the field is an inline relation storing the parent UID in
     * a foreign field of the child records, without an MM table.
     */
    public function isForeignFieldRelation(string $tableName, string $fieldName): bool
    {
        if (!$this->tcaSchemaFactory->has($tableName)) {
            return false;
        }
        $schema = $this->tcaSchemaFactory->get($tableName);
        if (!$schema->hasField($fieldName)) {
            return false;
        }
        return $this->isForeignFieldConfiguration($schema->getField($fieldName)->getConfiguration());
    }

    /**
     * Returns the inline relations of a table that store the parent UID in
     * a foreign field of the child records.
     *
     * @return array<string, array<string, mixed>> TCA configuration by field name
     */
    public function getForeignFieldRelations(string $tableName): array
    {
        if (!$this->tcaSchemaFactory->has($tableName)) {
            return [];
        }
        $relations = [];
        foreach ($this->tcaSchemaFactory->get($tableName)->getFields() as $field) {
            $configuration = $field->getConfiguration();
            if ($this->isForeignFieldConfiguration($configuration)) {
                $relations[$field->getName()] = $configuration;
            }
        }
        return $relations;
    }

    /**
     * Returns the UIDs of all records linked to the parent in the live
     * workspace, in their current order. Hidden records are included,
     * deleted records are not. This is what the TYPO3 DataHandler counts.
     *
     * @return list<int>
     */
    public function findLinkedUids(ExistingInlineRelation $relation): array
    {
        $configuration = $this->tcaSchemaFactory->get($relation->parentTable)->getField($relation->fieldName)->getConfiguration();
        $relationHandler = GeneralUtility::makeInstance(RelationHandler::class);
        $relationHandler->start('', (string)$configuration['foreign_table'], '', $relation->parentUid, $relation->parentTable, $configuration);
        return array_values(array_map(intval(...), $relationHandler->getValueArray()));
    }

    /**
     * Adds the constraints selecting the child records of the given parents
     * to a query on the foreign table of the relation, including the parent
     * table and match fields if configured.
     *
     * @param array<string, mixed> $configuration TCA configuration of the inline field
     * @param list<int> $parentUids
     */
    public function addChildConstraints(QueryBuilder $queryBuilder, string $parentTable, array $configuration, array $parentUids): void
    {
        $queryBuilder->andWhere($queryBuilder->expr()->in(
            (string)$configuration['foreign_field'],
            $queryBuilder->createNamedParameter($parentUids, Connection::PARAM_INT_ARRAY),
        ));
        if (!empty($configuration['foreign_table_field'])) {
            $queryBuilder->andWhere($queryBuilder->expr()->eq(
                (string)$configuration['foreign_table_field'],
                $queryBuilder->createNamedParameter($parentTable),
            ));
        }
        foreach ((array)($configuration['foreign_match_fields'] ?? []) as $fieldName => $value) {
            $queryBuilder->andWhere($queryBuilder->expr()->eq(
                (string)$fieldName,
                $queryBuilder->createNamedParameter($value),
            ));
        }
    }

    /**
     * Adds the constraints excluding the child records of any existing parent
     * of the relation to a query on the foreign table of the relation. Records
     * of a deleted parent are not excluded, records with an unknown parent
     * (NULL) are.
     *
     * @param array<string, mixed> $configuration TCA configuration of the inline field
     */
    public function addNotChildConstraints(QueryBuilder $queryBuilder, string $parentTable, array $configuration): void
    {
        $parentQueryBuilder = $this->connectionPool->getQueryBuilderForTable($parentTable);
        $parentQueryBuilder->getRestrictions()
            ->removeAll()
            ->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $parentQueryBuilder->select('parent.uid')->from($parentTable, 'parent');
        $constraints = [
            $queryBuilder->expr()->eq((string)$configuration['foreign_field'], $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
            $queryBuilder->expr()->notIn((string)$configuration['foreign_field'], $parentQueryBuilder->getSQL()),
        ];
        if (!empty($configuration['foreign_table_field'])) {
            $constraints[] = $queryBuilder->expr()->neq(
                (string)$configuration['foreign_table_field'],
                $queryBuilder->createNamedParameter($parentTable),
            );
        }
        foreach ((array)($configuration['foreign_match_fields'] ?? []) as $fieldName => $value) {
            $constraints[] = $queryBuilder->expr()->neq(
                (string)$fieldName,
                $queryBuilder->createNamedParameter($value),
            );
        }
        $queryBuilder->andWhere($queryBuilder->expr()->or(...$constraints));
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function isForeignFieldConfiguration(array $configuration): bool
    {
        return ($configuration['type'] ?? '') === 'inline'
            && !empty($configuration['foreign_table'])
            && !empty($configuration['foreign_field'])
            && empty($configuration['MM']);
    }
}
