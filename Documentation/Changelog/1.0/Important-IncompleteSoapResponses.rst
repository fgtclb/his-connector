..  include:: /Includes.rst.txt

..  _important-incomplete-soap-responses:

===========================================================
Important: Person imports tolerate incomplete HIS responses
===========================================================

Description
===========

For some records, HIS cannot send a null value in an element that the WSDL
declares as required. It then answers with a SOAP fault such as
``Null value not allowed in response element: uniquename`` instead of the
data. Previously, such a fault aborted the import of the person, and for
the shared academic degree catalogue the import of every person with a
degree in that language.

The import now continues for these known cases:

*   :php:`readAllAcademicDegrees`: ``uniquename``
*   :php:`readAddresses202506`: ``street``, ``city`` or ``phoneNumber``
*   :php:`readAffiliation`: ``eaddress`` or ``addresstagId``
*   :php:`getOrgunitLid`: ``lid``

Each skipped response is logged as a warning with the operation and the
field only. The fault message is not logged, as it may contain personal
data. Other SOAP faults are still reported as errors.

Impact
======

Fields that are mapped from unavailable data are not written, so existing
values are retained, even if a :yaml:`fallbackValue` or
:yaml:`valueMappingDefault` is configured. This applies to the academic
degree of a person, all contact details of a person, and the parent of an
organisational unit. A valid response without data still applies the
configured fallback.

Relations to existing records of affiliations that HIS failed to send are
retained, the other affiliations are imported. As the order of the
affiliations is unknown in this case, :php:`first()` and :php:`last()` of the
affiliations of a person throw an exception, so that fields mapped from
them are retained as well, instead of being filled from another affiliation.

If a relation field of an import run is left out, the related records are
missing from the import. The ``disableDeleted`` and ``removeDeleted`` sync
strategies are then skipped for the whole run, as these records still exist
in HIS, and a warning is logged. As long as HIS fails to send the data of a
record, for example because of a missing street in an address, the sync
strategy is skipped on each run. Left out fields that are not relations do
not affect the sync strategy.

Unavailable data is detected in :yaml:`sourceField` property paths, and in
the affiliations of a person. In a :yaml:`sourceExpression`, only direct
access to the property of a variable is detected, such as
:yaml:`orgUnit.parent`.
