# Changes

## Unreleased

- **Code review from the Moodle Marketplace:** the tour editor's page script is now a JavaScript module of its own instead
  of inline script, the HTML that was put together in PHP is in templates, and `styles.css` has the standard licence
  header. These changes look and work the same. Thanks to Volodymyr Dovhan (volodymyrdovhan) for the review (#1).
- **Time limit:** in an assignment with a time limit, a student could open the tour editor by its address and save without
  pressing "Begin assignment", so the clock never started. The editor and the uploads now refuse until the attempt has
  begun.
- **Security: only what a tour can hold.** A student who sent the editor's save by hand could store settings that a tour
  never uses but VR room's viewer knows, and VR room 0.2.9 would have run a script named there for whoever opened the
  tour. Saves and restores now keep only a tour's own settings, and tours stored earlier are cleaned whenever they are
  read. A tour plays sound only from its own files.
- **Privacy:** the README says that photos can hold the place where they were taken, and which Moodle setting removes it;
  the privacy information names every stored field.

## 0.2.3 (2026-12-11) — BETA

Fixes from a security audit, a release preflight and a walkthrough as every role. Requires Moodle 5.3 and VR room
(`mod_vrroom`) 0.2.6 (2026120500) or later, as 0.2.2 did.

- **Security: separate groups.** A non-editing teacher in separate groups could open another group's tour in the viewer,
  load it into the editor or fetch its photos by typing the link, though the Submissions page hides it. The viewer,
  the editor's load and the tour's files now apply the Submissions page's rule: only the groups the user is in, unless
  they can access all groups. Students always see their own tour.
- **Security: disabled plugin.** With "Virtual tour" disabled under Manage assignment submission plugins, the editor,
  its save, the viewer and the tour's files still worked in assignments that had it on. They now refuse.
- **Download submissions** kept only one of two uploads with the same name (for example the same practice photo added
  twice). Each upload is now named `<upload number>-<file name>`, the number `tour.json` uses.
- **Editor:** the "This photo" panel shows the photo again instead of a grey placeholder.
- **A handed-in tour** no longer says "Ready to hand in": it says it was handed in with what the assignment asks for
  (or how many points of interest it has of those asked for).
- **Viewer:** the photo captions no longer make Moodle warn about too much data on tours of ten or so photos (seen with
  developer debugging on).
- **Layout:** the start card's text is no longer cut off at the bottom, on desktop and on phones; in the submission
  form's checklist the ticked item lines up with the open one.
- **Tests:** each of the viewer, the editor's load and the tour's files is tested for another group's tour, another
  course's submission id and the plugin disabled site-wide.

### Known gaps

- VR headsets have not been tested with this plugin.
- Real recorded voice audio in a tour has not been tested.
- Firefox has not been tested; Chromium has.
