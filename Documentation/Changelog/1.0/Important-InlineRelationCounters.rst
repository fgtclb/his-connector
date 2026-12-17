..  include:: /Includes.rst.txt

..  _important-inline-relation-counters:

======================================================
Important: Consistent counters of 1:n inline relations
======================================================

Description
===========

Previously, only the records returned by HIS were passed to the TYPO3
DataHandler for a 1:n inline relation of an existing record, for example
the functions of a person. If HIS returned fewer records than were linked
before, the relation counter of the parent was set to the number of
returned records, while the other records still pointed to the parent.

Now all records linked to the parent are kept in the relation, and the
counter matches the linked records that are not deleted, including
disabled records. The records returned by HIS come first in the order of
the response, followed by the other linked records in their existing order.

Impact
======

The records of a 1:n inline relation that HIS no longer returns for a
parent are handled per parent record and field according to the
:yaml:`syncStrategy`. For example, if HIS returns one of three existing
functions of a person:

*   ``keepDeleted`` keeps all three functions linked, the counter stays at
    three.
*   ``disableDeleted`` disables the two missing functions, if the table
    supports disabling records. The counter stays at three.
*   ``removeDeleted`` removes the two missing functions, the counter
    becomes one.

An empty list is handled the same way. Records without a HIS identifier,
for example records created in the backend, and records protected by the
:yaml:`skipField` of their mapping stay linked.

If ``removeDeleted`` or ``disableDeleted`` removes or disables a record,
which HIS no longer returns, its imported records of 1:n inline relations
are removed or disabled as well, recursively. Records without a HIS
identifier, records protected by the :yaml:`skipField` and records of
tables without a mapping in the configuration are kept. Disabled records
remain linked and counted.

A record protected by the :yaml:`skipField` of any mapping of its table is
kept by the sync strategy, and so are its inline records. Previously, the
cleanup of the storage folder ignored the :yaml:`skipField`. As for the
import, a skip field containing ``NULL`` does not protect a record.

A table can be synced on its own and be the table of a 1:n inline relation
at the same time, for example for hierarchies. Records linked to an
existing parent of a mapped table are then handled through their parent
as described above, and not as records of the storage folder. A record
that HIS returns on its own is kept, even if it is still linked to a parent
which no longer returns it, or which is removed. Records of a removed
parent are handled as records of the storage folder again.

The ``disableDeleted`` and ``removeDeleted`` sync strategies are skipped for
the whole run if the run does not cover all data of the source, as records
missing from such a run may still exist in HIS. This applies to runs
limited by ``--offset`` or ``--limit``, runs in which some records failed,
and runs in which HIS failed to send related records. The sync command
prints a message and a warning is logged in this case. Previously, a run
limited by ``--offset`` or ``--limit`` applied the strategy to all records
outside of the processed range.

Records that have been disabled by ``disableDeleted`` are not enabled again
if HIS returns them again.
