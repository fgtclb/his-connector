..  include:: /Includes.rst.txt

..  _important-soap-client-factory-in-tests:

==================================================
Important: SOAP client factory in functional tests
==================================================

Description
===========

In the ``Testing`` application context, the connector aliased
:php:`FGTCLB\\HisClientFacade\\Soap\\SoapClientFactoryInterface` to a
mock factory from its own test fixtures. The :file:`Tests/` folder is not
part of the distribution archive, so functional tests of projects failed
with a missing class error as soon as they reached a SOAP service.

The connector now always uses
:php:`FGTCLB\\HisClientFacade\\Soap\\SoapClientFactory`. Its own
functional tests register the mock through a test extension.

Impact
======

Functional tests of projects that reach a SOAP service now use the real
SOAP client, which requests the WSDL from the configured endpoint. To keep
these tests offline, register a test implementation of
:php:`FGTCLB\\HisClientFacade\\Soap\\SoapClientFactoryInterface` in a
test extension loaded by the test case, for example:

..  code-block:: yaml
    :caption: EXT:my_tests/Configuration/Services.yaml

    services:
      MyVendor\MyTests\Soap\OfflineSoapClientFactory: ~

      FGTCLB\HisClientFacade\Soap\SoapClientFactoryInterface:
        alias: MyVendor\MyTests\Soap\OfflineSoapClientFactory

The test extension has to depend on ``fgtclb/his-connector``
(:file:`composer.json`) and on ``his_connector`` (:file:`ext_emconf.php`).
Otherwise its service configuration can be loaded first, and the alias of
the connector overrides the one of the test extension.
