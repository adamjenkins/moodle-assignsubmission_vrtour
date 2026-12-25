# Changes

## [Unreleased]

Version 2026122500, with a database change: `assignsubmission_vrtour.lostfiles`.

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

## 0.2.4 (2026-12-24) — BETA

Fixes from the Moodle Marketplace code review and a security audit. Requires Moodle 5.3 and VR room (`mod_vrroom`) 0.2.6
(2026120500) or later, as 0.2.3 did.

- **Code review from the Moodle Marketplace:** the tour editor's page script is now a JavaScript module of its own instead
  of inline script, the HTML that was put together in PHP is in templates, and `styles.css` has the standard licence
  header. These changes look and work the same. Thanks to Volodymyr Dovhan (volodymyrdovhan) for the review (#1).
- **Time limit:** in an assignment with a time limit, a student could open the tour editor by its address and save without
  pressing "Begin assignment", so the clock never started. The editor and the uploads now refuse until the attempt has
  begun.
- **Security:** saves, restores and every read of a stored tour now keep only the settings a tour can hold; anything else
  is left out. A tour changed by hand could make the viewer load a photo's background sound from another site; such a
  sound is no longer stored or played. Found in our own audit.
- **Privacy:** the README says that photos can hold the place where they were taken, and which Moodle setting removes it;
  the privacy information names every stored field.

### Known gaps

- VR headsets have not been tested with this plugin.
- Real recorded voice audio in a tour has not been tested.
- Firefox has not been tested; Chromium has.
