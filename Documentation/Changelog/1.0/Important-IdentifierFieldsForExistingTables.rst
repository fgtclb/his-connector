..  include:: /Includes.rst.txt

..  _important-identifier-fields-for-existing-tables:

=====================================================
Important: HIS identifier fields require existing TCA
=====================================================

Description
===========

The connector adds the default identifier field only to tables that
already have a TCA :php:`ctrl` section. A mapping for an extension that
is not installed, such as the bundled :file:`tt_address.yaml` example,
no longer creates an incomplete TCA entry.

The identifier field is added before the TCA overrides are loaded. A table
that is only defined in :file:`Configuration/TCA/Overrides/` does not get the
field. Define such a table in :file:`Configuration/TCA/<table>.php`, or
configure an :yaml:`identifierField` for its mapping.

Impact
======

A mapping for a table without TCA no longer creates a database table.
Installations that already got such a table, for example :sql:`tt_address`
with only the columns :sql:`uid`, :sql:`pid` and
:sql:`hisconnector_identifier`, see it proposed for removal by the database
analyzer. Check that the table holds no data you still need before you
apply the removal.
