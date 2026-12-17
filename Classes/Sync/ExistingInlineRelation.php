<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Sync;

use FGTCLB\HisConnector\Configuration\MappingConfiguration;

/**
 * References the 1:n inline relation of a parent record that already exists
 * in the database. The parent can still link records that the source no
 * longer returns, see InlineRelationResolver::findLinkedUids().
 */
final readonly class ExistingInlineRelation
{
    /**
     * @param string $parentTable Table owning the inline field
     * @param int $parentUid Persisted parent UID
     * @param string $fieldName Inline field of the parent table
     * @param MappingConfiguration $childMapping Mapping of the child records
     */
    public function __construct(
        public string $parentTable,
        public int $parentUid,
        public string $fieldName,
        public MappingConfiguration $childMapping,
    ) {}
}
