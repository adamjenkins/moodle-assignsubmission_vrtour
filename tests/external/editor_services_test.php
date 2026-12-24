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

namespace assignsubmission_vrtour\external;

use assignsubmission_vrtour\local\tour_manager;
use assignsubmission_vrtour\tests\tour_test_helper;
use core_external\external_api;

/**
 * Tests of the tour editor's web services: who may load and save, what a save refuses, and conflicts.
 *
 * @package    assignsubmission_vrtour
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\assignsubmission_vrtour\external\editor_load::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\assignsubmission_vrtour\external\editor_save::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\assignsubmission_vrtour\local\tour_manager::class)]
final class editor_services_test extends \advanced_testcase {
    use tour_test_helper;

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \assign The assignment. */
    private \assign $assign;

    /** @var int Its course module id. */
    private int $cmid;

    /** @var \stdClass A student. */
    private \stdClass $student;

    /** @var \stdClass Another student. */
    private \stdClass $other;

    /** @var \stdClass A teacher. */
    private \stdClass $teacher;

    /**
     * An assignment with two students and a teacher.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->assign = $this->create_tour_assign($this->course, ['assignsubmission_vrtour_allowvideo' => 0]);
        $this->cmid = (int)$this->assign->get_course_module()->id;
    }

    /**
     * Load as the current user.
     *
     * @param int $submissionid Submission to view, 0 for my own.
     * @return array The decoded result.
     */
    private function load(int $submissionid = 0): array {
        $result = editor_load::execute($this->cmid, $submissionid);
        $result = external_api::clean_returnvalue(editor_load::execute_returns(), $result);
        return [
            'document' => json_decode($result['documentjson'], true),
            'assets' => json_decode($result['assetsjson'], true),
            'info' => json_decode($result['infojson'], true),
            'presets' => json_decode($result['presetsjson'], true),
            'questions' => json_decode($result['questionsjson'], true),
        ];
    }

    /**
     * Save as the current user.
     *
     * @param array $scenes The rooms.
     * @param string $revision The revision loaded.
     * @return array The result.
     */
    private function save(array $scenes, string $revision): array {
        $result = editor_save::execute($this->cmid, $this->document($scenes, $revision));
        return external_api::clean_returnvalue(editor_save::execute_returns(), $result);
    }

    /**
     * A student loads an empty tour, uploads a photo, saves a room with a point and loads it back.
     */
    public function test_load_and_save_own_tour(): void {
        $this->setUser($this->student);
        $loaded = $this->load();
        $this->assertSame('vrroom-editdoc/1', $loaded['document']['schema']);
        $this->assertSame('vrtour', $loaded['document']['template']);
        $this->assertSame([], $loaded['document']['scenes']);
        $this->assertSame([], $loaded['assets']);
        $this->assertSame([], $loaded['presets']);
        $this->assertSame([], $loaded['questions']);
        $this->assertFalse($loaded['info']['features']['logic']);
        $this->assertFalse($loaded['info']['features']['questions']);
        // Video is not allowed in this assignment: the editor offers audio objects only.
        $this->assertSame(['hotspot', 'portal', 'image', 'text', 'audio'], $loaded['info']['features']['kinds']);
        $this->assertSame(10, $loaded['info']['maxscenes']);
        $this->assertArrayHasKey('maxwidth', $loaded['info']['panorama']);
        // The options mod_vrroom's editor reads for a tour: photo only, an empty-state panel, live
        // requirements and an exit back through the plugin's done page.
        $this->assertTrue($loaded['info']['features']['photoonly']);
        $this->assertSame(get_string('emptystatetitle', 'assignsubmission_vrtour'), $loaded['info']['emptystate']['title']);
        $this->assertSame([
            ['kind' => 'scenes', 'label' => get_string('requirementphotos', 'assignsubmission_vrtour'), 'max' => 10],
            ['kind' => 'pointsofinterest', 'label' => get_string('requirementpoints', 'assignsubmission_vrtour'), 'min' => 1],
            // Shown while editing: how many photos a visitor can reach by links from the start (mod_vrroom counts it).
            ['kind' => 'reachable', 'label' => get_string('requirementphotos', 'assignsubmission_vrtour')],
        ], $loaded['info']['requirements']);
        $this->assertSame(tour_manager::done_url($this->cmid)->out(false), $loaded['info']['exit']['url']);
        // The tour's own words for the editor's labels.
        $this->assertSame(get_string('label_editorscenes', 'assignsubmission_vrtour'), $loaded['info']['labels']['editorscenes']);
        $this->assertSame(tour_manager::EDITOR_LABELS, array_keys($loaded['info']['labels']));

        // The load created no submission; the first upload would.
        $submission = $this->assign->get_user_submission($this->student->id, true);
        $this->add_upload($this->assign, $submission, 1, 'room.jpg', $this->jpeg());
        $this->add_upload($this->assign, $submission, 2, 'unused.jpg', $this->jpeg());
        $scene = $this->photo_scene('a1', $this->ref(1, 'room.jpg'), [$this->hotspot('h1')]);
        $result = $this->save([$scene], $loaded['document']['revision']);
        $this->assertTrue($result['scenesupdated']);

        $again = $this->load();
        $this->assertSame($result['revision'], $again['document']['revision']);
        $this->assertCount(1, $again['document']['scenes']);
        // The unused upload was deleted by the save; the photo is listed and marked as a 360° photo.
        $this->assertCount(1, $again['assets']);
        $this->assertSame(1, $again['assets'][0]['itemid']);
        $this->assertSame('/', $again['assets'][0]['filepath']);
        $this->assertTrue($again['assets'][0]['panorama']);
        $this->assertNotEmpty($again['assets'][0]['thumburl']);
        // A photo with a phone-sized copy lists it where VR room's photo panel looks for its picture.
        // The test photo is far narrower than a phone-sized copy, so it gets no copy and is its own small picture.
        $this->assertSame($again['assets'][0]['url'], $again['assets'][0]['thumburl']);
        $this->assertSame($again['assets'][0]['url'], $again['assets'][0]['variants']['mobile']);
        $row = tour_manager::get_row((int)$submission->id);
        $this->assertSame(1, (int)$row->numphotos);
        $this->assertSame(1, (int)$row->numpoints);
    }

    /**
     * Loading the editor (a read service) creates no submission; the first save does.
     */
    public function test_load_creates_no_submission(): void {
        global $DB;
        $this->setUser($this->student);
        $instance = (int)$this->assign->get_instance()->id;
        $loaded = $this->load();
        $this->assertSame(0, $loaded['info']['submissionid']);
        $this->assertSame('', $loaded['info']['viewurl']);
        $this->assertSame([], $loaded['document']['scenes']);
        $this->assertSame([], $loaded['assets']);
        $this->assertFalse($DB->record_exists('assign_submission', ['assignment' => $instance, 'userid' => $this->student->id]));
        $this->assertNull(tour_manager::existing_editable_submission($this->assign));

        // An empty save from that load is a write: it creates the submission and the tour row.
        $this->save([], $loaded['document']['revision']);
        $submission = $this->assign->get_user_submission($this->student->id, false);
        $this->assertNotEmpty($submission);
        $this->assertNotNull(tour_manager::get_row((int)$submission->id));
        $again = $this->load();
        $this->assertSame((int)$submission->id, $again['info']['submissionid']);
        $this->assertNotSame('', $again['info']['viewurl']);
    }

    /**
     * A student can neither load nor save another student's tour; a teacher can load it read-only and never save.
     */
    public function test_ownership(): void {
        $this->setUser($this->other);
        $othersubmission = $this->give_tour($this->assign, $this->other, 1);

        $this->setUser($this->student);
        try {
            $this->load((int)$othersubmission->id);
            $this->fail('A student loaded another student\'s tour');
        } catch (\required_capability_exception $e) {
            // Graders only.
            $this->addToAssertionCount(1);
        }
        // The student's save always goes to their own submission, never the other's.
        $own = $this->load();
        $this->save([], $own['document']['revision']);
        $this->assertCount(1, tour_manager::scenes(tour_manager::get_row((int)$othersubmission->id)));

        $this->setUser($this->teacher);
        $viewed = $this->load((int)$othersubmission->id);
        $this->assertTrue($viewed['info']['readonly']);
        $this->assertCount(1, $viewed['document']['scenes']);
        $this->expectException(\moodle_exception::class);
        $this->save([], $viewed['document']['revision']);
    }

    /**
     * A save keeps only what a tour can hold; anything else VR room's viewer would act on is left out.
     */
    public function test_save_drops_what_a_tour_never_holds(): void {
        $this->setUser($this->student);
        $submission = $this->assign->get_user_submission($this->student->id, true);
        $this->add_upload($this->assign, $submission, 1, 'room.jpg', $this->jpeg());
        $good = $this->photo_scene('a1', $this->ref(1, 'room.jpg'), [$this->hotspot('h1')]);
        $bad = $this->with_foreign_keys($good);
        unset($bad['environment']['ambient']);
        $this->save([$bad], $this->load()['document']['revision']);
        $row = tour_manager::get_row((int)$submission->id);
        $this->assertSame(json_encode([$good], JSON_UNESCAPED_SLASHES), $row->scenesjson);
    }

    /**
     * A sound from an address is never stored with a photo: a tour plays only its own files.
     *
     * Up to VR room 0.2.8 the save is refused; from 0.2.9 on VR room takes the sound out before the tour is checked.
     */
    public function test_save_never_stores_a_sound_from_an_address(): void {
        $this->setUser($this->student);
        $submission = $this->assign->get_user_submission($this->student->id, true);
        $this->add_upload($this->assign, $submission, 1, 'room.jpg', $this->jpeg());
        $good = $this->photo_scene('a1', $this->ref(1, 'room.jpg'), [$this->hotspot('h1')]);
        $bad = $good;
        $bad['environment']['ambient'] = ['url' => 'https://evil.example/ambient.mp3'];
        $refused = null;
        try {
            $this->save([$bad], $this->load()['document']['revision']);
        } catch (\moodle_exception $e) {
            $refused = $e;
        }
        $row = tour_manager::get_row((int)$submission->id);
        if ($refused) {
            $this->assertSame('errorinvalid', $refused->errorcode);
            $this->assertNull($row);
        } else {
            $this->assertSame(json_encode([$good], JSON_UNESCAPED_SLASHES), $row->scenesjson);
        }
    }

    /**
     * The tour's own check refuses a photo that asks for a sound from an address, whatever VR room takes out before it.
     */
    public function test_validate_refuses_a_sound_from_an_address(): void {
        $this->setUser($this->student);
        $submission = $this->assign->get_user_submission($this->student->id, true);
        $this->add_upload($this->assign, $submission, 1, 'room.jpg', $this->jpeg());
        $scene = $this->photo_scene('a1', $this->ref(1, 'room.jpg'), [$this->hotspot('h1')]);
        tour_manager::validate($this->assign, (int)$submission->id, [$scene]);
        $scene['environment']['ambient'] = ['url' => 'https://evil.example/ambient.mp3'];
        try {
            tour_manager::validate($this->assign, (int)$submission->id, [$scene]);
            $this->fail('The sound was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorinvalid', $e->errorcode);
            $this->assertStringContainsString(
                get_string('errorsound', 'assignsubmission_vrtour', 'Photo a1'),
                $e->getMessage()
            );
        }
    }

    /**
     * A tour stored before saves were cleaned reaches neither the viewer nor the editor (a grader's too) with
     * anything a tour never holds, and a student's hostile texts reach the viewer harmless.
     */
    public function test_stored_tour_is_cleaned_when_read(): void {
        global $DB;
        $this->setUser($this->student);
        $submission = $this->give_tour($this->assign, $this->student, 1);
        $point = $this->hotspot('h1');
        $point['name'] = '</script><script>alert(1)</script>Whale';
        $point['content']['title'] = '<img src=x onerror=alert(2)>Whale';
        $point['content']['text'] = '<p onclick="alert(3)">Big</p><script>alert(4)</script>'
            . '<a href="javascript:alert(5)">more</a>';
        $link = $this->hotspot('h2');
        $link['content']['text'] = '[more](javascript:alert(6))';
        $link['content']['textformat'] = (string)FORMAT_MARKDOWN;
        $scene = $this->with_foreign_keys($this->photo_scene('a1', $this->ref(1, 'room.jpg'), [$point, $link]));
        // A photo that is gone: nothing gives its reference a real address.
        $gone = $this->with_foreign_keys($this->photo_scene('a2', $this->ref(9, 'gone.jpg'), [$this->hotspot('h3')]));
        $DB->set_field(tour_manager::TABLE, 'scenesjson', json_encode([$scene, $gone]), ['submission' => $submission->id]);

        $this->setUser($this->teacher);
        $config = tour_manager::viewer_config($this->assign, $submission);
        foreach ($config['scenes'] as $shown) {
            $this->assertArrayNotHasKey('characters', $shown);
            $this->assertArrayNotHasKey('ambient', $shown['environment']);
        }
        $this->assertStringNotContainsString('evil.example', json_encode($config));
        [$first, $second] = $config['scenes'][0]['interactables'];
        $this->assertStringNotContainsString('<', $first['name'] . $first['content']['title']);
        $this->assertStringContainsString('Big', $first['content']['html']);
        foreach (['onclick', '<script', 'javascript:'] as $hostile) {
            $this->assertStringNotContainsString($hostile, $first['content']['html']);
        }
        $this->assertStringNotContainsString('javascript:', $second['content']['html']);

        $document = $this->load((int)$submission->id)['document'];
        $this->assertCount(2, $document['scenes']);
        $this->assertStringNotContainsString('evil.example', json_encode($document));
    }

    /**
     * Saves are refused for a room that is not a 360° photo, a file of someone else, a kind of media
     * the teacher does not allow, and too many photos.
     *
     * @param string $case Which bad tour.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused_provider')]
    public function test_validation_failures(string $case): void {
        $this->setUser($this->other);
        $othersubmission = $this->give_tour($this->assign, $this->other, 1);
        $this->setUser($this->student);
        $loaded = $this->load();
        // The load created no submission; the first upload would.
        $submission = $this->assign->get_user_submission($this->student->id, true);
        $this->add_upload($this->assign, $submission, 1, 'room.jpg', $this->jpeg());
        $this->add_upload($this->assign, $submission, 2, 'clip.mp4', 'not really a video');
        $this->add_upload($this->assign, $submission, 3, 'small.jpg', $this->jpeg(800, 400));
        $good = $this->photo_scene('a1', $this->ref(1, 'room.jpg'), [$this->hotspot('h1')]);

        switch ($case) {
            case 'notphoto':
                $scene = $good;
                $scene['environment'] = ['type' => 'preset', 'preset' => 'gallery'];
                $scene['spawn'][0]['position'] = [0, 0, 0];
                unset($scene['interactables'][0]['placement']);
                $scenes = [$scene];
                break;
            case 'foreignref':
                // Upload 9 exists only in the other student's submission: it must not be reachable.
                $this->add_upload($this->assign, $othersubmission, 9, 'room.jpg', $this->jpeg());
                $scenes = [$this->photo_scene('a1', $this->ref(9, 'room.jpg'))];
                break;
            case 'videonotallowed':
                $video = [
                    'id' => 'v1',
                    'kind' => 'media',
                    'media' => 'video',
                    'name' => 'Clip',
                    'file' => $this->ref(2, 'clip.mp4'),
                    'placement' => ['yaw' => 0, 'pitch' => 0],
                    'position' => [0, 1.6, -4],
                ];
                $scenes = [$this->photo_scene('a1', $this->ref(1, 'room.jpg'), [$video])];
                break;
            case 'videoinpanel':
                $point = $this->hotspot('h1', [$this->ref(2, 'clip.mp4')]);
                $scenes = [$this->photo_scene('a1', $this->ref(1, 'room.jpg'), [$point])];
                break;
            case 'toosmall':
                $scenes = [$this->photo_scene('a1', $this->ref(3, 'small.jpg'))];
                break;
            case 'toomany':
                $scenes = [];
                for ($i = 1; $i <= 11; $i++) {
                    $scenes[] = $this->photo_scene('a' . $i, $this->ref(1, 'room.jpg'));
                }
                break;
            default:
                $scenes = [$good];
        }

        try {
            $this->save($scenes, $loaded['document']['revision']);
            $this->fail('The tour was saved: ' . $case);
        } catch (\moodle_exception $e) {
            $this->assertSame('errorinvalid', $e->errorcode, $case . ': ' . $e->getMessage());
        }
        $this->assertNull(tour_manager::get_row((int)$submission->id));
    }

    /**
     * The bad tours of test_validation_failures.
     *
     * @return array
     */
    public static function refused_provider(): array {
        return [
            'a room that is not a 360° photo' => ['notphoto'],
            'a file of another submission' => ['foreignref'],
            'a video object when video is not allowed' => ['videonotallowed'],
            'a video in a panel when video is not allowed' => ['videoinpanel'],
            'a photo narrower than the site allows' => ['toosmall'],
            'more photos than allowed' => ['toomany'],
        ];
    }

    /**
     * A save from a revision that is no longer the stored one is refused.
     */
    public function test_revision_conflict(): void {
        $this->setUser($this->student);
        $loaded = $this->load();
        // The load created no submission; the first upload would.
        $submission = $this->assign->get_user_submission($this->student->id, true);
        $this->add_upload($this->assign, $submission, 1, 'room.jpg', $this->jpeg());
        $scene = $this->photo_scene('a1', $this->ref(1, 'room.jpg'));
        $this->save([$scene], $loaded['document']['revision']);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errorconflict', 'assignsubmission_vrtour'));
        $this->save([$scene], $loaded['document']['revision']);
    }

    /**
     * Without drafts, an editor save of a submitted tour keeps to the submit rules, moves the
     * submission's time (so a change after the due date shows as late) and is logged.
     */
    public function test_save_of_submitted_tour_without_drafts(): void {
        global $DB;

        $assign = $this->create_tour_assign($this->course, [
            'submissiondrafts' => 0,
            'assignsubmission_vrtour_minpoints' => 2,
            'duedate' => time() - DAYSECS,
            'cutoffdate' => time() + DAYSECS,
        ]);
        $cmid = (int)$assign->get_course_module()->id;
        $this->setUser($this->student);
        $submission = $this->give_tour($assign, $this->student, 2);
        $ontime = time() - 2 * DAYSECS;
        $DB->update_record('assign_submission', (object)[
            'id' => $submission->id,
            'status' => ASSIGN_SUBMISSION_STATUS_SUBMITTED,
            'timemodified' => $ontime,
        ]);
        $ref = $this->ref(1, 'room.jpg');
        $revision = tour_manager::revision(tour_manager::get_row((int)$submission->id));

        // Too few points, or no photo at all, is refused and nothing changes.
        $refused = [
            [[$this->photo_scene('s1', $ref, [$this->hotspot('h1')])], 'errorminpoints', (object)['min' => 2, 'count' => 1]],
            [[], 'errornophoto', null],
        ];
        foreach ($refused as [$scenes, $string, $a]) {
            try {
                editor_save::execute($cmid, $this->document($scenes, $revision));
                $this->fail('A submitted tour was saved below the submit rules: ' . $string);
            } catch (\moodle_exception $e) {
                $this->assertSame('errorinvalid', $e->errorcode);
                $this->assertStringContainsString(get_string($string, 'assignsubmission_vrtour', $a), $e->getMessage());
            }
            $this->assertSame($revision, tour_manager::revision(tour_manager::get_row((int)$submission->id)));
        }
        $this->assertEquals($ontime, $DB->get_field('assign_submission', 'timemodified', ['id' => $submission->id]));

        // A tour that keeps to the rules is saved, and the submission records the change.
        $sink = $this->redirectEvents();
        $before = time();
        $scenes = [$this->photo_scene('s1', $ref, [$this->hotspot('h1'), $this->hotspot('h2'), $this->hotspot('h3')])];
        editor_save::execute($cmid, $this->document($scenes, $revision));
        $events = $sink->get_events();
        $sink->close();

        $record = $DB->get_record('assign_submission', ['id' => $submission->id], '*', MUST_EXIST);
        $this->assertGreaterThanOrEqual($before, (int)$record->timemodified);
        $this->assertGreaterThan((int)$assign->get_instance()->duedate, (int)$record->timemodified);
        $this->assertSame(ASSIGN_SUBMISSION_STATUS_SUBMITTED, $record->status);
        $classes = array_map(fn($event) => get_class($event), $events);
        $this->assertContains(\assignsubmission_vrtour\event\submission_updated::class, $classes);
        $this->assertContains(\mod_assign\event\assessable_submitted::class, $classes);
    }

    /**
     * With drafts, an editor save of a draft leaves the submission row to the submission form, as before.
     */
    public function test_save_of_draft_leaves_submission(): void {
        global $DB;

        $this->setUser($this->student);
        $submission = $this->give_tour($this->assign, $this->student, 1);
        $DB->update_record('assign_submission', (object)[
            'id' => $submission->id,
            'status' => ASSIGN_SUBMISSION_STATUS_DRAFT,
            'timemodified' => 1000,
        ]);
        $revision = tour_manager::revision(tour_manager::get_row((int)$submission->id));
        $this->save([], $revision);
        $this->assertEquals(1000, $DB->get_field('assign_submission', 'timemodified', ['id' => $submission->id]));
    }

    /**
     * With drafts, the first save that holds a photo turns a new or reopened submission into a draft,
     * so the student and the grading table no longer say "No submission"; an empty save does not.
     */
    public function test_save_with_a_photo_makes_a_draft(): void {
        global $DB;

        $this->setUser($this->student);
        $loaded = $this->load();
        $submission = $this->assign->get_user_submission($this->student->id, true);
        $this->assertSame(ASSIGN_SUBMISSION_STATUS_NEW, $submission->status);

        // An empty tour is no submission yet.
        $result = $this->save([], $loaded['document']['revision']);
        $this->assertSame(ASSIGN_SUBMISSION_STATUS_NEW, $DB->get_field('assign_submission', 'status', ['id' => $submission->id]));

        // The first photo makes it a draft, with the save's time, and logs the change.
        $this->add_upload($this->assign, $submission, 1, 'room.jpg', $this->jpeg());
        $sink = $this->redirectEvents();
        $before = time();
        $this->save([$this->photo_scene('a1', $this->ref(1, 'room.jpg'))], $result['revision']);
        $events = $sink->get_events();
        $sink->close();
        $record = $DB->get_record('assign_submission', ['id' => $submission->id], '*', MUST_EXIST);
        $this->assertSame(ASSIGN_SUBMISSION_STATUS_DRAFT, $record->status);
        $this->assertGreaterThanOrEqual($before, (int)$record->timemodified);
        $classes = array_map(fn($event) => get_class($event), $events);
        $this->assertContains(\assignsubmission_vrtour\event\submission_updated::class, $classes);
        // Nothing is handed in.
        $this->assertNotContains(\mod_assign\event\assessable_submitted::class, $classes);

        // A reopened attempt is made a draft the same way.
        $DB->set_field('assign_submission', 'status', ASSIGN_SUBMISSION_STATUS_REOPENED, ['id' => $submission->id]);
        $revision = tour_manager::revision(tour_manager::get_row((int)$submission->id));
        $this->save([$this->photo_scene('a1', $this->ref(1, 'room.jpg'), [$this->hotspot('h1')])], $revision);
        $this->assertSame(ASSIGN_SUBMISSION_STATUS_DRAFT, $DB->get_field('assign_submission', 'status', ['id' => $submission->id]));
    }

    /**
     * With a time limit the student must have pressed "Begin assignment" first: a tour saved before that would become
     * a draft, for which core never offers the button, so the clock would never start.
     */
    public function test_time_limit_needs_a_begun_attempt(): void {
        global $DB;

        set_config('enabletimelimit', 1, 'assign');
        $DB->set_field('assign', 'timelimit', HOURSECS, ['id' => $this->assign->get_instance()->id]);
        $this->setUser($this->student);
        $open = function (): string {
            try {
                $this->load();
                $assign = tour_manager::get_assign($this->cmid);
                tour_manager::existing_editable_submission($assign);
                tour_manager::require_editable_submission($assign);
                return 'open';
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            }
        };
        $save = function (): string {
            try {
                $this->save([], tour_manager::revision(null));
                return 'saved';
            } catch (\moodle_exception $e) {
                return $e->errorcode;
            }
        };

        // Not begun: no submission yet, then a new one without a start time.
        $this->assertSame('errornotbegun', $open());
        $this->assertSame('errornotbegun', $save());
        $this->assertFalse($DB->record_exists('assign_submission', ['userid' => $this->student->id]));
        $submission = $this->assign->get_user_submission($this->student->id, true);
        $this->assertSame('errornotbegun', $open());
        $this->assertSame('errornotbegun', $save());

        // Begun.
        $DB->set_field('assign_submission', 'timestarted', time(), ['id' => $submission->id]);
        $this->assertSame('open', $open());
        $this->assertSame('saved', $save());

        // Core offers no "Begin assignment" for a reopened attempt, so that one is not refused.
        $DB->set_field('assign_submission', 'timestarted', null, ['id' => $submission->id]);
        $DB->set_field('assign_submission', 'status', ASSIGN_SUBMISSION_STATUS_REOPENED, ['id' => $submission->id]);
        $this->assertSame('open', $open());

        // A student's own time limit (an override) counts, not the assignment's.
        $this->setUser($this->other);
        $this->assertSame('errornotbegun', $open());
        $DB->insert_record('assign_overrides', [
            'assignid' => $this->assign->get_instance()->id,
            'userid' => $this->other->id,
            'timelimit' => 0,
        ]);
        $this->assertSame('open', $open());

        // The site's switch for time limits off: no limit applies.
        $this->setUser($this->student);
        $DB->set_field('assign_submission', 'status', ASSIGN_SUBMISSION_STATUS_NEW, ['id' => $submission->id]);
        $this->assertSame('errornotbegun', $open());
        set_config('enabletimelimit', 0, 'assign');
        $this->assertSame('open', $open());
    }

    /**
     * A practice photo leaves a new submission new, but on a submitted tour (no drafts) it is recorded as an
     * editor save is: the submission gets the change's time.
     */
    public function test_practice_photo_records_the_change(): void {
        global $DB;

        $this->setUser($this->student);
        $submission = $this->assign->get_user_submission($this->student->id, true);
        tour_manager::add_practice_room($this->assign, $submission, 'museum', 'Practice: museum');
        $this->assertSame(ASSIGN_SUBMISSION_STATUS_NEW, $DB->get_field('assign_submission', 'status', ['id' => $submission->id]));
        $this->assertSame(1, (int)tour_manager::get_row((int)$submission->id)->numphotos);

        $assign = $this->create_tour_assign($this->course, ['submissiondrafts' => 0, 'assignsubmission_vrtour_minpoints' => 0]);
        $submission = $assign->get_user_submission($this->student->id, true);
        $DB->update_record('assign_submission', (object)[
            'id' => $submission->id,
            'status' => ASSIGN_SUBMISSION_STATUS_SUBMITTED,
            'timemodified' => 1000,
        ]);
        $submission = $DB->get_record('assign_submission', ['id' => $submission->id], '*', MUST_EXIST);
        tour_manager::add_practice_room($assign, $submission, 'ballroom', 'Practice: ballroom');
        $record = $DB->get_record('assign_submission', ['id' => $submission->id], '*', MUST_EXIST);
        $this->assertSame(ASSIGN_SUBMISSION_STATUS_SUBMITTED, $record->status);
        $this->assertGreaterThan(1000, (int)$record->timemodified);

        // An unknown photo is refused.
        $this->expectException(\moodle_exception::class);
        tour_manager::add_practice_room($assign, $submission, 'kitchen', 'x');
    }

    /**
     * A student's tour has no size cap and no cap on the points of interest on one photo (owner, 2026-12-05): a
     * photo with 600 points and over 2 MB of text is saved, and the editor is told there is no cap.
     */
    public function test_no_size_or_point_cap(): void {
        $this->setUser($this->student);
        $submission = $this->assign->get_user_submission($this->student->id, true);
        $this->add_upload($this->assign, $submission, 1, 'room.jpg', $this->jpeg());
        $loaded = $this->load();
        $this->assertSame(0, $loaded['info']['maxinteractables']);
        $this->assertArrayNotHasKey('maxdocumentbytes', $loaded['info']);

        $scenes = [$this->photo_scene('a1', $this->ref(1, 'room.jpg'), $this->many_points(600))];
        $this->assertGreaterThan(2097152, strlen($this->document($scenes, $loaded['document']['revision'])));
        $this->save($scenes, $loaded['document']['revision']);
        $row = tour_manager::get_row((int)$submission->id);
        $this->assertSame(600, (int)$row->numpoints);
    }

    /**
     * Every reason given with errorinvalid for a malformed request is a lang string, so it is translated.
     */
    public function test_refusal_reasons_are_translated(): void {
        $this->setUser($this->student);
        $loaded = $this->load();
        $revision = $loaded['document']['revision'];
        $bad = [
            'not JSON' => '{',
            'not a tour document' => json_encode(['schema' => 'something-else/1']),
            'rooms not a list' => json_encode([
                'schema' => \mod_vrroom\local\editor\editor_manager::DOC_SCHEMA,
                'revision' => $revision,
                'scenes' => ['a' => 1],
            ]),
        ];
        foreach ($bad as $case => $documentjson) {
            try {
                editor_save::execute($this->cmid, $documentjson);
                $this->fail('Saved: ' . $case);
            } catch (\moodle_exception $e) {
                $this->assert_reason_is_a_string($e, $case);
            }
        }

        $submission = $this->assign->get_user_submission($this->student->id, true);
        try {
            tour_manager::add_practice_room($this->assign, $submission, 'kitchen', 'x');
            $this->fail('An unknown practice photo was added.');
        } catch (\moodle_exception $e) {
            $this->assert_reason_is_a_string($e, 'unknown practice photo');
        }
    }

    /**
     * Assert that an errorinvalid exception's reason is one of the plugin's English strings.
     *
     * @param \moodle_exception $e The exception.
     * @param string $case What was sent.
     */
    private function assert_reason_is_a_string(\moodle_exception $e, string $case): void {
        $this->assertSame('errorinvalid', $e->errorcode, $case);
        $strings = get_string_manager()->load_component_strings('assignsubmission_vrtour', 'en');
        $this->assertContains($e->a, array_values($strings), $case . ': the reason "' . $e->a . '" is not a lang string');
    }

    /**
     * Without drafts, an editor save never changes a new submission: only the submission form hands it in.
     */
    public function test_save_without_drafts_keeps_new(): void {
        global $DB;

        $assign = $this->create_tour_assign($this->course, ['submissiondrafts' => 0]);
        $cmid = (int)$assign->get_course_module()->id;
        $this->setUser($this->student);
        $submission = $assign->get_user_submission($this->student->id, true);
        $this->add_upload($assign, $submission, 1, 'room.jpg', $this->jpeg());
        $revision = tour_manager::revision(tour_manager::get_row((int)$submission->id));
        editor_save::execute($cmid, $this->document([$this->photo_scene('a1', $this->ref(1, 'room.jpg'))], $revision));
        $this->assertSame(ASSIGN_SUBMISSION_STATUS_NEW, $DB->get_field('assign_submission', 'status', ['id' => $submission->id]));
    }

    /**
     * In a group assignment the group's submission and the member's own row both become drafts.
     */
    public function test_save_makes_a_group_draft(): void {
        global $DB;

        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $this->student->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $this->other->id]);
        $assign = $this->create_tour_assign($this->course, ['teamsubmission' => 1, 'preventsubmissionnotingroup' => 0]);
        $cmid = (int)$assign->get_course_module()->id;
        $this->setUser($this->student);
        $groupsubmission = $assign->get_group_submission($this->student->id, 0, true);
        $own = $assign->get_user_submission($this->student->id, true, (int)$groupsubmission->attemptnumber);
        $this->add_upload($assign, $groupsubmission, 1, 'room.jpg', $this->jpeg());
        $revision = tour_manager::revision(tour_manager::get_row((int)$groupsubmission->id));
        editor_save::execute($cmid, $this->document([$this->photo_scene('a1', $this->ref(1, 'room.jpg'))], $revision));
        $this->assertSame(
            ASSIGN_SUBMISSION_STATUS_DRAFT,
            $DB->get_field('assign_submission', 'status', ['id' => $groupsubmission->id])
        );
        $this->assertSame(ASSIGN_SUBMISSION_STATUS_DRAFT, $DB->get_field('assign_submission', 'status', ['id' => $own->id]));
    }
}
