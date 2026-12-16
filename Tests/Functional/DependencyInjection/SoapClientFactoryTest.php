<?php

declare(strict_types=1);

namespace FGTCLB\HisConnector\Tests\Functional\DependencyInjection;

use FGTCLB\HisClientFacade\Soap\SoapClientFactory;
use FGTCLB\HisClientFacade\Soap\SoapClientFactoryInterface;
use FGTCLB\HisConnector\Tests\Functional\AbstractHisConnectorTestCase;
use PHPUnit\Framework\Attributes\Test;

final class SoapClientFactoryTest extends AbstractHisConnectorTestCase
{
    protected bool $initializeDatabase = false;

    /**
     * Projects using the distribution archive must be able to resolve the factory without test fixtures.
     */
    #[Test]
    public function soapClientFactoryResolvesWithoutTestFixtures(): void
    {
        $this->assertInstanceOf(SoapClientFactory::class, $this->get(SoapClientFactoryInterface::class));
    }
}
