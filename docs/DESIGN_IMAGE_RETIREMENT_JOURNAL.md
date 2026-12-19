# Design Image retirement journal

`m47_design_image_retirement_journal_v1` is additive. Admin Setup applies it
after m46 and the signed database contract lists it at revision 26. The
migration verifies the table shape and accepts a retry after an interrupted
empty table creation. It refuses to adopt an unregistered table containing
records. Rollback checks the table shape and removes only an empty journal.
Operators must preserve any recorded recovery evidence.

The migration prepares the schema. Retirement and restoration mutations are
still confined to the internal implementation and disposable qualifications.

## Original candidate design

The journal stores one immutable observation per asset ID and numbered retirement cycle using an ordinary InnoDB table and canonical bounded JSON. The original filename, MIME, byte size, public approval and SHA-256 are recorded under the active row lock. The owning transaction controls commit and rollback. A duplicate insert refuses rather than overwriting evidence. There is deliberately no foreign key from the journal to the active asset, so removing an active row preserves its recovery evidence.

The journal is **not** a deletion ticket, proof that no references exist, or a complete state machine. A future mutator must own a fresh transaction, lock the asset before its first consistent read, require a complete zero-reference scan, recheck the exact bytes, and coordinate state transitions with the journal and the existing private file/backup authority. A committed observation does not prevent subsequent references today. Do not add any live caller until this is resolved.

Keep original bytes under storage/design-assets until an explicit, qualified disposition design exists. The disposable encrypted backup round trip covers journal records and retained bytes. Installed upgrade, interruption, operator recovery and exact staging packaging still require qualification before enabling retirement. Permanent deletion, production hosting and all ten commercial gates remain open.

## Candidate logical retirement and recovery inspection

The internal retirement path combines a fresh locked zero-reference scan, journal INSERT, current-read legacy-hero guard and active-row DELETE in one InnoDB transaction. Original bytes stay at their existing private filename. An interrupted uncommitted transaction rolls back both SQL changes. A completed transaction leaves the record and original bytes available for recovery inspection, even after the active row is absent. The record includes the original asset creation timestamp.

The disposable recovery suite terminates real PHP child processes immediately
before and after the retirement and restoration commits. It waits for the
database to release the asset lock, checks the committed state on a separate
connection, then exports and restores the retained bytes and numbered cycle
records. This exercises PHP process loss. Actual host and database power-loss
qualification remains separate.

Recovery inspection reports missing record, matching active observation, retired bytes retained, identity conflict, or unverified bytes. Malformed persisted records fail inspection. Retained retired images continue to occupy their original private storage. Retirement and restoration commands require independent reference authority, migration and recovery qualification before they can be exposed in the studio.

## Candidate restoration

Site managers can open **Image recovery** in the live Design Studio workspace
after applying the journal migration in Admin Setup. Browse image numbers and
select a record to verify the latest cycle against the retained private bytes.
Use owner-only directories for `storage/` and `storage/design-assets/` (0700)
and owner-only files (0600), as required by private Design Image custody.
If the display reports a conflict or unverified bytes, preserve the journal and
its retained files for investigation. The screen provides custody status and
does not serve images or change retirement, restoration or approval state.

Restore owns an idle-connection transaction, locks the original asset identity before the journal, refuses any existing active ID or filename, verifies the retained digest, inserts the original identity/filename/MIME/size/creation timestamp with public_ok=0, and requires a complete zero-reference scan before committing. A second digest check follows the scan. This refuses corrupted or dangling retained references rather than reactivating them. The original approval remains historical evidence; restoring does not republish or automatically approve public use. The immutable journal stays intact, and the recovery inspector can identify an active row matching the private version of the recorded metadata. Repeated restore refuses existing identity, and each subsequent retirement requires the preceding cycle to have been closed. No filesystem operation or production caller is introduced. The existing backup namespace still holds the original bytes. Installed fixture coverage is not a substitute for real restore drills, full migration integration, host qualification or external commercial acceptance.

## Repeated retirement and restoration cycles

The journal uses (asset_id, cycle) as its primary key, with nullable restored_at. Retirement appends the next sequential record only after the latest cycle is closed, no earlier unresolved cycle exists, and original identity, timestamp, MIME, length and digest match prior evidence (public approval may differ). Restore requires the exact expected cycle, checks that it is the only unresolved cycle, and closes it in the same transaction as inserting the private asset. An older or closed cycle cannot be replayed. A missing active row after a closed cycle is an identity conflict. No historical record JSON is overwritten. Earlier candidate table shapes fail schema verification rather than being silently altered. Full installation and upgrade, authority review and independent recovery verification remain prerequisites to a live caller.
