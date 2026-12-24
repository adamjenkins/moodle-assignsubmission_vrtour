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

/**
 * Restore of the virtual tour submission plugin.
 *
 * @package    assignsubmission_vrtour
 * @copyright  2012 NetSpot {@link http://www.netspot.com.au}
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use assignsubmission_vrtour\local\lost_files;

/**
 * Restores the tour row of each submission and the files of its 'tour' area.
 *
 * The rooms name their files by upload number inside the submission's own area, never by id, so
 * the stored JSON needs no remapping.
 *
 * @package    assignsubmission_vrtour
 * @copyright  2012 NetSpot {@link http://www.netspot.com.au}
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_assignsubmission_vrtour_subplugin extends restore_subplugin {
    /** @var bool Whether a tour of the assignment came without its files. */
    private bool $lost = false;

    /**
     * The paths handled at submission level.
     *
     * @return array
     */
    protected function define_submission_subplugin_structure() {
        $paths = [];
        $elename = $this->get_namefor('submission');
        $elepath = $this->get_pathfor('/submission_vrtour');
        $paths[] = new restore_path_element($elename, $elepath);
        return $paths;
    }

    /**
     * Restore one submission_vrtour element.
     *
     * @param array $data The element.
     * @return void
     */
    public function process_assignsubmission_vrtour_submission($data) {
        global $DB;

        $data = (object)$data;
        $data->assignment = $this->get_new_parentid('assign');
        $oldsubmissionid = $data->submission;
        // The mapping is set by the assign restore when a submission node is processed.
        $data->submission = $this->get_mappingid('submission', $data->submission);
        if (!$data->submission) {
            return;
        }
        // The backup file is untrusted: a tour that breaks the editor's rules is restored empty, keys a tour never
        // holds are left out, and the counts are taken from the rooms, never from the file.
        $scenes = \assignsubmission_vrtour\local\tour_manager::restorable_scenes((string)($data->scenesjson ?? '')) ?? [];
        $json = \assignsubmission_vrtour\local\tour_manager::encode($scenes);
        [$data->numphotos, $data->numpoints] = \assignsubmission_vrtour\local\tour_manager::counts($scenes);
        $data->scenesjson = $json;
        $data->revision = sha1($json);
        $data->lostfiles = lost_files::encode(lost_files::decode($data->lostfiles ?? null));

        $data->id = $DB->insert_record('assignsubmission_vrtour', $data);

        $this->add_related_files('assignsubmission_vrtour', 'tour', 'submission', null, $oldsubmissionid);
        $this->note_lost_files($data, (int)$oldsubmissionid, $scenes);
    }

    /**
     * Remember what the files of a tour were that did not come: the backup lists each file with its SHA-1, also without
     * "Include files".
     *
     * @param stdClass $row The restored tour row.
     * @param int $oldsubmissionid Its submission in the backup.
     * @param array $scenes The tour's rooms.
     * @return void
     */
    protected function note_lost_files(stdClass $row, int $oldsubmissionid, array $scenes): void {
        global $DB;
        $context = context::instance_by_id($this->task->get_contextid());
        $missing = lost_files::missing($context, (int)$row->submission, $scenes);
        // One a backup did not list, or listed without its SHA-1: known by its name only.
        $lost = lost_files::decode($row->lostfiles) + array_fill_keys(array_keys($missing), '');
        $listed = $DB->get_recordset('backup_files_temp', [
            'backupid' => $this->get_restoreid(),
            'contextid' => $this->task->get_old_contextid(),
            'component' => 'assignsubmission_vrtour',
            'filearea' => 'tour',
            'itemid' => $oldsubmissionid,
        ], '', 'id, info');
        foreach ($listed as $record) {
            $file = (object)backup_controller_dbops::decode_backup_temp_info($record->info);
            if ($file->filename === '.') {
                continue;
            }
            $there = get_file_storage()->file_exists(
                $context->id,
                'assignsubmission_vrtour',
                'tour',
                (int)$row->submission,
                $file->filepath,
                $file->filename
            );
            if (!$there) {
                $lost[$file->filepath . $file->filename] = (string)($file->contenthash ?? '');
            }
        }
        $listed->close();
        $json = $missing ? lost_files::encode(lost_files::decode(lost_files::encode($lost))) : null;
        $DB->set_field('assignsubmission_vrtour', 'lostfiles', $json, ['id' => $row->id]);
        $this->lost = $this->lost || $missing;
    }

    /**
     * Once every tour of the assignment is restored: put back what is on this site, here and in the tours that lost the same
     * files before, and say in the log what did not come.
     *
     * @return void
     */
    protected function after_execute_submission() {
        global $DB;
        lost_files::heal();
        if ($this->lost) {
            $name = $DB->get_field('assign', 'name', ['id' => $this->task->get_activityid()]);
            $this->log(get_string('restoredwithoutfiles', 'assignsubmission_vrtour', $name), backup::LOG_WARNING);
        }
    }
}
