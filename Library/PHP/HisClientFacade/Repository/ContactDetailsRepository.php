<?php

declare(strict_types=1);

namespace FGTCLB\HisClientFacade\Repository;

use FGTCLB\HisClient\PersonAddressService\Service\Service as PersonAddressService;
use FGTCLB\HisClient\PersonAddressService\Struct\ReadAddresses202506;
use FGTCLB\HisClient\PersonAddressService\Struct\ReadAddresses202506Response;
use FGTCLB\HisClientFacade\Collection\ContactDetailsCollection;
use FGTCLB\HisClientFacade\Exception\Exception;
use FGTCLB\HisClientFacade\Exception\IncompleteResponseException;
use FGTCLB\HisClientFacade\Factory\ContactDetailsFactory;
use FGTCLB\HisClientFacade\Model\ContactDetails;
use FGTCLB\HisClientFacade\Soap\OptionalSoapResponse;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * @implements RepositoryInterface<ContactDetails>
 */
readonly class ContactDetailsRepository implements RepositoryInterface
{
    public function __construct(
        private PersonAddressService $personAddressService,
        private ContactDetailsFactory $contactDetailsFactory,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * @throws IncompleteResponseException If HIS failed to send the addresses
     */
    public function findByPersonIdForLanguage(int $personId, string $language): ContactDetailsCollection
    {
        try {
            /** @var ReadAddresses202506Response */
            $personAddressesResponse = $this->personAddressService->readAddresses202506(new ReadAddresses202506($personId));
        } catch (\SoapFault $e) {
            if (OptionalSoapResponse::Addresses->canSkip($e, $this->logger)) {
                throw new IncompleteResponseException('Contact details are unavailable.', 1797429302);
            }
            throw new Exception(sprintf(
                'Unable to fetch addresses of person "%d": %s',
                $personId,
                $e->getMessage(),
            ), 1785244137, $e);
        }
        $contactDetails = [];
        foreach ($personAddressesResponse->getPersonAddressesByNotifications202506()->getPersonAddressesByNotification202506() ?? [] as $addresses) {
            $contactDetails[] = $this->contactDetailsFactory->create($personId, $addresses, $language);
        }
        return ContactDetailsCollection::fromArray($contactDetails);
    }

    public function getObjectType(): string
    {
        return ContactDetails::class;
    }
}
