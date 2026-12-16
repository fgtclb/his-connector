<?php

declare(strict_types=1);

namespace FGTCLB\HisClientFacade\Model;

/**
 * An entity of which some related data could not be fetched from HIS, for
 * example because HIS failed to send a response. An unavailable property is
 * not the same as an empty one: mapping it would overwrite existing data.
 */
interface PartialEntityInterface extends EntityInterface
{
    /**
     * @return list<string> Names of the properties that could not be fetched.
     */
    public function getUnavailableProperties(): array;
}
