# Changes

## 0.2.2 (2026-12-06) — BETA

- **Moodle 5.3 only.** Moodle 5.2 is no longer supported (requires 5.3.0, 2026100500).
- **Requires VR room (`mod_vrroom`) 0.2.6 (2026120500) or later.**
- **Hand in from the editor.** Once a tour has everything the assignment asks for, the editor's tip offers "Hand in my
  tour". It saves the tour, then opens Moodle's own "Submit assignment" confirmation (or the submission form when the
  assignment has no drafts). It is not shown when another submission type is on, when the submission is locked or
  closed, or when it has been handed in already.
- **Reachable photos.** The editor's progress line shows how many photos a visitor can reach by links from the first
  one ("Photos 3 of 4 reachable from the start"). It is information only, never a condition to hand in.
- **No size or point cap.** A tour has no size limit and no limit on the points of interest of one photo. The teacher's
  limits (1-20 photos, the points of interest required) still apply, and a submission keeps at most 200 uploads.
- **Fixes.**
  - The reasons given when a tour or an upload is refused are now translatable strings.
  - The editor's tips are cleaned before they reach the page, so a customised tip string cannot add markup.
  - Phones: "Hand in my tour" goes under the tip's text, full width.
  - The start card no longer shows faint outlines of the editor under it at high zoom.
- **Practice photos:** `thirdpartylibs.xml` now declares the bundled CC0 practice photos (Poly Haven).

### Known gaps

- VR headsets have not been tested with this plugin.
- Real recorded voice audio in a tour has not been tested.
- Firefox has not been tested; Chromium has.
