<?php

declare(strict_types=1);

namespace FGTCLB\HisClientFacade\Exception;

/**
 * HIS failed to send data that is known to be unavailable for some records,
 * see OptionalSoapResponse. Existing data derived from it must be retained,
 * mapping an empty value or a fallback instead would overwrite it.
 */
final class IncompleteResponseException extends Exception {}
