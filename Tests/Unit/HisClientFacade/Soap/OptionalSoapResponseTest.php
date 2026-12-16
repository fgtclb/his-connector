<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Tests\Unit\HisClientFacade\Soap;

use FGTCLB\HisClientFacade\Soap\OptionalSoapResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class OptionalSoapResponseTest extends UnitTestCase
{
    /**
     * @return iterable<string, array{OptionalSoapResponse, string}> Recognized operation and field pairs.
     */
    public static function requiredFields(): iterable
    {
        yield 'degree' => [OptionalSoapResponse::AcademicDegrees, 'uniquename'];
        yield 'street' => [OptionalSoapResponse::Addresses, 'street'];
        yield 'city' => [OptionalSoapResponse::Addresses, 'city'];
        yield 'phone' => [OptionalSoapResponse::Addresses, 'phoneNumber'];
        yield 'electronic address' => [OptionalSoapResponse::Affiliation, 'eaddress'];
        yield 'address tag' => [OptionalSoapResponse::Affiliation, 'addresstagId'];
        yield 'organization' => [OptionalSoapResponse::OrgUnitLid, 'lid'];
    }

    /**
     * @param OptionalSoapResponse $operation Operation that returned a malformed response.
     * @param string $field Required element containing xsi:nil.
     */
    #[Test]
    #[DataProvider('requiredFields')]
    public function warningContainsOnlyOperationAndField(OptionalSoapResponse $operation, string $field): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('warning')->with(
            'HIS {operation} returned null for required field {field}.',
            ['operation' => $operation->value, 'field' => $field],
        );
        foreach (['.', ' (private@example.org)'] as $suffix) {
            $fault = new \SoapFault('Client', 'Null value not allowed in response element: ' . $field . $suffix);
            $this->assertTrue($operation->canSkip($fault, $logger));
        }
    }

    #[Test]
    public function unexpectedFieldsAndOtherErrorsRemainFailures(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        foreach ([
            'Unknown city',
            'Null value not allowed in response element: electricity',
            'Null value not allowed in response element: city-code',
            'Null value not allowed in response element: city.name.',
            'Null value not allowed in response element: city..',
            'Null value not allowed in response element: lid (city)',
        ] as $message) {
            $this->assertFalse(OptionalSoapResponse::Addresses->canSkip(new \SoapFault('Server', $message), $logger));
        }
    }
}
