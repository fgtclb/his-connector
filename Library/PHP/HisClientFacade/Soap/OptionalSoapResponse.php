<?php

declare(strict_types=1);

namespace FGTCLB\HisClientFacade\Soap;

use Psr\Log\LoggerInterface;

/**
 * HIS operations that are known to fail for some records, because HIS cannot
 * send a null value in an element the WSDL declares as required. HIS then
 * answers with a SOAP fault instead of the data, for example "Null value not
 * allowed in response element: uniquename". The import can continue without
 * the response of these operations, as long as existing data is retained.
 */
enum OptionalSoapResponse: string
{
    case AcademicDegrees = 'readAllAcademicDegrees';
    case Addresses = 'readAddresses202506';
    case Affiliation = 'readAffiliation';
    case OrgUnitLid = 'getOrgunitLid';

    /**
     * Whether the fault is a known null value violation of this operation.
     * A known violation is logged with the operation and the field only, the
     * fault message is not logged, as it may contain personal data.
     */
    public function canSkip(\SoapFault $fault, LoggerInterface $logger): bool
    {
        if (preg_match('/\bNull value not allowed in response element:\s*(\w+)\.?(?=\s|$)/u', $fault->getMessage(), $matches) !== 1) {
            return false;
        }
        $fields = match ($this) {
            self::AcademicDegrees => ['uniquename'],
            self::Addresses => ['street', 'city', 'phoneNumber'],
            self::Affiliation => ['eaddress', 'addresstagId'],
            self::OrgUnitLid => ['lid'],
        };
        if (!in_array($matches[1], $fields, true)) {
            return false;
        }
        $logger->warning('HIS {operation} returned null for required field {field}.', [
            'operation' => $this->value,
            'field' => $matches[1],
        ]);
        return true;
    }
}
