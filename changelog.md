# Changelog

All notable changes to this plugin are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [0.2.5] - 2026-12-26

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

## [0.2.4] - 2026-12-24

From the Moodle Marketplace code review (#1) and a security audit. Dependencies unchanged (`mod_vrroom` 2026120500 /
`^0.2.6`, `vrroomruntime_builtin` 2026101100).

### Changed

- The editor page's script (next-step tip, "Hand in my tour", start card) is an AMD module, `assignsubmission_vrtour/editor_page`,
  instead of `js_amd_inline()`; it copies the tips' cleaned nodes from the page and parses no HTML. The HTML that
  `locallib.php` and the upload form put together is in Mustache templates. Thanks to Volodymyr Dovhan (volodymyrdovhan)
  for the review (#1).
- `styles.css` has the standard licence header.

### Fixed

- Time limit: in an assignment with a time limit, a student could open the tour editor by its address and save without
  pressing "Begin assignment", so the clock never started. The editor, its load and save and the uploads now refuse until
  the attempt has begun.
- A stored point title that is a list no longer gives a PHP warning in the outline.
- Privacy metadata names the `revision` column.

### Security

- Saves, restores and every read of a stored tour (the viewer, the editor, the outline, the downloads) keep only the
  settings a tour can hold, listed with their types in `tour_keys`; anything else is left out. Found in our own audit.
- A photo's background sound from another site (`environment.ambient`) is no longer stored: with VR room 0.2.9 it is
  left out when the tour is saved, with an older VR room the save is refused. It is also left out of tours already stored;
  the viewer loaded it before.

### Documentation

- README: photos can hold the place where they were taken, and the Moodle setting that removes it.
- `@copyright` and `@license` in every template; the reason beside each `PARAM_RAW`.

## [0.2.3] - 2026-12-11

From the 2026-12-11 Marketplace round's audit and walkthrough; no reported issues. Dependencies unchanged
(`mod_vrroom` 2026120500 / `^0.2.6`, `vrroomruntime_builtin` 2026101100).

### Security

- Separate groups: `tour_manager::can_view()` adds the grading page's group rule (no `moodle/site:accessallgroups`:
  only the user's groups; their own tour always). The viewer page, `editor_load` and `assignsubmission_vrtour_pluginfile()`
  all use it; pluginfile no longer has its own copy of the checks.
- A plugin disabled site-wide: `tour_manager::get_plugin()` also requires `is_visible()`, so `editor_load`,
  `editor_save`, the upload form, the viewer and pluginfile refuse (`errornotenabled`).

### Fixed

- `get_files()` names each upload `<upload number>-<file name>` in both export modes: core keeps only each name's last
  part (`mod/assign/classes/downloader.php`), so two uploads of the same name overwrote each other.
- Photo assets carry `previewurl` (the phone copy), which mod_vrroom 0.2.6's editor shows in "This photo".
- A handed-in submission's readiness line uses `checkhandedin` / `checkhandedinshort` (new strings).
- The viewer's captions travel as JSON in a `<script type="application/json">` element, not as `js_call_amd()`
  arguments (core's 1024-character developer warning); `amd/build` rebuilt.
- CSS: while the editor is empty its wrap is a one-cell grid and the start card is `position: relative`, so the page
  grows to the card; `.assignsubmission_vrtour-checklist .icon` has no extra margin.

### Added

- `tests/access_test.php`: separate groups, another course's ids and the site-wide switch, by each of the viewer,
  `editor_load` and pluginfile; tests for the download names, the captions, the handed-in wording and `previewurl`.

## [0.2.2] - 2026-12-06

### Added

- "Hand in my tour" in the editor's tip row once the tour is ready (`assign_submission_vrtour::leave_target()`,
  `can_hand_in_from_editor()`, `tour_manager::HANDIN_COOKIE`). It leaves through the editor's own exit, which saves
  first, then goes to core's `view.php?action=submit` confirmation (drafts on) or the submission form (drafts off).
  Not offered when another submission plugin is enabled, the submission is locked or closed, or it is submitted.
  The amber next-step ring marks it. Strings `handintour`, `tipreadyhandin`.
- The editor's requirements gain a `reachable` item ("Photos N of M reachable from the start"), counted live by
  mod_vrroom's editor. Shown only, never a condition to hand in.
- `thirdpartylibs.xml` for the CC0 practice photos (`practice/`, `pix/practice/`).

### Changed

- Moodle 5.3 only: `requires` 2026100500, `supported` [503, 503]; `composer.json` `moodle/moodle` `>=5.3 <5.4`.
- Requires `mod_vrroom` 2026120500 (0.2.6); `composer.json` requires `adamjenkins/moodle-mod_vrroom` `^0.2.6`.
- No cap on a tour's size or on the points of interest of one photo (owner, 2026-12-05). The 2 MB document check in
  `tour_manager::save()` and `restorable_scenes()` is removed. The editor is told `maxinteractables` 0 (no limit),
  and the plugin no longer reads mod_vrroom's deprecated `MAX_DOCUMENT_BYTES` and `MAX_INTERACTABLES`. String
  `errortoolarge` removed. Kept: `MAX_UPLOADS` 200 and the teacher's 1-20 photos.
- README: the grader's outline comes after the tour; VR headsets are not yet tested (README and `.camp/listing.yml`).

### Fixed

- The reasons given with `errorinvalid` for a malformed request are lang strings (`invaliddocument`, `invalidkind`,
  `invalidpractice`, `invalidscenes`) instead of English fragments.
- The editor's next-step tips are cleaned with `clean_text()` and reach the inline script as JSON with
  `JSON_HEX_TAG`, `JSON_HEX_AMP`, `JSON_HEX_APOS` and `JSON_HEX_QUOT`.
- The start card hides the editor it covers: at 1.5x zoom the editor's button and panel edges showed through.
- Phones: "Hand in my tour" wraps under the tip's text at full width instead of squeezing it.

### Tests

- New: `editor_services_test::test_refusal_reasons_are_translated`, `test_no_size_or_point_cap`;
  `asset_upload_test::test_unknown_kind_reason_is_translated`; `locallib_test::test_editor_tips_are_cleaned`,
  `test_hand_in_from_the_editor`; `tour_manager_test::test_restorable_scenes_has_no_size_or_point_cap`.
  `test_load_and_save_own_tour` asserts the reachable item. The `toolarge` case of
  `test_restorable_scenes_refuses_a_bad_tour` is removed along with the cap.
- Each bug fix's test was run once against 0.2.1 and failed on the bug itself, then passed. On Moodle 5.3.2 the
  suite gives OK (55 tests, 288 assertions) and Behat `@assignsubmission_vrtour` passes 1 scenario, 28 steps.

### Known gaps

- VR headsets, real recorded voice audio in a tour, and Firefox are untested.
- No issues or pull requests were reported on GitHub for this release.

## [0.2.1] - 2026-12-01

### Changed

- Maturity: beta (`$plugin->maturity = MATURITY_BETA`, was `MATURITY_ALPHA`); `.camp/listing.yml` says BETA. No code
  change since 0.2.0.

## [0.2.0] - 2026-11-27

### Added

- Start card for an empty tour (`templates/start_card.mustache`, `templates/nocamera.mustache`,
  `templates/illustration.mustache`) with three bundled CC0 practice photos (`practice/`, thumbnails in
  `pix/practice/`, credits in `practice/README.md`); the `practice` page action
  (`tour_manager::add_practice_room()`, sesskey, `require_editable_submission()`).
- Submission form card with a checklist (`templates/form_card.mustache`, `templates/checklist.mustache`).
- Grader outline with a verdict, thumbnails and unreachable photos (`tour_manager::outline()`,
  `templates/outline.mustache`), folded for the student.
- Viewer stage with a photo caption and a loading panel (`templates/stage.mustache`, `amd/src/viewer.js`);
  the caption follows VR room's `vrroom:scenechange` event and polls only on a VR room without it.
- The editor's next-step tip, its cue ring on the named button, the editor's photo-only mode, empty state,
  requirements, exit and tour labels (`tour_manager::EDITOR_LABELS`, `label_*` strings).
- `variants.mobile` for each photo in the editor's asset list (the photo itself when it is no wider than
  `panorama::mobile_width()`), so VR room's photo panel shows a picture.
- New strings (141 in `lang/en`) and tests: `locallib_test` (captions, outline, templates),
  `tour_manager_test`, `editor_services_test` (drafts, practice photos, small copies).

### Changed

- Requires `mod_vrroom` 2026112700 (0.2.0); `composer.json` requires `adamjenkins/moodle-mod_vrroom` `^0.2`.
- An editor save with a photo makes a new or reopened submission a draft (assignments with drafts),
  as the submission form's save does (`tour_manager::starts_draft()`, `record_draft()`).
- The editor's Done and "Back to my submission" lead to the assignment page with a note (`done` action).
- The full-page viewer puts the tour first, with a back button; the outline follows it.
- Setting labels and help reworded; styles use the MAVR shared chrome values.

### Fixed

- Adding a practice photo to a submitted tour (no drafts) now records the change on the submission
  (time, event) as an editor save does (`tour_manager::store_change()`).
- The outline's point text no longer turns bold words into capitals (it used `html_to_text()`).
- Preview is offered only once the tour has a photo.

## [0.1.3] - 2026-11-15

### Added

- `composer.json` (package `adamjenkins/moodle-assignsubmission_vrtour`, type `moodle-assignsubmission`, requiring `moodle/moodle` `>=5.2 <5.4` and `moodle/composer-installer` `^1.0`, plus `adamjenkins/moodle-mod_vrroom` `^0.1`) for installing from Packagist.

## [0.1.2] - 2026-11-10

### Added

- Admin icon `pix/icon.svg`, shown on `/admin/plugins.php`.
- `tour_manager::existing_editable_submission()`: the user's submission when there is one (after the
  `can_edit_submission()` check), never created.
- `tour_manager::lock()`: the per-submission lock (`tour_<submissionid>`, `LOCK_TIMEOUT`,
  `errorconflict`), now shared by the editor save and the upload.
- `tour_manager::restorable_scenes()`: checks a backup's `scenesjson` against the stored-tour rules
  that need no assignment settings or files (`editor_manager::MAX_DOCUMENT_BYTES`, `MAX_PHOTOS`,
  `scene_validator::validate_set()`, panorama rooms without zones or props, allowed object kinds,
  `scene_validator::MEDIA_TYPES`, `editor_manager::TEXT_FORMATS`).
- `assign_submission_vrtour::log_change()` (split out of `save()`): triggers `submission_created` or
  `submission_updated`.
- New and extended tests in `tests/backup_restore_test.php`, `tests/external/editor_services_test.php`,
  `tests/form/asset_upload_test.php` and `tests/local/tour_manager_test.php`.

### Changed

- `tour_manager::load()` takes a nullable submission: with none it returns an empty tour, no assets,
  `submissionid` 0 and an empty `viewurl`.
- `assign_submission_vrtour::problem()` is public, for the editor save.

### Fixed

- In an assignment without drafts, the editor save (`tour_manager::save()`) of a submitted tour
  wrote only the plugin row, so a change after the due date or after grading was not flagged late
  or modified after grading, and a tour below the submit rules stayed submitted. It now applies
  `problem()` and refuses a failing tour, sets `assign_submission.timemodified` (also on the
  member's own row in a team submission, as `update_team_submission()` does) and triggers
  `submission_updated`/`submission_created` and `\mod_assign\event\assessable_submitted`.
- Opening the editor no longer creates an `assign_submission` row: the `editor_load` web service,
  the edit page (`view_page('edit')`) and the upload form's
  `check_access_for_dynamic_submission()` use `existing_editable_submission()`; only the save and
  `process_dynamic_submission()` create it. The edit page omits the Preview link while there is no
  submission.
- The upload form's count check against `MAX_UPLOADS`, `next_upload_number()` and the file creation
  now run under the per-submission lock, so concurrent uploads can neither share a `/N/` folder nor
  both pass the limit.
- Restore (`restore_assignsubmission_vrtour_subplugin`) no longer trusts the backup: a
  `scenesjson` that fails `restorable_scenes()` is restored as an empty tour, and `numphotos` and
  `numpoints` are recomputed with `tour_manager::counts()` instead of taken from the file.

## [0.1.1] - 2026-10-11

### Added

- Camp listing screenshots with captions (`.camp/screenshots/`, `screenshots:` in `.camp/listing.yml`).
- `.gitattributes` with export-ignore rules (`.github`, `.gitattributes`, `.gitignore`, `.camp`,
  `tests`, `node_modules`), which camp's release workflow requires; v0.1.0 failed to publish to
  camp without it.

### Changed

- `$plugin->version` 2026101101, `$plugin->release` 0.1.1. No code changes.

## [0.1.0] - 2026-10-11

ALPHA. First release, Moodle 5.2 and 5.3.

### Added

- camp registry listing (`.camp/listing.yml`) and release workflow
  (`.github/workflows/camp-release.yml`).
- Submission plugin `assignsubmission_vrtour` (`$plugin->version` 2026101100): table
  `assignsubmission_vrtour` (rooms as JSON, revision, photo and point counts) and file area `tour`
  (item id = submission id, folder `/N/` per upload, `/N/variants/` for the smaller copies).
- The tour editor (`view_page('edit')`) runs `mod_vrroom/editor_app` with this plugin's backend:
  web services `assignsubmission_vrtour_editor_load` and `assignsubmission_vrtour_editor_save`, and
  the upload form `assignsubmission_vrtour\form\asset_upload`. Saves accept photo rooms only, the
  student's own files only and the object and media kinds the assignment allows.
- The viewer (`view()` and `view_page('view')`) runs `vrroomruntime_builtin/standalone` with the
  config from `mod_vrroom\local\launch\scene_formatter::standalone_config`.
- Assignment settings: most photos, fewest points of interest (checked before submitting), allowed
  media, largest media file. Site settings: enabled by default, largest media file.
- Privacy provider, backup and restore, `copy_submission`, `get_files` (with `tour.json`).
