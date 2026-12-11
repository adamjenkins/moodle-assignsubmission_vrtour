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

use assignsubmission_vrtour\external\editor_load;
use assignsubmission_vrtour\external\editor_save;
use assignsubmission_vrtour\local\tour_manager;
use assignsubmission_vrtour\tests\tour_test_helper;

/**
 * Who may reach a tour by each of its URLs: the viewer page, the editor's load and the files.
 *
 * Every id a request carries (the viewer's sid, editor_load's submissionid, pluginfile's item id) is bound to the
 * assignment whose access was checked; separate groups apply as on the grading page; and nothing works while
 * an admin has disabled the plugin site-wide.
 *
 * @package    assignsubmission_vrtour
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\assignsubmission_vrtour\local\tour_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\assign_submission_vrtour::class)]
#[\PHPUnit\Framework\Attributes\CoversFunction('assignsubmission_vrtour_pluginfile')]
final class access_test extends \advanced_testcase {
    use tour_test_helper;

    /** @var string The last refusal of can_load() or can_open(), for failure messages. */
    private string $lasterror = '';

    /**
     * Load and require lib.php for the pluginfile callback.
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        parent::setUpBeforeClass();
        require_once($CFG->dirroot . '/mod/assign/submission/vrtour/lib.php');
    }

    /**
     * Open a submission's tour in the viewer page, as the current user.
     *
     * @param \assign $assign The assignment of the URL (its cmid).
     * @param int $sid The submission id in the URL.
     */
    private function open_viewer(\assign $assign, int $sid): void {
        $_GET['sid'] = $sid;
        try {
            // A fresh assign, as view.php builds one per request.
            $fresh = tour_manager::get_assign((int)$assign->get_course_module()->id);
            $fresh->get_submission_plugin_by_type('vrtour')->view_page('view');
        } finally {
            unset($_GET['sid']);
        }
    }

    /**
     * Whether pluginfile refuses a submission's photo through an assignment's context, as the current user.
     *
     * Only refusals are asked of pluginfile itself: a file it allows is really sent, which closes PHPUnit's output
     * buffers (core's own pluginfile tests ask only for refusals too). What it allows is tour_manager::can_view()
     * after the plugin check, which the allowed cases assert through file_allowed().
     *
     * @param \assign $assign The assignment of the URL (its context).
     * @param int $itemid The item id in the URL (a submission id).
     * @return bool Whether it refused, sending nothing.
     */
    private function file_refused(\assign $assign, int $itemid): bool {
        [$course, $cm] = get_course_and_cm_from_cmid($assign->get_course_module()->id, 'assign');
        ob_start();
        try {
            $result = assignsubmission_vrtour_pluginfile(
                $course,
                $cm,
                $assign->get_context(),
                'tour',
                [$itemid, '1', 'room.jpg'],
                false,
                ['dontdie' => true]
            );
        } finally {
            $output = ob_get_clean();
        }
        return $result === false && $output === '';
    }

    /**
     * Whether pluginfile's checks let the current user have a submission's files.
     *
     * @param \assign $assign The assignment of the URL.
     * @param int $itemid The submission id.
     * @return bool
     */
    private function file_allowed(\assign $assign, int $itemid): bool {
        global $DB;
        $fresh = tour_manager::get_assign((int)$assign->get_course_module()->id);
        tour_manager::get_plugin($fresh);
        return tour_manager::can_view($fresh, $DB->get_record('assign_submission', ['id' => $itemid], '*', MUST_EXIST));
    }

    /**
     * Whether editor_load lets the current user load a submission.
     *
     * @param \assign $assign The assignment of the request (its cmid).
     * @param int $submissionid The submission id in the request.
     * @return bool
     */
    private function can_load(\assign $assign, int $submissionid): bool {
        global $PAGE;
        $this->lasterror = '';
        // A fresh page, as each web service request has: the viewer checks before this one start output.
        $PAGE = new \moodle_page();
        try {
            editor_load::execute((int)$assign->get_course_module()->id, $submissionid);
            return true;
        } catch (\moodle_exception $e) {
            $this->lasterror = $e->errorcode . ': ' . $e->getMessage();
            return false;
        }
    }

    /**
     * Whether the viewer page opens a submission for the current user.
     *
     * @param \assign $assign The assignment of the URL.
     * @param int $sid The submission id in the URL.
     * @return bool
     */
    private function can_open(\assign $assign, int $sid): bool {
        global $PAGE;
        $this->lasterror = '';
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/assign/view.php', ['id' => $assign->get_course_module()->id]);
        try {
            $this->open_viewer($assign, $sid);
            return true;
        } catch (\moodle_exception $e) {
            $this->lasterror = $e->errorcode . ': ' . $e->getMessage();
            return false;
        }
    }

    /**
     * Separate groups: a non-editing teacher of Group A is refused Group B's tour by every URL, and keeps
     * Group A's; an editing teacher (all groups) keeps both.
     */
    public function test_separate_groups_apply_to_every_url(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $groupa = $generator->create_group(['courseid' => $course->id]);
        $groupb = $generator->create_group(['courseid' => $course->id]);
        $ta = $generator->create_and_enrol($course, 'teacher');
        $editing = $generator->create_and_enrol($course, 'editingteacher');
        $studenta = $generator->create_and_enrol($course, 'student');
        $studentb = $generator->create_and_enrol($course, 'student');
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $ta->id]);
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $studenta->id]);
        $generator->create_group_member(['groupid' => $groupb->id, 'userid' => $studentb->id]);
        $assign = $this->create_tour_assign($course);

        $this->setUser($studenta);
        $suba = $this->give_tour($assign, $studenta);
        $this->setUser($studentb);
        $subb = $this->give_tour($assign, $studentb);

        $this->setUser($ta);
        $this->assertFalse($this->can_open($assign, (int)$subb->id), 'viewer: Group B for a Group A teacher');
        $this->assertFalse($this->can_load($assign, (int)$subb->id), 'editor_load: Group B for a Group A teacher');
        $this->assertTrue($this->file_refused($assign, (int)$subb->id), 'pluginfile: Group B for a Group A teacher');
        $this->assertTrue($this->can_open($assign, (int)$suba->id), 'viewer: own group; ' . $this->lasterror);
        $this->assertTrue($this->can_load($assign, (int)$suba->id), 'editor_load: own group; ' . $this->lasterror);
        $this->assertTrue($this->file_allowed($assign, (int)$suba->id), 'pluginfile: own group');

        $this->setUser($editing);
        $this->assertTrue($this->can_open($assign, (int)$subb->id), 'viewer: all groups; ' . $this->lasterror);
        $this->assertTrue($this->can_load($assign, (int)$subb->id), 'editor_load: all groups; ' . $this->lasterror);
        $this->assertTrue($this->file_allowed($assign, (int)$subb->id), 'pluginfile: all groups');

        // A student (no access to all groups) still opens their own tour.
        $this->setUser($studentb);
        $this->assertTrue($this->can_open($assign, (int)$subb->id), 'viewer: own tour');
        $this->assertTrue($this->file_allowed($assign, (int)$subb->id), 'pluginfile: own tour');
    }

    /**
     * One id from another course, by each URL: a teacher of course 1 asks for a course 2 submission through
     * course 1's assignment (the ids are real; only the binding stops them).
     */
    public function test_ids_from_another_course(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course1 = $generator->create_course();
        $course2 = $generator->create_course();
        $teacher = $generator->create_and_enrol($course1, 'editingteacher');
        $student2 = $generator->create_and_enrol($course2, 'student');
        $assign1 = $this->create_tour_assign($course1);
        $assign2 = $this->create_tour_assign($course2);
        $this->setUser($student2);
        $other = $this->give_tour($assign2, $student2);

        $this->setUser($teacher);
        $this->assertFalse($this->can_open($assign1, (int)$other->id), 'viewer sid');
        $this->assertFalse($this->can_load($assign1, (int)$other->id), 'editor_load submissionid');
        $this->assertTrue($this->file_refused($assign1, (int)$other->id), 'pluginfile item id');
    }

    /**
     * With the plugin disabled site-wide, every way in refuses, even in an assignment that had it on.
     */
    public function test_disabled_site_wide(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $student = $generator->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course);
        $this->setUser($student);
        $submission = $this->give_tour($assign, $student);
        $revision = tour_manager::revision(tour_manager::get_row((int)$submission->id));

        set_config('disabled', 1, 'assignsubmission_vrtour');
        $cmid = (int)$assign->get_course_module()->id;

        $this->assertFalse($this->can_load($assign, 0), 'editor_load');
        try {
            editor_save::execute($cmid, $this->document([], $revision));
            $this->fail('editor_save worked with the plugin disabled');
        } catch (\moodle_exception $e) {
            $this->assertSame('errornotenabled', $e->errorcode);
        }
        $this->assertFalse($this->can_open($assign, (int)$submission->id), 'viewer');
        $this->assertTrue($this->file_refused($assign, (int)$submission->id), 'pluginfile');
        $this->assertCount(1, tour_manager::scenes(tour_manager::get_row((int)$submission->id)));
    }
}
