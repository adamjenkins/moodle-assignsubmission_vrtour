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

namespace assignsubmission_vrtour;

use assignsubmission_vrtour\local\tour_manager;
use assignsubmission_vrtour\tests\tour_test_helper;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * A course backed up without its files ("Include files" off) and restored on a site that does not have them: teachers and
 * students read what is missing from a tour, and the tour is whole once a backup with files has been restored on the site.
 *
 * @package    assignsubmission_vrtour
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\backup_assignsubmission_vrtour_subplugin::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_assignsubmission_vrtour_subplugin::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\assignsubmission_vrtour\local\lost_files::class)]
final class restore_without_files_test extends \advanced_testcase {
    use tour_test_helper;

    /** @var \stdClass The student whose tour it is. */
    private \stdClass $student;

    /** @var \stdClass The teacher. */
    private \stdClass $teacher;

    /**
     * A course with one assignment and one tour in it: two photos, and a picture on a point of interest.
     *
     * @return \stdClass The course.
     */
    private function tour_course(): \stdClass {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $this->student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $assign = $this->create_tour_assign($course, ['name' => 'Our town']);
        $submission = $assign->get_user_submission($this->student->id, true);
        $photo = $this->add_upload($assign, $submission, 1, 'square.jpg', $this->jpeg(5000, 2500));
        \mod_vrroom\local\panorama::make_variants($photo);
        $this->add_upload($assign, $submission, 2, 'station.jpg', $this->jpeg(2000, 1000));
        $this->add_upload($assign, $submission, 3, 'clock.jpg', $this->jpeg(40, 40));
        tour_manager::store($assign, $submission, [
            $this->photo_scene('a', $this->ref(1, 'square.jpg'), [$this->hotspot('h1', [$this->ref(3, 'clock.jpg')])]),
            $this->photo_scene('b', $this->ref(2, 'station.jpg')),
        ]);
        return $course;
    }

    /**
     * Back a course up, with its users.
     *
     * @param \stdClass $course The course.
     * @param bool $files Whether "Include files" is on.
     * @return array [the name of the unpacked backup, the warnings in its log]
     */
    private function back_up(\stdClass $course, bool $files): array {
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            2
        );
        $bc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value(true);
        $bc->get_plan()->get_setting('files')->set_value($files);
        $bc->add_logger(new \core_backup_html_logger(\backup::LOG_WARNING));
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        // The controller is loaded again between its steps, so the logger that heard them is the one it has now.
        $logger = $bc->get_logger();
        while ($logger && !($logger instanceof \core_backup_html_logger)) {
            $logger = $logger->get_next();
        }
        $log = $logger ? $logger->get_html() : '';
        $bc->destroy();
        $folder = \restore_controller::get_tempdir_name(SITEID, 2);
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), make_backup_temp_directory($folder));
        $file->delete();
        return [$folder, $log];
    }

    /**
     * Delete a course and every file it had, from the site's file pool and its trash too: as on another site.
     *
     * @param \stdClass $course The course.
     */
    private function forget(\stdClass $course): void {
        global $CFG, $DB;
        $hashes = $DB->get_fieldset_sql(
            "SELECT DISTINCT contenthash FROM {files} WHERE component = 'assignsubmission_vrtour' AND filesize > 0"
        );
        delete_course($course, false);
        foreach ($hashes as $hash) {
            $this->assertFalse($DB->record_exists('files', ['contenthash' => $hash]), 'nothing else has this file');
            foreach (['filedir', 'trashdir'] as $pool) {
                $path = "{$CFG->dataroot}/{$pool}/" . substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . '/' . $hash;
                if (file_exists($path)) {
                    unlink($path);
                }
            }
        }
    }

    /**
     * Restore an unpacked backup into a new course, with its users.
     *
     * @param string $folder The unpacked backup.
     * @return \stdClass The course.
     */
    private function restore(string $folder): \stdClass {
        $category = \core_course_category::get_default()->id;
        $courseid = \restore_dbops::create_new_course('Restored', 'restored' . random_string(6), $category);
        $rc = new \restore_controller(
            $folder,
            $courseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            2,
            \backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $rc->get_plan()->get_setting('users')->set_value(true);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return get_course($courseid);
    }

    /**
     * The tour of a course: its assignment, the plugin in it and the student's submission.
     *
     * @param \stdClass $course The course.
     * @return array [assign, assign_submission_vrtour, submission row]
     */
    private function tour(\stdClass $course): array {
        $instances = get_fast_modinfo($course)->get_instances_of('assign');
        $assign = tour_manager::get_assign((int)reset($instances)->id);
        return [$assign, tour_manager::get_plugin($assign), $assign->get_user_submission($this->student->id, false)];
    }

    /**
     * Every file of a course's tour: path => SHA-1.
     *
     * @param \stdClass $course The course.
     * @return array
     */
    private function files(\stdClass $course): array {
        [$assign, , $submission] = $this->tour($course);
        $files = [];
        $area = get_file_storage()->get_area_files(
            $assign->get_context()->id,
            tour_manager::COMPONENT,
            tour_manager::FILEAREA,
            $submission->id,
            'filepath, filename',
            false
        );
        foreach ($area as $file) {
            $files[$file->get_filepath() . $file->get_filename()] = $file->get_contenthash();
        }
        ksort($files);
        return $files;
    }

    /**
     * The teacher reads on the assignment's page that tours lost their files and what helps, and by the tour which files.
     */
    public function test_the_teacher_reads_what_is_missing(): void {
        $course = $this->tour_course();
        [$folder] = $this->back_up($course, false);
        $this->forget($course);
        $restored = $this->restore($folder);
        $this->assertSame([], $this->files($restored), 'the photos did not come');

        $this->setUser($this->teacher);
        [, $plugin, $submission] = $this->tour($restored);
        $this->assertStringContainsString(get_string('rootsettingfiles', 'backup'), $plugin->view_header());
        $showviewlink = false;
        $summary = $plugin->view_summary($submission, $showviewlink);
        foreach (['square.jpg', 'station.jpg', 'clock.jpg'] as $name) {
            $this->assertStringContainsString($name, $summary);
        }
        $this->assertStringNotContainsString('variants', $summary);
        $tour = $plugin->view($submission);
        $this->assertStringContainsString('station.jpg', $tour);
        $this->assertStringNotContainsString('-config', $tour, 'no viewer without a photo to show');
        $this->assertStringContainsString('Point h1', $tour, 'what the student wrote can still be read');
    }

    /**
     * The student reads which photos are not there and what to do, on the assignment page, by the tour and in the editor. The
     * tour's words stay, and a new photo does not take the place kept for a lost one.
     */
    public function test_the_student_reads_what_is_missing(): void {
        global $PAGE;
        $course = $this->tour_course();
        $before = tour_manager::get_row((int)$this->tour($course)[2]->id)->scenesjson;
        [$folder] = $this->back_up($course, false);
        $this->forget($course);
        $restored = $this->restore($folder);

        $this->setUser($this->student);
        [$assign, $plugin, $submission] = $this->tour($restored);
        $this->assertSame($before, tour_manager::get_row((int)$submission->id)->scenesjson);
        $showviewlink = false;
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/assign/view.php', ['id' => $assign->get_course_module()->id, 'action' => 'viewpluginpage']);
        $editor = $plugin->view_page('edit');
        foreach ([$plugin->view_summary($submission, $showviewlink), $plugin->view($submission), $editor] as $html) {
            $this->assertStringContainsString('square.jpg', $html);
            $this->assertStringContainsString('Ask your teacher', $html);
            $this->assertStringNotContainsString(get_string('rootsettingfiles', 'backup'), $html, 'nothing about backups');
        }
        // The editor does not send them off to hand in a tour without its photos.
        $this->assertStringNotContainsString('has everything it needs', $editor);
        $this->assertStringNotContainsString('assignsubmission_vrtour-handin', $editor);
        $this->assertStringNotContainsString('Ready to hand in', $plugin->view_summary($submission, $showviewlink));
        $this->assertSame('', $plugin->view_header());
        $this->assertSame(4, tour_manager::next_upload_number($assign->get_context(), (int)$submission->id));
    }

    /**
     * A backup with files restored on the same site brings the photos back into the tour that lost them too, also when the lost
     * course has itself been backed up and restored since.
     */
    public function test_the_photos_come_back(): void {
        $course = $this->tour_course();
        $before = $this->files($course);
        $this->assertGreaterThan(3, count($before), 'the uploads and the smaller copies of a photo');
        [$without] = $this->back_up($course, false);
        [$with] = $this->back_up($course, true);
        $this->forget($course);
        $lost = $this->restore($without);
        [$again] = $this->back_up($lost, true);
        $next = $this->restore($again);
        $showviewlink = false;
        [, $plugin, $submission] = $this->tour($next);
        $this->assertStringContainsString('square.jpg', $plugin->view_summary($submission, $showviewlink), 'still known');

        $whole = $this->restore($with);
        foreach ([$whole, $lost, $next] as $restored) {
            $this->assertSame($before, $this->files($restored));
            [, $plugin, $submission] = $this->tour($restored);
            $this->assertSame('', $plugin->view_header());
            $this->assertStringNotContainsString('square.jpg', $plugin->view_summary($submission, $showviewlink));
            $this->assertStringContainsString('-config', $plugin->view($submission));
        }
    }

    /**
     * A tour that lost its files before the plugin remembered them: the same is said, without the promise that they come back
     * into this course.
     */
    public function test_lost_before_it_was_noted(): void {
        global $DB;
        $course = $this->tour_course();
        [$folder] = $this->back_up($course, false);
        $this->forget($course);
        $restored = $this->restore($folder);
        $this->setUser($this->teacher);
        [, $plugin, $submission] = $this->tour($restored);
        $this->assertStringContainsString('come back here', $plugin->view_header());
        $DB->set_field('assignsubmission_vrtour', 'lostfiles', null);
        $this->assertStringContainsString(get_string('rootsettingfiles', 'backup'), $plugin->view_header());
        $this->assertStringNotContainsString('come back here', $plugin->view_header());
        $showviewlink = false;
        $this->assertStringContainsString('square.jpg', $plugin->view_summary($submission, $showviewlink));
    }

    /**
     * A student who has put other photos in the place of the lost ones is told nothing more.
     */
    public function test_new_photos_in_their_place(): void {
        $course = $this->tour_course();
        [$folder] = $this->back_up($course, false);
        $this->forget($course);
        $restored = $this->restore($folder);
        $this->setUser($this->student);
        [$assign, $plugin, $submission] = $this->tour($restored);
        $this->add_upload($assign, $submission, 4, 'market.jpg', $this->jpeg());
        $row = tour_manager::get_row((int)$submission->id);
        $scenes = [$this->photo_scene('a', $this->ref(4, 'market.jpg'), [$this->hotspot('h1')])];
        tour_manager::save($assign, $submission, $this->document($scenes, tour_manager::revision($row)));

        $showviewlink = false;
        $this->assertStringNotContainsString('square.jpg', $plugin->view_summary($submission, $showviewlink));
        $this->assertStringContainsString('-config', $plugin->view($submission));
        $this->setUser($this->teacher);
        $this->assertSame('', $plugin->view_header());
    }

    /**
     * Another student's tour in the assignment of a course, with a photo that is not there.
     *
     * @param \stdClass $course The course.
     * @param int $number The upload number its room names.
     * @param string $lostfiles What is stored of its lost files.
     * @return array [assign, submission row]
     */
    private function lost_tour(\stdClass $course, int $number, string $lostfiles = ''): array {
        global $DB;
        [$assign] = $this->tour($course);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $submission = $assign->get_user_submission($student->id, true);
        tour_manager::store($assign, $submission, [$this->photo_scene('a', $this->ref($number, 'lost.jpg'))]);
        $DB->set_field('assignsubmission_vrtour', 'lostfiles', $lostfiles ?: null, ['submission' => $submission->id]);
        return [$assign, $submission];
    }

    /**
     * Bug: a lost file that cannot be stored, such as one whose name in an altered backup is too long, stopped every later
     * restore of an assignment with its users on the site. Now the restore goes through, and the tour's other files are put back.
     *
     * @param string $name The file's name.
     * @param bool $kept Whether the tour still names it afterwards.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused_names')]
    public function test_a_file_that_cannot_be_put_back_stops_nothing(string $name, bool $kept): void {
        global $DB;
        $course = $this->tour_course();
        $files = $this->files($course);
        [$assign, $submission] = $this->lost_tour($course, 1, json_encode([
            '/1/' . $name => $files['/2/station.jpg'],
            '/1/lost.jpg' => $files['/2/station.jpg'],
        ]));
        [$folder] = $this->back_up($this->tour_course(), true);
        $this->redirectHook(\core_files\hook\after_file_created::class, function ($hook) use ($DB): void {
            if ($hook->storedfile->get_filename() === 'refused.jpg') {
                $DB->delete_records('files', ['id' => $hook->storedfile->get_id()]);
                throw new \file_exception('storedfileproblem', 'Refused');
            }
        });

        $restored = $this->restore($folder);
        if ($kept) {
            $this->assertDebuggingCalled();
        }
        $this->assertCount(count($files), $this->files($restored));
        $photo = tour_manager::find_ref_file($assign->get_context(), (int)$submission->id, $this->ref(1, 'lost.jpg'));
        $this->assertSame($files['/2/station.jpg'], $photo?->get_contenthash());
        $left = $DB->get_field('assignsubmission_vrtour', 'lostfiles', ['submission' => $submission->id]);
        $this->assertSame($kept ? ['/1/' . $name] : [], array_keys(json_decode((string)$left, true) ?? []));
    }

    /**
     * Names of files that cannot be stored.
     *
     * @return array[]
     */
    public static function refused_names(): array {
        return [
            'longer than the database keeps' => [str_repeat('x', 300) . '.jpg', false],
            'refused by the site' => ['refused.jpg', true],
        ];
    }

    /**
     * Bug: after a restored tour whose room named a very large upload number, its student could upload nothing more.
     *
     * @param int $number The number the room names.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('large_numbers')]
    public function test_a_large_number_leaves_room_for_uploads(int $number): void {
        [$assign, $submission] = $this->lost_tour($this->tour_course(), $number);
        $next = tour_manager::next_upload_number($assign->get_context(), (int)$submission->id);
        $file = $this->add_upload($assign, $submission, $next, 'new.jpg', $this->jpeg(40, 40));
        $this->assertSame($next, tour_manager::upload_number($file));
        $this->assertNotSame($number, $next);
        // So it is when the upload itself came with the backup.
        if ($number === 999999999) {
            $this->add_upload($assign, $submission, $number, 'last.jpg', $this->jpeg(40, 40));
            $this->assertSame(2, tour_manager::next_upload_number($assign->get_context(), (int)$submission->id));
        }
    }

    /**
     * Upload numbers with none after them.
     *
     * @return array[]
     */
    public static function large_numbers(): array {
        return ['the last a folder can have' => [999999999], 'the last there is' => [PHP_INT_MAX]];
    }

    /**
     * Whoever backs up without files reads in the backup's log which assignment leaves its tours' photos behind; with files
     * nothing is said.
     */
    public function test_the_backup_says_so(): void {
        $course = $this->tour_course();
        [, $log] = $this->back_up($course, false);
        $this->assertStringContainsString('Our town', $log);
        [, $log] = $this->back_up($course, true);
        $this->assertStringNotContainsString('Our town', $log);
    }
}
