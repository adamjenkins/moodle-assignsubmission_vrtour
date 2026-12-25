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

/**
 * Photos and other files a tour uses and does not have: a backup made without "Include files" restores the tour's rooms and
 * points, but not its files.
 *
 * assignsubmission_vrtour.lostfiles keeps what the files were (path => SHA-1, as the backup names them; '' when that is not
 * known), so that heal() can put them back when a restore brings the same files to this site. What is still missing is always
 * seen from the files themselves, so a student who puts another photo in the place of a lost one reads nothing more.
 *
 * @package    assignsubmission_vrtour
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lost_files {
    /** @var int Most files of one tour that are remembered: its uploads and the smaller copies of its photos. */
    private const MAX_FILES = 2000;

    /** @var int Longest folder path and longest file name the site keeps, in characters (the table files). */
    private const MAX_NAME = 255;

    /**
     * The lost files of a tour as they are stored, with only what they can hold.
     *
     * @param mixed $json The lostfiles field, from the database or a backup.
     * @return string[] Path with the file name => SHA-1, or '' when it is not known.
     */
    public static function decode($json): array {
        $rows = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        $files = [];
        foreach (is_array($rows) ? array_slice($rows, 0, self::MAX_FILES, true) : [] as $path => $hash) {
            $path = (string)$path;
            $cut = (int)strrpos($path, '/') + 1;
            if (
                self::number($path) === null || \core_text::strlen(substr($path, 0, $cut)) > self::MAX_NAME
                    || \core_text::strlen(substr($path, $cut)) > self::MAX_NAME || str_ends_with($path, '/')
                    || clean_param($path, PARAM_PATH) !== $path
                    || !is_string($hash) || !preg_match('/^([0-9a-f]{40})?$/D', $hash)
            ) {
                continue;
            }
            $files[$path] = $hash;
        }
        return $files;
    }

    /**
     * What decode() gives, as it is stored.
     *
     * @param string[] $files Path => SHA-1.
     * @return string|null Null when there are none.
     */
    public static function encode(array $files): ?string {
        return $files ? json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
    }

    /**
     * The upload number a path belongs to (the smaller copies of a photo are in its folder).
     *
     * @param string $path A path in the tour's area.
     * @return int|null
     */
    private static function number(string $path): ?int {
        return preg_match('#^/([1-9][0-9]{0,8})/#', $path, $m) ? (int)$m[1] : null;
    }

    /**
     * The upload numbers a tour's rooms name: those a folder of an upload can have. A room from a backup can name any other.
     *
     * @param array $scenes The rooms.
     * @return int[] Number => number.
     */
    public static function numbers(array $scenes): array {
        $numbers = [];
        foreach (editor_manager::file_refs($scenes) as $ref) {
            $number = $ref['itemid'] ?? null;
            if (
                ($ref['area'] ?? null) === tour_manager::REF_AREA && is_int($number) && $number > 0
                    && $number <= tour_manager::MAX_UPLOAD_NUMBER
            ) {
                $numbers[$number] = $number;
            }
        }
        return $numbers;
    }

    /**
     * The files a tour's rooms use that are not there.
     *
     * @param \context $context The assignment's context.
     * @param int $submissionid The submission.
     * @param array $scenes The rooms.
     * @return string[] Path => file name.
     */
    public static function missing(\context $context, int $submissionid, array $scenes): array {
        $missing = [];
        foreach (editor_manager::file_refs($scenes) as $ref) {
            if (!tour_manager::find_ref_file($context, $submissionid, $ref)) {
                $path = '/' . (int)($ref['itemid'] ?? 0) . '/' . (string)$ref['filename'];
                $missing[$path] = (string)$ref['filename'];
            }
        }
        return $missing;
    }

    /**
     * Whether the photo of one of the rooms is not there, so that the viewer has nothing to show in it.
     *
     * @param \context $context The assignment's context.
     * @param int $submissionid The submission.
     * @param array $scenes The rooms.
     * @return bool
     */
    public static function is_photo_missing(\context $context, int $submissionid, array $scenes): bool {
        foreach ($scenes as $scene) {
            $ref = $scene['environment']['file'] ?? null;
            if (!is_array($ref) || !tour_manager::find_ref_file($context, $submissionid, $ref)) {
                return true;
            }
        }
        return false;
    }

    /**
     * What a reader of a tour is told of its missing files.
     *
     * @param \assign $assign The assignment.
     * @param \stdClass|null $row The tour row.
     * @return string Plain text; '' when nothing is missing.
     */
    public static function notice(\assign $assign, ?\stdClass $row): string {
        if (!$row) {
            return '';
        }
        $names = self::missing($assign->get_context(), (int)$row->submission, tour_manager::scenes($row));
        if (!$names) {
            return '';
        }
        $grader = has_capability('mod/assign:grade', $assign->get_context());
        return get_string($grader ? 'lostfiles' : 'lostfilesown', tour_manager::COMPONENT, implode(', ', array_unique($names)));
    }

    /**
     * What teachers read on the assignment's page: how many tours lost files, and what helps.
     *
     * @param \assign $assign The assignment.
     * @return string Plain text; '' when nothing is missing.
     */
    public static function summary(\assign $assign): string {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT t.*
               FROM {assignsubmission_vrtour} t
              WHERE t.assignment = :assignment
                    AND (t.lostfiles IS NOT NULL
                         OR t.numphotos > 0 AND NOT EXISTS (
                            SELECT 1
                              FROM {files} f
                             WHERE f.contextid = :contextid AND f.component = :component AND f.filearea = :area
                                   AND f.itemid = t.submission AND f.filename <> :folder))",
            ['assignment' => $assign->get_instance()->id, 'contextid' => $assign->get_context()->id,
                'component' => tour_manager::COMPONENT, 'area' => tour_manager::FILEAREA, 'folder' => '.']
        );
        $count = 0;
        $comesback = true;
        foreach ($rows as $row) {
            $submission = $DB->get_record('assign_submission', ['id' => $row->submission]);
            $missing = self::missing($assign->get_context(), (int)$row->submission, tour_manager::scenes($row));
            if (!$missing || !$submission || !tour_manager::can_view($assign, $submission)) {
                continue;
            }
            $count++;
            // Whether each file is known by its content, so that heal() finds it: not after a restore before 2026122500.
            $known = array_filter(self::decode($row->lostfiles));
            $comesback = $comesback && !array_diff_key($missing, $known);
        }
        if (!$count) {
            return '';
        }
        $text = get_string('losttours', tour_manager::COMPONENT, (object)[
            'count' => $count,
            'setting' => get_string('rootsettingfiles', 'backup'),
        ]);
        return $comesback ? $text . ' ' . get_string('lostfixhere', tour_manager::COMPONENT) : $text;
    }

    /**
     * Whether it is worth looking for each file of a tour: a restore noted lost ones, or it has photos and no file at all
     * (restored before that was noted). For lists of many tours.
     *
     * @param \assign $assign The assignment.
     * @param \stdClass|null $row The tour row.
     * @return bool
     */
    public static function may_lack(\assign $assign, ?\stdClass $row): bool {
        return $row && (!empty($row->lostfiles) || (int)$row->numphotos > 0 && get_file_storage()->is_area_empty(
            $assign->get_context()->id,
            tour_manager::COMPONENT,
            tour_manager::FILEAREA,
            (int)$row->submission
        ));
    }

    /**
     * Put back what is on this site again: files with the same bytes among the plugin's own files.
     *
     * A restore calls it for every tour, as its files may be the ones another tour lost. So a tour that cannot be put right
     * stops neither the others nor the restore, which may be of another course.
     */
    public static function heal(): void {
        global $DB;
        foreach ($DB->get_records_select(tour_manager::TABLE, 'lostfiles IS NOT NULL') as $row) {
            try {
                $cm = get_coursemodule_from_instance('assign', (int)$row->assignment);
                $context = $cm ? \context_module::instance($cm->id, IGNORE_MISSING) : false;
                if ($context) {
                    self::heal_tour($row, $context);
                }
            } catch (\Throwable $e) {
                debugging("The lost files of tour {$row->id} were not looked for: " . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
    }

    /**
     * Put back the files of one tour that are on this site again.
     *
     * @param \stdClass $row The tour row.
     * @param \context_module $context The assignment's context.
     */
    private static function heal_tour(\stdClass $row, \context_module $context): void {
        global $DB;
        $fs = get_file_storage();
        $files = self::decode($row->lostfiles);
        $used = self::numbers(tour_manager::scenes($row));
        $left = [];
        foreach ($files as $path => $hash) {
            $cut = strrpos($path, '/') + 1;
            $place = [
                'contextid' => $context->id,
                'component' => tour_manager::COMPONENT,
                'filearea' => tour_manager::FILEAREA,
                'itemid' => (int)$row->submission,
                'filepath' => substr($path, 0, $cut),
                'filename' => substr($path, $cut),
            ];
            // Another photo has taken its place, or the file is there.
            if (!isset($used[self::number($path)]) || $fs->file_exists(...array_values($place))) {
                continue;
            }
            $same = $hash === '' ? [] : $DB->get_records('files', [
                'contenthash' => $hash,
                'component' => tour_manager::COMPONENT,
                'filearea' => tour_manager::FILEAREA,
            ], 'id ASC', '*', 0, 1);
            if (!$same) {
                $left[$path] = $hash;
                continue;
            }
            try {
                $fs->create_file_from_storedfile($place, $fs->get_file_instance(reset($same)));
            } catch (\Throwable $e) {
                // Another restore may have put it back in the same moment. If not, it stays lost, and the next one tries again.
                if (!$fs->file_exists(...array_values($place))) {
                    $left[$path] = $hash;
                    debugging("A lost file of tour {$row->id} was not put back: " . $e->getMessage(), DEBUG_DEVELOPER);
                }
            }
        }
        if (count($left) !== count($files)) {
            $DB->set_field(tour_manager::TABLE, 'lostfiles', self::encode($left), ['id' => $row->id]);
        }
    }
}
