<?php

declare(strict_types=1);

namespace FGTCLB\HisClientFacade\Collection;

use FGTCLB\HisClientFacade\Model\EntityInterface;

/**
 * A collection of which some items could not be fetched from HIS. The
 * identifiers of these items are known, so existing records for them can
 * be retained instead of being treated as removed.
 *
 * As the position of the unavailable items is unknown, first() and last()
 * throw an IncompleteResponseException if any item is unavailable, instead
 * of returning another item.
 *
 * @template TValue of EntityInterface
 * @template-extends CollectionInterface<TValue>
 */
interface PartialCollectionInterface extends CollectionInterface
{
    /**
     * @return list<string> Entity identifiers of the items that could not be fetched.
     */
    public function getUnavailableIdentifiers(): array;
}
