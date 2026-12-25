<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace assignsubmission_vrtour\local;

use mod_vrroom\local\editor\editor_manager;
use mod_vrroom\local\graph\graph_validator;
use mod_vrroom\local\launch\scene_formatter;
use mod_vrroom\local\panorama;
use mod_vrroom\local\scene\scene_validator;

/**
 * The virtual tour of a submission: storage, access, the editor's load and save, and the viewer config.
 *
 * A tour is a list of vrroom-scene/1 documents, each a 360° photo room. It is stored as JSON in the
 * assignsubmission_vrtour row of the submission. The files sit in component assignsubmission_vrtour,
 * area 'tour', item id = submission id, folder /N/ for the student's upload number N (variants of a
 * photo in /N/variants/). The scenes name a file as {area: 'assets', itemid: N, filepath: '/', filename},
 * the same shape the room editor uses for an activity's uploads, so the editor works unchanged.
 *
 * The save path follows mod_vrroom's editor_manager::save (decode, lock, revision, validate,
 * store, prune), with the rules of a tour added: every room a photo, only the allowed kinds of object,
 * and every file the student's own.
 *
 * @package    assignsubmission_vrtour
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class tour_manager {
    /** @var string Frankenstyle name. */
    public const COMPONENT = 'assignsubmission_vrtour';

    /** @var string The file area of the tours. */
    public const FILEAREA = 'tour';

    /** @var string The area scene file references name (mod_vrroom's editor uploads). */
    public const REF_AREA = 'assets';

    /** @var string The table. */
    public const TABLE = 'assignsubmission_vrtour';

    /** @var int Top of the teacher's "Most photos in a tour" setting (kept by the owner, 2026-12-05). */
    public const MAX_PHOTOS = 20;

    /** @var int Most points of interest a teacher may require. */
    public const MAX_MINPOINTS = 100;

    /**
     * @var int Most uploads (folders) one submission may hold; unused ones are deleted on save. A disk-safety bound,
     *      kept by the owner (2026-12-05), as uploads are stored before any save.
     */
    public const MAX_UPLOADS = 200;

    /** @var int The last upload number a folder can have (nine digits: upload_number()). */
    public const MAX_UPLOAD_NUMBER = 999999999;

    /** @var string Cookie set by the editor's "Hand in my tour" button for the done page (holds the cmid). */
    public const HANDIN_COOKIE = 'assignsubmission_vrtour_handin';

    /** @var string[] The VR room editor labels a tour words its own way (see editor_labels()). */
    public const EDITOR_LABELS = [
        'editorscenes', 'editoraddphotoscene', 'editormovesceneup', 'editormovescenedown', 'editordeletescene',
        'editorstartscene', 'editoraddhotspot', 'editoraddportal', 'editortargetscene', 'editoruploadtitle',
        'editorenvironment', 'editorenvironmentfile', 'editorrenamescene', 'editornorthoffset', 'editorsky',
    ];

    /** @var string[] The bundled practice photos (practice/<key>.jpg, thumbnails in pix/practice/). */
    public const PRACTICE_PHOTOS = ['museum', 'musichall', 'ballroom'];

    /** @var string The editor document's template name. */
    public const TEMPLATE = 'vrtour';

    /** @var array Setting => default. */
    public const DEFAULTS = [
        'maxphotos' => 10,
        'minpoints' => 3,
        'allowimage' => 1,
        'allowaudio' => 1,
        'allowvideo' => 1,
        'maxbytes' => 0,
    ];

    /** @var int Seconds a save waits for another save of the same tour. */
    private const LOCK_TIMEOUT = 10;

    /** @var int Flags of the stored and sent JSON. */
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * The assignment of a course module id.
     *
     * @param int $cmid Course module id (from the browser).
     * @return \assign
     */
    public static function get_assign(int $cmid): \assign {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'assign');
        $context = \context_module::instance($cm->id);
        return new \assign($context, $cm, $course);
    }

    /**
     * This plugin in an assignment, which must have it enabled, on a site where an admin has not disabled it.
     *
     * is_enabled() is the assignment's own switch; is_visible() is the site's (Manage assignment submission
     * plugins), which core's plugin pages do not check for us.
     *
     * @param \assign $assign The assignment.
     * @return \assign_submission_vrtour
     * @throws \moodle_exception errornotenabled
     */
    public static function get_plugin(\assign $assign): \assign_submission_vrtour {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/submission/vrtour/locallib.php');
        $plugin = $assign->get_submission_plugin_by_type('vrtour');
        if (!$plugin instanceof \assign_submission_vrtour || !$plugin->is_enabled() || !$plugin->is_visible()) {
            throw new \moodle_exception('errornotenabled', self::COMPONENT);
        }
        return $plugin;
    }

    /**
     * The assignment's tour settings, with defaults for the ones not saved.
     *
     * @param \assign_plugin $plugin This plugin in the assignment.
     * @return array ['maxphotos', 'minpoints', 'allowimage', 'allowaudio', 'allowvideo', 'maxbytes'] as ints
     *     (maxbytes 0 = the site's default).
     */
    public static function settings(\assign_plugin $plugin): array {
        $settings = [];
        foreach (self::DEFAULTS as $name => $default) {
            $value = $plugin->get_config($name);
            $settings[$name] = ($value === false || $value === null || $value === '') ? $default : (int)$value;
        }
        $settings['maxphotos'] = max(1, min(self::MAX_PHOTOS, $settings['maxphotos']));
        $settings['minpoints'] = max(0, min(self::MAX_MINPOINTS, $settings['minpoints']));
        return $settings;
    }

    /**
     * The largest point media file in bytes: the assignment's setting (or the site's), within the
     * site and course upload limits.
     *
     * @param \assign $assign The assignment.
     * @param array $settings From settings().
     * @return int
     */
    public static function max_bytes(\assign $assign, array $settings): int {
        global $CFG;
        $own = (int)$settings['maxbytes'];
        if ($own <= 0) {
            $own = (int)get_config(self::COMPONENT, 'maxbytes');
        }
        return (int)get_max_upload_file_size($CFG->maxbytes, (int)$assign->get_course()->maxbytes, $own);
    }

    /**
     * The object kinds a student may add, from the settings.
     *
     * @param array $settings From settings().
     * @return string[] Interactable kinds.
     */
    public static function allowed_kinds(array $settings): array {
        $kinds = ['hotspot', 'portal'];
        if (!empty($settings['allowimage'])) {
            $kinds[] = 'image';
        }
        $kinds[] = 'text';
        if (!empty($settings['allowaudio']) || !empty($settings['allowvideo'])) {
            $kinds[] = 'media';
        }
        return $kinds;
    }

    /**
     * The object kinds the editor's Add menu offers, from the settings.
     *
     * Like allowed_kinds(), but audio and video objects are named by their media type, so that the
     * editor offers only the allowed one (mod_vrroom/editor_app reads 'media' as both).
     *
     * @param array $settings From settings().
     * @return string[]
     */
    public static function editor_kinds(array $settings): array {
        $kinds = array_values(array_diff(self::allowed_kinds($settings), ['media']));
        foreach (['audio', 'video'] as $media) {
            if (!empty($settings['allow' . $media])) {
                $kinds[] = $media;
            }
        }
        return $kinds;
    }

    /**
     * The upload kinds the form takes, from the settings.
     *
     * @param array $settings From settings().
     * @return string[] panorama, image, audio, video.
     */
    public static function allowed_uploads(array $settings): array {
        $kinds = ['panorama'];
        foreach (['image', 'audio', 'video'] as $kind) {
            if (!empty($settings['allow' . $kind])) {
                $kinds[] = $kind;
            }
        }
        return $kinds;
    }

    /**
     * A user's own submission (or their group's, when the assignment takes group submissions).
     *
     * @param \assign $assign The assignment.
     * @param int $userid The user.
     * @param bool $create Whether to create it when there is none.
     * @return \stdClass|null The assign_submission row.
     */
    public static function own_submission(\assign $assign, int $userid, bool $create): ?\stdClass {
        if ($assign->get_instance()->teamsubmission) {
            $submission = $assign->get_group_submission($userid, 0, $create);
        } else {
            $submission = $assign->get_user_submission($userid, $create);
        }
        return $submission ?: null;
    }

    /**
     * The current user's submission, which they must be allowed to edit, created when there is none.
     *
     * Only the writes (the editor's save and the upload) call this: the load and the editor page use
     * existing_editable_submission(), so that opening the editor does not create a submission.
     *
     * @param \assign $assign The assignment.
     * @return \stdClass The assign_submission row (created when there was none).
     * @throws \moodle_exception errornoedit
     */
    public static function require_editable_submission(\assign $assign): \stdClass {
        global $USER;
        self::require_can_edit($assign);
        $submission = self::own_submission($assign, (int)$USER->id, true);
        if (!$submission) {
            throw new \moodle_exception('errornoedit', self::COMPONENT);
        }
        return $submission;
    }

    /**
     * The current user's submission when there is one, which they must be allowed to edit. Never creates it.
     *
     * @param \assign $assign The assignment.
     * @return \stdClass|null The assign_submission row, or null when the user has none yet.
     * @throws \moodle_exception errornoedit
     */
    public static function existing_editable_submission(\assign $assign): ?\stdClass {
        global $USER;
        self::require_can_edit($assign);
        return self::own_submission($assign, (int)$USER->id, false);
    }

    /**
     * The current user must be allowed to edit their submission, and must have begun it when there is a time limit.
     *
     * Core's can_edit_submission() says nothing about the time limit. "Begin assignment" starts the clock, and core
     * offers it for a new submission only (mod/assign/locallib.php, view_edit_submission_page()): a tour saved before
     * that would become a draft and the clock would never start. A reopened attempt has no such button in core either,
     * so it is not refused.
     *
     * @param \assign $assign The assignment.
     * @throws \moodle_exception errornoedit, errornotbegun
     */
    private static function require_can_edit(\assign $assign): void {
        global $USER;
        if (!$assign->can_edit_submission($USER->id)) {
            throw new \moodle_exception('errornoedit', self::COMPONENT);
        }
        // The user's own time limit, when there is an override.
        $assign->update_effective_access($USER->id);
        if (!$assign->is_time_limit_enabled((int)$USER->id)) {
            return;
        }
        $submission = self::own_submission($assign, (int)$USER->id, false);
        if (!$submission || ($submission->status === ASSIGN_SUBMISSION_STATUS_NEW && empty($submission->timestarted))) {
            throw new \moodle_exception(
                'errornotbegun',
                self::COMPONENT,
                (new \moodle_url('/mod/assign/view.php', ['id' => $assign->get_course_module()->id]))->out(false),
                get_string('beginassignment', 'assign')
            );
        }
    }

    /**
     * Take the per-submission lock that the save and the upload hold while they change a tour.
     *
     * @param int $submissionid The submission.
     * @return \core\lock\lock The lock; the caller releases it.
     * @throws \moodle_exception errorconflict when another request holds it for too long
     */
    public static function lock(int $submissionid): \core\lock\lock {
        $lock = \core\lock\lock_config::get_lock_factory(self::COMPONENT)->get_lock(
            'tour_' . $submissionid,
            self::LOCK_TIMEOUT
        );
        if (!$lock) {
            throw new \moodle_exception('errorconflict', self::COMPONENT);
        }
        return $lock;
    }

    /**
     * A submission of the assignment that the current user may view (the checks of the file plugin's pluginfile).
     *
     * @param \assign $assign The assignment.
     * @param int $submissionid The submission id (from the browser).
     * @return \stdClass The assign_submission row.
     * @throws \moodle_exception errornoview
     */
    public static function require_viewable_submission(\assign $assign, int $submissionid): \stdClass {
        global $DB;
        $submission = $DB->get_record('assign_submission', ['id' => $submissionid]);
        if (!$submission || !self::can_view($assign, $submission)) {
            throw new \moodle_exception('errornoview', self::COMPONENT);
        }
        return $submission;
    }

    /**
     * Whether the current user may view a submission: one of this assignment, which core lets them see
     * (assignsubmission_file_pluginfile's checks), within the groups the grading page shows them.
     *
     * @param \assign $assign The assignment.
     * @param \stdClass $submission The assign_submission row.
     * @return bool
     */
    public static function can_view(\assign $assign, \stdClass $submission): bool {
        global $USER;
        if ((int)$assign->get_instance()->id !== (int)$submission->assignment) {
            return false;
        }
        if ($assign->get_instance()->teamsubmission) {
            if (!$assign->can_view_group_submission((int)$submission->groupid)) {
                return false;
            }
        } else if (!$assign->can_view_submission((int)$submission->userid)) {
            return false;
        }
        // Their own tour (or their group's), of any attempt.
        if (!$assign->get_instance()->teamsubmission && (int)$submission->userid === (int)$USER->id) {
            return true;
        }
        if ($assign->get_instance()->teamsubmission) {
            $own = self::own_submission($assign, (int)$USER->id, false);
            if ($own && (int)$own->groupid === (int)$submission->groupid) {
                return true;
            }
        }
        return self::in_allowed_groups($assign, $submission);
    }

    /**
     * Whether someone else's submission is in a group the current user may see, by the rule of the grading page:
     * in separate groups, without moodle/site:accessallgroups, only the groups they are in.
     *
     * @param \assign $assign The assignment.
     * @param \stdClass $submission The assign_submission row.
     * @return bool
     */
    private static function in_allowed_groups(\assign $assign, \stdClass $submission): bool {
        $cm = $assign->get_course_module();
        if (
            groups_get_activity_groupmode($cm) != SEPARATEGROUPS
                || has_capability('moodle/site:accessallgroups', $assign->get_context())
        ) {
            return true;
        }
        $allowed = array_keys(groups_get_activity_allowed_groups($cm));
        if ($assign->get_instance()->teamsubmission) {
            return in_array((int)$submission->groupid, array_map('intval', $allowed), true);
        }
        $theirs = array_keys(groups_get_all_groups((int)$cm->course, (int)$submission->userid, (int)$cm->groupingid, 'g.id'));
        return (bool)array_intersect($allowed, $theirs);
    }

    /**
     * The tour row of a submission.
     *
     * @param int $submissionid The submission id.
     * @return \stdClass|null
     */
    public static function get_row(int $submissionid): ?\stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['submission' => $submissionid]) ?: null;
    }

    /**
     * The stored rooms of a row as arrays, with only what a tour can hold (tour_keys): the one way a stored tour is read.
     *
     * @param \stdClass|null $row The tour row.
     * @return array[] Scene documents ([] when there is no tour).
     */
    public static function scenes(?\stdClass $row): array {
        if (!$row || (string)$row->scenesjson === '') {
            return [];
        }
        $scenes = json_decode((string)$row->scenesjson, true);
        return is_array($scenes) && array_is_list($scenes) ? tour_keys::clean($scenes) : [];
    }

    /**
     * The optimistic-lock revision of what is stored.
     *
     * @param \stdClass|null $row The tour row.
     * @return string 40 hex characters.
     */
    public static function revision(?\stdClass $row): string {
        return sha1($row ? (string)$row->scenesjson : '');
    }

    /**
     * Photos and points of interest of a tour. Every object except a link to another photo is a point of interest.
     *
     * @param array $scenes Scene documents.
     * @return array [number of photos, number of points]
     */
    public static function counts(array $scenes): array {
        $points = 0;
        foreach ($scenes as $scene) {
            foreach (is_array($scene['interactables'] ?? null) ? $scene['interactables'] : [] as $item) {
                if (is_array($item) && ($item['kind'] ?? null) !== 'portal') {
                    $points++;
                }
            }
        }
        return [count($scenes), $points];
    }

    /**
     * The rooms of a tour from a backup, when they keep to the rules a stored tour always keeps.
     *
     * A restore takes the stored JSON from the backup file, which may have been changed by hand. The
     * checks are the editor save's that do not need the assignment's settings or the files: the size,
     * the scene rules, every room a 360° photo without zones or props, only the kinds of object a tour
     * can hold, and known text formats. Keys a tour never holds are left out (tour_keys).
     *
     * @param string $json The scenesjson of the backup.
     * @return array|null The rooms ([] for a tour not started), or null when the JSON breaks a rule.
     */
    public static function restorable_scenes(string $json): ?array {
        if ($json === '') {
            return [];
        }
        try {
            $scenes = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return null;
        }
        if (!is_array($scenes) || !array_is_list($scenes) || count($scenes) > self::MAX_PHOTOS) {
            return null;
        }
        if (!$scenes) {
            return [];
        }
        if (scene_validator::validate_set($scenes)) {
            return null;
        }
        $kinds = self::allowed_kinds(['allowimage' => 1, 'allowaudio' => 1, 'allowvideo' => 1]);
        foreach ($scenes as $scene) {
            if (!scene_validator::is_panorama($scene['environment'] ?? null)) {
                return null;
            }
            if (!empty($scene['zones']) || !empty($scene['props'])) {
                return null;
            }
            foreach ($scene['interactables'] ?? [] as $item) {
                if (!is_array($item) || !in_array((string)($item['kind'] ?? ''), $kinds, true)) {
                    return null;
                }
                if ($item['kind'] === 'media' && !in_array($item['media'] ?? null, scene_validator::MEDIA_TYPES, true)) {
                    return null;
                }
                if (
                    isset($item['content']['textformat'])
                    && !in_array($item['content']['textformat'], editor_manager::TEXT_FORMATS, true)
                ) {
                    return null;
                }
            }
        }
        return tour_keys::clean($scenes);
    }

    /**
     * The JSON a tour's rooms are stored as.
     *
     * @param array $scenes The rooms.
     * @return string '' for a tour without rooms.
     */
    public static function encode(array $scenes): string {
        return $scenes ? json_encode(array_values($scenes), self::JSON_FLAGS) : '';
    }

    /**
     * Store a tour for a submission, creating the row when there is none.
     *
     * @param \assign $assign The assignment.
     * @param \stdClass $submission The assign_submission row.
     * @param array $scenes The rooms.
     * @return \stdClass The row as stored.
     */
    public static function store(\assign $assign, \stdClass $submission, array $scenes): \stdClass {
        global $DB;
        $json = self::encode($scenes);
        [$photos, $points] = self::counts($scenes);
        $row = self::get_row((int)$submission->id);
        $fields = [
            'scenesjson' => $json,
            'revision' => sha1($json),
            'numphotos' => $photos,
            'numpoints' => $points,
            'timemodified' => time(),
        ];
        if ($row) {
            foreach ($fields as $name => $value) {
                $row->$name = $value;
            }
            $DB->update_record(self::TABLE, $row);
            return $row;
        }
        $row = (object)(['assignment' => (int)$assign->get_instance()->id, 'submission' => (int)$submission->id] + $fields);
        $row->id = $DB->insert_record(self::TABLE, $row);
        return $row;
    }

    /**
     * Everything the room editor starts from, in mod_vrroom's editor shape.
     *
     * @param \assign $assign The assignment.
     * @param \stdClass|null $submission The assign_submission row, or null for a student who has none yet
     *     (an empty tour; the first upload or save creates the submission).
     * @param bool $readonly Whether the caller only views the tour (a grader).
     * @return array ['documentjson', 'assetsjson', 'presetsjson', 'questionsjson', 'infojson'] as JSON strings.
     */
    public static function load(\assign $assign, ?\stdClass $submission, bool $readonly): array {
        $plugin = self::get_plugin($assign);
        $settings = self::settings($plugin);
        $context = $assign->get_context();
        $submissionid = $submission ? (int)$submission->id : 0;
        $row = $submissionid ? self::get_row($submissionid) : null;

        $document = [
            'schema' => editor_manager::DOC_SCHEMA,
            'revision' => self::revision($row),
            'template' => self::TEMPLATE,
            'customised' => true,
            'hasattempts' => false,
            'scenes' => self::scenes($row),
            'graph' => (object)['schema' => graph_validator::SCHEMA, 'hidden' => [], 'objectives' => [], 'rules' => []],
            'bindings' => [],
        ];

        $cmid = (int)$assign->get_course_module()->id;
        $info = [
            'cmid' => $cmid,
            'courseid' => (int)$assign->get_course()->id,
            'contextid' => (int)$context->id,
            'submissionid' => $submissionid,
            'readonly' => $readonly,
            'viewurl' => $submissionid ? self::view_url($cmid, $submissionid)->out(false) : '',
            'maxscenes' => $settings['maxphotos'],
            // No cap on the points of interest of one photo (owner, 2026-12-05): 0 is "no limit" to the editor.
            'maxinteractables' => 0,
            'maxzones' => 0,
            'maxhints' => 0,
            'maxbytes' => self::max_bytes($assign, $settings),
            'minpoints' => $settings['minpoints'],
            'panorama' => panorama::limits(),
            'uploadkinds' => self::allowed_uploads($settings),
            'features' => [
                'logic' => false,
                'questions' => false,
                'kinds' => self::editor_kinds($settings),
                // Every room of a tour is a photo, even before the first one exists (mod_vrroom R2).
                'photoonly' => true,
            ],
            // Read by mod_vrroom's editor from the 2026-11-26 prototype on; older editors ignore them.
            'labels' => self::editor_labels(),
            'emptystate' => [
                'title' => get_string('emptystatetitle', self::COMPONENT),
                'text' => get_string('emptystatetext', self::COMPONENT),
            ],
            'requirements' => [
                ['kind' => 'scenes', 'label' => get_string('requirementphotos', self::COMPONENT), 'max' => $settings['maxphotos']],
            ],
        ];
        if ($settings['minpoints'] > 0) {
            $info['requirements'][] = [
                'kind' => 'pointsofinterest',
                'label' => get_string('requirementpoints', self::COMPONENT),
                'min' => $settings['minpoints'],
            ];
        }
        // Shown as "Photos 3 of 4 reachable from the start": mod_vrroom's editor counts the photos a visitor can reach by
        // links from the first one, live (its 'reachable' kind, 2026120500). Shown, never a condition to hand in.
        $info['requirements'][] = ['kind' => 'reachable', 'label' => get_string('requirementphotos', self::COMPONENT)];
        if (!$readonly) {
            $info['exit'] = [
                'label' => get_string('backtosubmission', self::COMPONENT),
                'url' => self::done_url($cmid)->out(false),
            ];
        }

        return [
            'documentjson' => json_encode($document, self::JSON_FLAGS),
            'assetsjson' => json_encode($submissionid ? self::list_assets($context, $submissionid) : [], self::JSON_FLAGS),
            'presetsjson' => '[]',
            'questionsjson' => '[]',
            'infojson' => json_encode($info, self::JSON_FLAGS),
        ];
    }

    /**
     * Validate an editor document and store its rooms as the submission's tour.
     *
     * Any failure throws and nothing is written. The revision check and the write run under a
     * per-submission lock, so of two saves from the same revision only the first is stored.
     * In an assignment without drafts, a submitted tour must still pass the plugin's submit rules,
     * and the save moves the submission's time and is logged, as the submission form's save is.
     *
     * @param \assign $assign The assignment.
     * @param \stdClass $submission The assign_submission row (the caller checked it may be edited).
     * @param string $documentjson The vrroom-editdoc/1 document from the editor.
     * @return array ['revision', 'graphversion', 'scenesupdated', 'graphupdated', 'customised']
     * @throws \moodle_exception errorinvalid, errorconflict
     */
    public static function save(\assign $assign, \stdClass $submission, string $documentjson): array {
        // 1. Shape. No size cap: a tour is the student's own work (owner, 2026-12-05); PHP's post_max_size bounds a request.
        try {
            $document = json_decode($documentjson, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \moodle_exception('errorinvalid', self::COMPONENT, '', get_string('invaliddocument', self::COMPONENT));
        }
        if (!is_array($document) || array_is_list($document) || ($document['schema'] ?? null) !== editor_manager::DOC_SCHEMA) {
            throw new \moodle_exception('errorinvalid', self::COMPONENT, '', get_string('invaliddocument', self::COMPONENT));
        }

        $lock = self::lock((int)$submission->id);
        try {
            // 2. Nobody saved since this document was loaded.
            $before = self::get_row((int)$submission->id);
            if (!is_string($document['revision'] ?? null) || !hash_equals(self::revision($before), $document['revision'])) {
                throw new \moodle_exception('errorconflict', self::COMPONENT);
            }

            // 3. Rooms.
            $scenes = $document['scenes'] ?? null;
            if (!is_array($scenes) || !array_is_list($scenes)) {
                throw new \moodle_exception('errorinvalid', self::COMPONENT, '', get_string('invalidscenes', self::COMPONENT));
            }
            foreach ($scenes as $i => $scene) {
                if (is_array($scene)) {
                    $scenes[$i] = editor_manager::strip_runtime_keys($scene);
                }
            }
            self::validate($assign, (int)$submission->id, $scenes);
            $scenes = tour_keys::clean($scenes);

            // 4. Store, update the submission, then delete the uploads no room uses.
            $row = self::store_change($assign, $submission, $scenes, $before === null);
            self::prune($assign->get_context(), (int)$submission->id, $scenes);
        } finally {
            $lock->release();
        }

        return [
            'revision' => self::revision($row),
            'graphversion' => 0,
            'scenesupdated' => self::revision($before) !== self::revision($row),
            'graphupdated' => false,
            'customised' => (int)$row->timemodified,
        ];
    }

    /**
     * Store a changed tour and record the change on the submission, for every way a tour changes (the
     * editor's save, a practice photo).
     *
     * Without drafts a submitted tour stays submitted, so it must still be one that could be submitted (the
     * check of the submission form's save), and the submission gets the change's time. With drafts the
     * editor's first photo makes a new submission a draft; a practice photo does not, as the student has
     * made nothing yet. Call it inside the tour's lock.
     *
     * @param \assign $assign The assignment.
     * @param \stdClass $submission The assign_submission row.
     * @param array $scenes The rooms, already validated.
     * @param bool $isnew Whether the tour has no row yet.
     * @param bool $startdraft Whether a new submission becomes a draft.
     * @return \stdClass The row as stored.
     */
    private static function store_change(
        \assign $assign,
        \stdClass $submission,
        array $scenes,
        bool $isnew,
        bool $startdraft = true
    ): \stdClass {
        $submitted = !$assign->get_instance()->submissiondrafts
            && $submission->status === ASSIGN_SUBMISSION_STATUS_SUBMITTED;
        if ($submitted) {
            $problem = self::get_plugin($assign)->problem($scenes);
            if ($problem !== null) {
                self::fail($problem);
            }
        }
        $row = self::store($assign, $submission, $scenes);
        if ($submitted) {
            self::record_submitted_change($assign, $submission, $row, $isnew);
        } else if ($startdraft && self::starts_draft($assign, $submission, $row)) {
            self::record_draft($assign, $submission, $row, $isnew);
        }
        return $row;
    }

    /**
     * Whether this editor save should turn the submission into a draft.
     *
     * In an assignment with drafts, core's submission form makes a "new" (or "reopened") submission a
     * draft when it is saved. The editor stores the tour on its own, so without this a student whose tour
     * is saved still has "No submission", for them and in the grading table, until they go back and save
     * the form. A tour with no photo yet does not count, as core counts an empty submission as none.
     *
     * @param \assign $assign The assignment.
     * @param \stdClass $submission The assign_submission row.
     * @param \stdClass $row The tour row as stored.
     * @return bool
     */
    public static function starts_draft(\assign $assign, \stdClass $submission, \stdClass $row): bool {
        return (bool)$assign->get_instance()->submissiondrafts
            && in_array($submission->status, [ASSIGN_SUBMISSION_STATUS_NEW, ASSIGN_SUBMISSION_STATUS_REOPENED], true)
            && (int)$row->numphotos > 0;
    }

    /**
     * Make the submission a draft after the editor saved its first photo, as the submission form's save does.
     *
     * Like core's save_submission() with drafts: status draft and a new time, and for a group submission
     * the member's own row too (update_team_submission()); no grader notification and no
     * assessable_submitted, since nothing is handed in. The tour change is logged as the form's save logs it.
     *
     * @param \assign $assign The assignment.
     * @param \stdClass $submission The assign_submission row (status new or reopened).
     * @param \stdClass $row The tour row as stored.
     * @param bool $isnew Whether the tour row was created by this save.
     */
    private static function record_draft(\assign $assign, \stdClass $submission, \stdClass $row, bool $isnew): void {
        global $DB, $USER;

        $now = (int)$row->timemodified;
        $ids = [(int)$submission->id];
        if ($assign->get_instance()->teamsubmission) {
            $own = $assign->get_user_submission((int)$USER->id, false, (int)$submission->attemptnumber);
            if (
                $own && (int)$own->id !== (int)$submission->id
                    && in_array($own->status, [ASSIGN_SUBMISSION_STATUS_NEW, ASSIGN_SUBMISSION_STATUS_REOPENED], true)
            ) {
                $ids[] = (int)$own->id;
            }
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $DB->execute(
            "UPDATE {assign_submission} SET status = :status, timemodified = :now WHERE id $insql",
            ['status' => ASSIGN_SUBMISSION_STATUS_DRAFT, 'now' => $now] + $params
        );
        $submission->status = ASSIGN_SUBMISSION_STATUS_DRAFT;
        $submission->timemodified = $now;

        self::get_plugin($assign)->log_change($submission, $row, $isnew);
    }

    /**
     * Record on the submission a change the editor made to a submitted tour (an assignment without drafts).
     *
     * The submission form's save does this through core, but the student need not go back to it. Without
     * this the submission would keep its first time: not flagged late, and no "modified after grading" cue.
     * As core's update_team_submission() does, a group submission moves with the member's own row.
     *
     * @param \assign $assign The assignment.
     * @param \stdClass $submission The assign_submission row (status submitted).
     * @param \stdClass $row The tour row as stored.
     * @param bool $isnew Whether the tour row was created by this save.
     */
    private static function record_submitted_change(\assign $assign, \stdClass $submission, \stdClass $row, bool $isnew): void {
        global $DB, $USER;

        $now = (int)$row->timemodified;
        $ids = [(int)$submission->id];
        if ($assign->get_instance()->teamsubmission) {
            $own = $assign->get_user_submission((int)$USER->id, false, (int)$submission->attemptnumber);
            if ($own) {
                $ids[] = (int)$own->id;
            }
        }
        foreach ($ids as $id) {
            $DB->set_field('assign_submission', 'timemodified', $now, ['id' => $id]);
        }
        $submission->timemodified = $now;

        self::get_plugin($assign)->log_change($submission, $row, $isnew);
        \mod_assign\event\assessable_submitted::create_from_submission($assign, $submission, true)->trigger();
    }

    /**
     * Check a tour against the scene rules and the tour's own rules.
     *
     * @param \assign $assign The assignment.
     * @param int $submissionid The submission whose files the rooms may use.
     * @param array $scenes The rooms, runtime keys removed. An empty list is a tour not started yet.
     * @throws \moodle_exception errorinvalid with a message the student can act on
     */
    public static function validate(\assign $assign, int $submissionid, array $scenes): void {
        $plugin = self::get_plugin($assign);
        $settings = self::settings($plugin);
        $context = $assign->get_context();

        if (count($scenes) > $settings['maxphotos']) {
            self::fail(get_string('errortoomanyphotos', self::COMPONENT, $settings['maxphotos']));
        }
        if (!$scenes) {
            return;
        }

        $errors = scene_validator::validate_set($scenes);
        if ($errors) {
            $friendly = editor_manager::scene_set_problem($scenes, $context);
            self::fail(s($friendly ?? (string)reset($errors)), implode('; ', array_slice($errors, 0, 5)));
        }

        $kinds = self::allowed_kinds($settings);
        foreach ($scenes as $scene) {
            $room = self::label($scene['name'] ?? '', $context);
            if (!scene_validator::is_panorama($scene['environment'] ?? null)) {
                self::fail(get_string('errornotphoto', self::COMPONENT, $room));
            }
            // Only VR room's own rooms have a sound of their surroundings, from an address: a tour plays its own files.
            if (!empty($scene['environment']['ambient'])) {
                self::fail(get_string('errorsound', self::COMPONENT, $room));
            }
            foreach (['zones', 'props'] as $list) {
                if (!empty($scene[$list])) {
                    self::fail(get_string('errornot' . $list, self::COMPONENT, $room));
                }
            }
            foreach ($scene['interactables'] ?? [] as $item) {
                $kind = (string)($item['kind'] ?? '');
                $name = self::label($item['name'] ?? '', $context);
                if (!in_array($kind, $kinds, true)) {
                    self::fail(get_string('errorkind', self::COMPONENT, (object)['name' => $name, 'room' => $room]));
                }
                if ($kind === 'media' && empty($settings['allow' . ($item['media'] ?? '')])) {
                    self::fail(get_string('errorkind', self::COMPONENT, (object)['name' => $name, 'room' => $room]));
                }
                if (isset($item['content']['textformat'])) {
                    if (!in_array($item['content']['textformat'], editor_manager::TEXT_FORMATS, true)) {
                        self::fail(s('scenes: content.textformat is not a known text format'));
                    }
                }
            }
        }

        // Every file is one of this submission's uploads, of a kind the room may use.
        foreach (editor_manager::file_refs($scenes) as $ref) {
            if (!self::find_ref_file($context, $submissionid, $ref)) {
                $filename = is_string($ref['filename'] ?? null) ? $ref['filename'] : '';
                self::fail(get_string('errorfile', self::COMPONENT, s($filename)));
            }
        }
        foreach ($scenes as $scene) {
            $environment = self::require_file(
                $context,
                $submissionid,
                $scene['environment']['file'] ?? null,
                $settings,
                ['image'],
                true
            );
            $problem = panorama::check($environment);
            if ($problem !== null) {
                self::fail(get_string('errorpanorama', self::COMPONENT, (object)[
                    'room' => self::label($scene['name'] ?? '', $context),
                    'problem' => self::panorama_message($problem),
                ]));
            }
            foreach ($scene['interactables'] ?? [] as $item) {
                $kind = (string)($item['kind'] ?? '');
                if ($kind === 'image') {
                    self::require_file($context, $submissionid, $item['file'] ?? null, $settings, ['image']);
                } else if ($kind === 'media') {
                    self::require_file($context, $submissionid, $item['file'] ?? null, $settings, [(string)$item['media']]);
                }
                foreach (is_array($item['content']['media'] ?? null) ? $item['content']['media'] : [] as $media) {
                    self::require_file($context, $submissionid, $media, $settings, ['image', 'audio', 'video']);
                }
            }
        }
    }

    /**
     * The stored file a scene file reference names, which must be one of the submission's uploads of an allowed kind.
     *
     * @param \context $context The assignment context.
     * @param int $submissionid The submission.
     * @param mixed $ref The reference.
     * @param array $settings From settings().
     * @param string[] $kinds Kinds of file this place takes (image, audio, video).
     * @param bool $photo Whether this is a photo room's own photo, which is allowed whatever the media settings.
     * @return \stored_file
     * @throws \moodle_exception errorinvalid
     */
    private static function require_file(
        \context $context,
        int $submissionid,
        $ref,
        array $settings,
        array $kinds,
        bool $photo = false
    ): \stored_file {
        $file = is_array($ref) ? self::find_ref_file($context, $submissionid, $ref) : null;
        $filename = is_array($ref) && is_string($ref['filename'] ?? null) ? $ref['filename'] : '';
        if (!$file) {
            self::fail(get_string('errorfile', self::COMPONENT, s($filename)));
        }
        $kind = editor_manager::asset_kind($file->get_filename());
        if (!in_array($kind, $kinds, true) || (!$photo && empty($settings['allow' . $kind]))) {
            self::fail(get_string('errorfilekind', self::COMPONENT, s($filename)));
        }
        return $file;
    }

    /**
     * Throw the save error.
     *
     * @param string $message Plain text the student can act on (lang strings, names already escaped).
     * @param string|null $debug Developer detail.
     * @throws \moodle_exception errorinvalid
     */
    private static function fail(string $message, ?string $debug = null): void {
        throw new \moodle_exception('errorinvalid', self::COMPONENT, '', $message, $debug);
    }

    /**
     * The message of a panorama::check() problem, with the site's photo limits.
     *
     * @param string $key A mod_vrroom lang string identifier from panorama::check().
     * @return string
     */
    public static function panorama_message(string $key): string {
        return panorama::message($key);
    }

    /**
     * A name for a message: plain text, or "(no name)".
     *
     * @param mixed $name The stored name.
     * @param \context $context Context to format it in.
     * @return string Escaped plain text.
     */
    private static function label($name, \context $context): string {
        $name = is_string($name) ? $name : '';
        $name = trim(html_entity_decode(strip_tags(format_string($name, true, ['context' => $context])), ENT_QUOTES | ENT_HTML5));
        return s($name !== '' ? $name : get_string('erroreditorunnamed', 'mod_vrroom'));
    }

    /**
     * The upload number of a file: N for a file directly in /N/, null for anything else (variants, other paths).
     *
     * @param \stored_file $file The file.
     * @return int|null
     */
    public static function upload_number(\stored_file $file): ?int {
        if (!preg_match('#^/([1-9][0-9]{0,8})/$#', $file->get_filepath(), $m)) {
            return null;
        }
        return (int)$m[1];
    }

    /**
     * The stored file a scene reference names, when it is one of the submission's uploads.
     *
     * @param \context $context The assignment context.
     * @param int $submissionid The submission.
     * @param array $ref {area: 'assets', itemid: N, filepath: '/', filename}
     * @return \stored_file|null
     */
    public static function find_ref_file(\context $context, int $submissionid, array $ref): ?\stored_file {
        if (($ref['area'] ?? null) !== self::REF_AREA || ($ref['filepath'] ?? null) !== '/') {
            return null;
        }
        $itemid = $ref['itemid'] ?? null;
        $filename = $ref['filename'] ?? null;
        if (!is_int($itemid) || $itemid < 1 || !is_string($filename) || $filename === '' || $filename === '.') {
            return null;
        }
        $file = get_file_storage()->get_file(
            $context->id,
            self::COMPONENT,
            self::FILEAREA,
            $submissionid,
            "/{$itemid}/",
            $filename
        );
        return ($file && !$file->is_directory()) ? $file : null;
    }

    /**
     * A small picture of a room's photo for lists: the phone-sized copy when there is one, else the photo.
     *
     * @param \context $context The assignment's context.
     * @param int $submissionid The submission.
     * @param array $ref The room's photo reference.
     * @return string|null
     */
    public static function thumb_url(\context $context, int $submissionid, array $ref): ?string {
        $file = self::find_ref_file($context, $submissionid, $ref);
        return $file ? self::small_copy_url($file) : null;
    }

    /**
     * The URL of a photo's phone-sized copy when there is one, else of the photo.
     *
     * @param \stored_file $file The photo (directly in /N/).
     * @return string
     */
    public static function small_copy_url(\stored_file $file): string {
        return self::mobile_copy_url($file) ?? self::file_url($file);
    }

    /**
     * Whether a photo is no wider than VR room's phone-sized copies, so that it needs no smaller copy.
     *
     * @param \stored_file $file The photo.
     * @return bool False when the width or the setting is unknown.
     */
    public static function fits_phone(\stored_file $file): bool {
        if (!method_exists(panorama::class, 'mobile_width')) {
            return false;
        }
        $info = $file->get_imageinfo();
        $width = is_array($info) ? (int)($info['width'] ?? 0) : 0;
        $limit = panorama::mobile_width();
        return $width > 0 && $limit > 0 && $width <= $limit;
    }

    /**
     * The URL of a photo's phone-sized copy, or null when it has none.
     *
     * @param \stored_file $file The photo (directly in /N/).
     * @return string|null
     */
    public static function mobile_copy_url(\stored_file $file): ?string {
        $copies = get_file_storage()->get_directory_files(
            $file->get_contextid(),
            self::COMPONENT,
            self::FILEAREA,
            $file->get_itemid(),
            panorama::variants_path($file),
            false,
            false
        );
        foreach ($copies as $copy) {
            if (str_starts_with($copy->get_filename(), 'mobile.')) {
                return self::file_url($copy);
            }
        }
        return null;
    }

    /**
     * Where a practice photo link leads (it starts the tour with that photo).
     *
     * @param int $cmid Course module id.
     * @param string $key One of PRACTICE_PHOTOS.
     * @return \moodle_url
     */
    public static function practice_url(int $cmid, string $key): \moodle_url {
        return new \moodle_url('/mod/assign/view.php', [
            'id' => $cmid,
            'action' => 'viewpluginpage',
            'plugin' => 'vrtour',
            'pluginsubtype' => 'assignsubmission',
            'pluginaction' => 'practice',
            'photo' => $key,
            'sesskey' => sesskey(),
        ]);
    }

    /**
     * Add a photo room made from a bundled practice photo to the end of the tour.
     *
     * The photo is copied in as one of the submission's uploads, like a student's own, and the tour is
     * checked as an editor save checks it. It does not change the submission's status: a practice
     * photo alone is not work to hand in.
     *
     * @param \assign $assign The assignment.
     * @param \stdClass $submission The current user's submission (the caller checked it may be edited).
     * @param string $key One of PRACTICE_PHOTOS.
     * @param string $name The room's name.
     * @throws \moodle_exception errortoomanyphotos, errortoomanyuploads, errorinvalid
     */
    public static function add_practice_room(\assign $assign, \stdClass $submission, string $key, string $name): void {
        global $CFG;
        if (!in_array($key, self::PRACTICE_PHOTOS, true)) {
            throw new \moodle_exception('errorinvalid', self::COMPONENT, '', get_string('invalidpractice', self::COMPONENT));
        }
        $context = $assign->get_context();
        $submissionid = (int)$submission->id;
        $lock = self::lock($submissionid);
        try {
            $before = self::get_row($submissionid);
            $scenes = self::scenes($before);
            if (count($scenes) >= self::settings(self::get_plugin($assign))['maxphotos']) {
                throw new \moodle_exception(
                    'errortoomanyphotos',
                    self::COMPONENT,
                    '',
                    self::settings(self::get_plugin($assign))['maxphotos']
                );
            }
            if (count(self::upload_numbers($context, $submissionid)) >= self::MAX_UPLOADS) {
                throw new \moodle_exception('errortoomanyuploads', self::COMPONENT);
            }
            $number = self::next_upload_number($context, $submissionid);
            $file = get_file_storage()->create_file_from_pathname([
                'contextid' => $context->id,
                'component' => self::COMPONENT,
                'filearea' => self::FILEAREA,
                'itemid' => $submissionid,
                'filepath' => "/{$number}/",
                'filename' => $key . '.jpg',
            ], $CFG->dirroot . '/mod/assign/submission/vrtour/practice/' . $key . '.jpg');
            panorama::make_variants($file);
            $scenes[] = [
                'schema' => 'vrroom-scene/1',
                'id' => \core\uuid::generate(),
                'name' => $name,
                'environment' => [
                    'type' => 'panorama',
                    'file' => ['area' => self::REF_AREA, 'itemid' => $number, 'filepath' => '/', 'filename' => $key . '.jpg'],
                    'northoffset' => 0,
                    'sky' => '#20242a',
                ],
                'spawn' => [['id' => 's-' . \core\uuid::generate(), 'name' => $name, 'position' => [0, 0, 0], 'yaw' => 0]],
                'zones' => [],
                'props' => [],
                'interactables' => [],
            ];
            self::validate($assign, $submissionid, $scenes);
            self::store_change($assign, $submission, $scenes, $before === null, false);
        } finally {
            $lock->release();
        }
    }

    /**
     * The URL of a stored tour file.
     *
     * @param \stored_file $file The file.
     * @return string
     */
    public static function file_url(\stored_file $file): string {
        return \moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            self::COMPONENT,
            self::FILEAREA,
            $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename()
        )->out(false);
    }

    /**
     * The $fileurl callback of scene_formatter: a scene reference => its URL and stored file.
     *
     * @param \context $context The assignment context.
     * @param int $submissionid The submission.
     * @return callable (array $ref): ?array ['url' => string, 'file' => \stored_file]
     */
    public static function fileurl_callback(\context $context, int $submissionid): callable {
        return function (array $ref) use ($context, $submissionid): ?array {
            $file = self::find_ref_file($context, $submissionid, $ref);
            return $file ? ['url' => self::file_url($file), 'file' => $file] : null;
        };
    }

    /**
     * Whether an image is offered as a 360° photo: it has variants, or it is at least 1.5 times as wide
     * as it is high (any shape can be used as one).
     *
     * @param \stored_file $file The file.
     * @return bool
     */
    public static function is_panorama_file(\stored_file $file): bool {
        return panorama::has_variants($file) || panorama::has_ratio($file);
    }

    /**
     * The editor's description of one upload.
     *
     * @param \stored_file $file A file directly in /N/.
     * @param string|null $kind The kind to report (the upload form says 'panorama'); null takes it from the name.
     * @return array {area: 'assets', itemid: N, filepath: '/', filename, url, mimetype, kind, filesize, panorama?,
     *     thumburl?, variants?: {mobile}, previewurl?}
     */
    public static function asset_entry(\stored_file $file, ?string $kind = null): array {
        $entry = [
            'area' => self::REF_AREA,
            'itemid' => (int)self::upload_number($file),
            'filepath' => '/',
            'filename' => $file->get_filename(),
            'url' => self::file_url($file),
            'mimetype' => (string)$file->get_mimetype(),
            'kind' => $kind ?? editor_manager::asset_kind($file->get_filename()),
            'filesize' => (int)$file->get_filesize(),
        ];
        if ($kind === 'panorama' || ($entry['kind'] === 'image' && self::is_panorama_file($file))) {
            $entry['panorama'] = true;
            // The editor's photo strip shows this small copy rather than the whole photo.
            $mobile = self::mobile_copy_url($file);
            $entry['thumburl'] = $mobile ?? self::file_url($file);
            // The editor's photo panel shows a picture only from variants.mobile (VR room's own assets carry it).
            // A photo no wider than the phone size gets no copy: it is its own phone-sized picture.
            if ($mobile === null && self::fits_phone($file)) {
                $mobile = self::file_url($file);
            }
            if ($mobile !== null) {
                $entry['variants'] = ['mobile' => $mobile];
                // What the editor's "This photo" panel shows from mod_vrroom 0.2.6 on (65080a7).
                $entry['previewurl'] = $mobile;
            }
        }
        return $entry;
    }

    /**
     * Every upload of a submission (never the variants).
     *
     * @param \context $context The assignment context.
     * @param int $submissionid The submission.
     * @return array[] Entries of asset_entry().
     */
    public static function list_assets(\context $context, int $submissionid): array {
        $assets = [];
        $files = get_file_storage()->get_area_files(
            $context->id,
            self::COMPONENT,
            self::FILEAREA,
            $submissionid,
            'filepath, filename',
            false
        );
        foreach ($files as $file) {
            if (self::upload_number($file) !== null) {
                $assets[] = self::asset_entry($file);
            }
        }
        usort($assets, fn(array $a, array $b): int => $a['itemid'] <=> $b['itemid']);
        return $assets;
    }

    /**
     * The upload numbers in use (including folders that only hold variants).
     *
     * @param \context $context The assignment context.
     * @param int $submissionid The submission.
     * @return int[] number => number
     */
    public static function upload_numbers(\context $context, int $submissionid): array {
        $numbers = [];
        $files = get_file_storage()->get_area_files($context->id, self::COMPONENT, self::FILEAREA, $submissionid, 'id', true);
        foreach ($files as $file) {
            if (preg_match('#^/([1-9][0-9]{0,8})/#', $file->get_filepath(), $m)) {
                $numbers[(int)$m[1]] = (int)$m[1];
            }
        }
        return $numbers;
    }

    /**
     * The number of the next upload.
     *
     * @param \context $context The assignment context.
     * @param int $submissionid The submission.
     * @return int 1 + the highest number in use, 1 when there is none; at most MAX_UPLOAD_NUMBER.
     */
    public static function next_upload_number(\context $context, int $submissionid): int {
        // The numbers the rooms name count too: the place of a file that did not come with a backup stays its own.
        $numbers = self::upload_numbers($context, $submissionid)
            + lost_files::numbers(self::scenes(self::get_row($submissionid)));
        $next = $numbers ? max($numbers) + 1 : 1;
        if ($next > self::MAX_UPLOAD_NUMBER) {
            // Only an altered backup gets there: the first number that is free.
            for ($next = 1; isset($numbers[$next]); $next++);
        }
        return $next;
    }

    /**
     * Delete the uploads (and their variants) no room uses.
     *
     * @param \context $context The assignment context.
     * @param int $submissionid The submission.
     * @param array $scenes The rooms as saved.
     */
    public static function prune(\context $context, int $submissionid, array $scenes): void {
        $referenced = [];
        foreach (editor_manager::file_refs($scenes) as $ref) {
            if (($ref['area'] ?? null) === self::REF_AREA && is_int($ref['itemid'] ?? null)) {
                $referenced[$ref['itemid']] = true;
            }
        }
        $fs = get_file_storage();
        foreach ($fs->get_area_files($context->id, self::COMPONENT, self::FILEAREA, $submissionid, 'id', true) as $file) {
            $number = preg_match('#^/([1-9][0-9]{0,8})/#', $file->get_filepath(), $m) ? (int)$m[1] : null;
            if ($number === null || !isset($referenced[$number])) {
                if ($file->get_filepath() === '/' && $file->is_directory()) {
                    continue;
                }
                $file->delete();
            }
        }
    }

    /**
     * The viewer's config for a submission's tour (scene_formatter::standalone_config).
     *
     * @param \assign $assign The assignment.
     * @param \stdClass $submission The assign_submission row.
     * @return array|null The vrroom-launch/1 config, or null when the tour has no photo yet.
     */
    public static function viewer_config(\assign $assign, \stdClass $submission): ?array {
        global $USER;
        $scenes = self::scenes(self::get_row((int)$submission->id));
        if (!$scenes) {
            return null;
        }
        $context = $assign->get_context();
        return scene_formatter::standalone_config(
            $scenes,
            $context,
            $USER,
            self::fileurl_callback($context, (int)$submission->id),
            [
                'uid' => (int)$submission->id,
                'finishurl' => (new \moodle_url('/mod/assign/view.php', ['id' => $assign->get_course_module()->id]))->out(false),
            ]
        );
    }

    /**
     * The tour editor page.
     *
     * @param int $cmid Course module id.
     * @return \moodle_url
     */
    public static function edit_url(int $cmid): \moodle_url {
        return new \moodle_url('/mod/assign/view.php', [
            'id' => $cmid,
            'action' => 'viewpluginpage',
            'plugin' => 'vrtour',
            'pluginsubtype' => 'assignsubmission',
            'pluginaction' => 'edit',
        ]);
    }

    /**
     * The tour's own words for the VR room editor's labels (mod_vrroom reads info.labels in photo-only
     * mode), from this plugin's lang file: label_<mod_vrroom string key>.
     *
     * @return array {mod_vrroom string key: text}
     */
    public static function editor_labels(): array {
        $labels = [];
        foreach (self::EDITOR_LABELS as $key) {
            $labels[$key] = get_string('label_' . $key, self::COMPONENT);
        }
        return $labels;
    }

    /**
     * Where the editor's Done and "Back to my submission" lead: the plugin's 'done' page, which
     * redirects to the assignment with a note on what is left to do.
     *
     * @param int $cmid Course module id.
     * @return \moodle_url
     */
    public static function done_url(int $cmid): \moodle_url {
        return new \moodle_url('/mod/assign/view.php', [
            'id' => $cmid,
            'action' => 'viewpluginpage',
            'plugin' => 'vrtour',
            'pluginsubtype' => 'assignsubmission',
            'pluginaction' => 'done',
        ]);
    }

    /**
     * A readable outline of a tour: each photo with its points of interest (title, kind, start of the
     * text as plain text), the photos it links to, whether it is the start and whether a visitor can reach it.
     *
     * @param array $scenes The tour's rooms.
     * @return array[] One entry per photo: number, name, start, reachable, points [title, kind, text], links (names).
     */
    public static function outline(array $scenes): array {
        $names = [];
        $edges = [];
        foreach ($scenes as $i => $scene) {
            if (!is_array($scene)) {
                continue;
            }
            $id = (string)($scene['id'] ?? $i);
            $names[$id] = trim((string)($scene['name'] ?? '')) ?: (string)($i + 1);
            $edges[$id] = [];
        }
        $outline = [];
        $number = 0;
        foreach ($scenes as $i => $scene) {
            if (!is_array($scene)) {
                continue;
            }
            $id = (string)($scene['id'] ?? $i);
            $points = [];
            $links = [];
            foreach (is_array($scene['interactables'] ?? null) ? $scene['interactables'] : [] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $kind = (string)($item['kind'] ?? '');
                if ($kind === 'portal') {
                    $target = (string)($item['target']['scene'] ?? '');
                    if (isset($names[$target])) {
                        $edges[$id][] = $target;
                        $links[] = $names[$target];
                    }
                    continue;
                }
                $content = is_array($item['content'] ?? null) ? $item['content'] : [];
                $title = trim((string)($content['title'] ?? '')) ?: trim((string)($item['name'] ?? ''));
                $text = (string)($content['text'] ?? ($item['text'] ?? ''));
                // Not html_to_text(): it writes <strong> and <b> in capitals ("Twenty METRES long").
                $text = preg_replace('~<(br|/?(p|div|li|ul|ol|h[1-6]|tr|td|th|blockquote))\b[^>]*>~i', ' ', $text);
                $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $text = trim(preg_replace('/\s+/u', ' ', $text));
                $points[] = [
                    'title' => $title,
                    'kind' => in_array($kind, ['hotspot', 'image', 'text', 'media'], true) ? $kind : 'hotspot',
                    'text' => shorten_text($text, 240),
                ];
            }
            $outline[$id] = [
                'number' => ++$number,
                'name' => $names[$id],
                'start' => $number === 1,
                'reachable' => false,
                'points' => $points,
                'links' => $links,
            ];
        }
        // A visitor starts in the first photo and moves by links.
        $queue = array_slice(array_keys($outline), 0, 1);
        while ($queue) {
            $id = array_shift($queue);
            if ($outline[$id]['reachable']) {
                continue;
            }
            $outline[$id]['reachable'] = true;
            foreach ($edges[$id] as $next) {
                if (isset($outline[$next]) && !$outline[$next]['reachable']) {
                    $queue[] = $next;
                }
            }
        }
        return array_values($outline);
    }

    /**
     * The full-page viewer of a submission's tour.
     *
     * @param int $cmid Course module id.
     * @param int $submissionid The submission.
     * @return \moodle_url
     */
    public static function view_url(int $cmid, int $submissionid): \moodle_url {
        return new \moodle_url('/mod/assign/view.php', [
            'id' => $cmid,
            'action' => 'viewpluginpage',
            'plugin' => 'vrtour',
            'pluginsubtype' => 'assignsubmission',
            'pluginaction' => 'view',
            'sid' => $submissionid,
        ]);
    }
}
