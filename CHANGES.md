# Changes

## 0.2.5 (2026-12-26) — BETA

Version 2026122600, with a database change: `assignsubmission_vrtour.lostfiles`.

### Fixed

- A course restored from a backup made without "Include files" showed tours without their photos and said nothing. Teachers
  now read on the assignment's page how many tours lost files and what helps, and by each tour which files; students read
  which files of their tour are not here yet, and the editor does not send them to hand it in. What was written in the tour
  can still be read. When a backup with files is restored on the same site, the lost files are put back in the tours that
  miss them.
- A new upload no longer takes the number of a file that is missing. A restored tour that names a very large number leaves its
  student able to upload.
- A lost file that cannot be stored stops neither the restore nor the tours of others: it stays noted as lost.
- A backup made without "Include files" says in its log which assignment's tour files it leaves out, and a restore which
  assignment came without them.

### Known gaps

- VR headsets have not been tested with this plugin.
- Real recorded voice audio in a tour has not been tested.
- Firefox has not been tested; Chromium has.

Requires Moodle 5.3 and VR room (`mod_vrroom`) 0.2.6 (2026120500) or later, as 0.2.4 did.
