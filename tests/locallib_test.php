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

/**
 * Tests of the virtual tour submission plugin class.
 *
 * @package    assignsubmission_vrtour
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\assign_submission_vrtour::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\assignsubmission_vrtour\local\tour_manager::class)]
final class locallib_test extends \advanced_testcase {
    use tour_test_helper;

    /**
     * Settings are saved, clamped, and read back with defaults for the ones not saved.
     */
    public function test_settings(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->create_tour_assign($course, [
            'assignsubmission_vrtour_maxphotos' => 5,
            'assignsubmission_vrtour_minpoints' => 2,
            'assignsubmission_vrtour_allowaudio' => 0,
        ]);
        $plugin = $assign->get_submission_plugin_by_type('vrtour');
        $this->assertTrue((bool)$plugin->is_enabled());
        $settings = tour_manager::settings($plugin);
        $this->assertSame(5, $settings['maxphotos']);
        $this->assertSame(2, $settings['minpoints']);
        $this->assertSame(1, $settings['allowimage']);
        $this->assertSame(0, $settings['allowaudio']);
        $this->assertSame(1, $settings['allowvideo']);
        $this->assertSame(['hotspot', 'portal', 'image', 'text', 'media'], tour_manager::allowed_kinds($settings));
        $this->assertSame(['panorama', 'image', 'video'], tour_manager::allowed_uploads($settings));

        $plugin->save_settings((object)['assignsubmission_vrtour_maxphotos' => 99, 'assignsubmission_vrtour_minpoints' => -3]);
        $settings = tour_manager::settings($plugin);
        $this->assertSame(tour_manager::MAX_PHOTOS, $settings['maxphotos']);
        $this->assertSame(0, $settings['minpoints']);
        // Not sent: the defaults.
        $this->assertSame(1, $settings['allowaudio']);

        $plugin->save_settings((object)[
            'assignsubmission_vrtour_allowimage' => 0,
            'assignsubmission_vrtour_allowaudio' => 0,
            'assignsubmission_vrtour_allowvideo' => 0,
        ]);
        $settings = tour_manager::settings($plugin);
        $this->assertSame(['hotspot', 'portal', 'text'], tour_manager::allowed_kinds($settings));
        $this->assertSame(['panorama'], tour_manager::allowed_uploads($settings));
    }

    /**
     * A submission is empty until its tour has a photo.
     */
    public function test_is_empty(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course);
        $plugin = $assign->get_submission_plugin_by_type('vrtour');
        $this->setUser($student);

        $submission = $assign->get_user_submission($student->id, true);
        $this->assertTrue($plugin->is_empty($submission));
        $this->assertTrue($plugin->submission_is_empty((object)[]));

        tour_manager::store($assign, $submission, []);
        $this->assertTrue($plugin->is_empty($submission));

        $this->give_tour($assign, $student, 2);
        $this->assertFalse($plugin->is_empty($submission));
        $this->assertFalse($plugin->submission_is_empty((object)['userid' => $student->id]));
    }

    /**
     * save() refreshes the counts from the stored tour and logs a created, then an updated, event.
     */
    public function test_save_counts_and_events(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course);
        $plugin = $assign->get_submission_plugin_by_type('vrtour');
        $this->setUser($student);

        // No row yet: save() makes one.
        $submission = $assign->get_user_submission($student->id, true);
        $sink = $this->redirectEvents();
        $this->assertTrue($plugin->save($submission, new \stdClass()));
        $events = array_values(array_filter($sink->get_events(), fn($e) => $e instanceof event\submission_created));
        $this->assertCount(1, $events);
        $row = $DB->get_record('assignsubmission_vrtour', ['submission' => $submission->id], '*', MUST_EXIST);
        $this->assertSame(0, (int)$row->numphotos);

        // Two points in one photo, stored with stale counts.
        $this->give_tour($assign, $student, 2);
        $DB->set_field('assignsubmission_vrtour', 'numpoints', 0, ['submission' => $submission->id]);
        $sink->clear();
        $this->assertTrue($plugin->save($submission, new \stdClass()));
        $events = array_values(array_filter($sink->get_events(), fn($e) => $e instanceof event\submission_updated));
        $this->assertCount(1, $events);
        $this->assertSame(1, $events[0]->other['photocount']);
        $this->assertSame(2, $events[0]->other['pointcount']);
        $row = $DB->get_record('assignsubmission_vrtour', ['submission' => $submission->id], '*', MUST_EXIST);
        $this->assertSame(1, (int)$row->numphotos);
        $this->assertSame(2, (int)$row->numpoints);
        $sink->close();
    }

    /**
     * Fewer points than the teacher asks for: a draft can be saved but not submitted; without drafts the save is refused.
     */
    public function test_minpoints_refusal(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $drafts = $this->create_tour_assign($course, ['assignsubmission_vrtour_minpoints' => 3]);
        $plugin = $drafts->get_submission_plugin_by_type('vrtour');
        $this->setUser($student);
        $submission = $drafts->get_user_submission($student->id, true);
        $this->assertSame(get_string('errornophoto', 'assignsubmission_vrtour'), $plugin->precheck_submission($submission));
        $submission = $this->give_tour($drafts, $student, 2);
        $this->assertTrue($plugin->save($submission, new \stdClass()));
        $this->assertSame(
            get_string('errorminpoints', 'assignsubmission_vrtour', (object)['min' => 3, 'count' => 2]),
            $plugin->precheck_submission($submission)
        );
        $submission = $this->give_tour($drafts, $student, 3);
        $this->assertTrue($plugin->precheck_submission($submission));

        $nodrafts = $this->create_tour_assign($course, ['assignsubmission_vrtour_minpoints' => 3, 'submissiondrafts' => 0]);
        $plugin = $nodrafts->get_submission_plugin_by_type('vrtour');
        $submission = $this->give_tour($nodrafts, $student, 1);
        $this->assertFalse($plugin->save($submission, new \stdClass()));
        $this->assertSame(
            get_string('errorminpoints', 'assignsubmission_vrtour', (object)['min' => 3, 'count' => 1]),
            $plugin->get_error()
        );
    }

    /**
     * A new attempt based on the previous one gets a copy of the tour and its files.
     */
    public function test_copy_submission(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course);
        $plugin = $assign->get_submission_plugin_by_type('vrtour');
        $this->setUser($student);

        $source = $this->give_tour($assign, $student, 2);
        $dest = $assign->get_user_submission($student->id, true, 1);
        $this->assertNotEquals($source->id, $dest->id);
        $this->assertTrue($plugin->copy_submission($source, $dest));

        $copy = tour_manager::get_row((int)$dest->id);
        $this->assertNotNull($copy);
        $this->assertSame(tour_manager::get_row((int)$source->id)->scenesjson, $copy->scenesjson);
        $this->assertSame(2, (int)$copy->numpoints);
        $assets = tour_manager::list_assets($assign->get_context(), (int)$dest->id);
        $this->assertCount(1, $assets);
        $this->assertSame(1, $assets[0]['itemid']);
        $this->assertSame('room.jpg', $assets[0]['filename']);
        $this->assertFalse($plugin->is_empty($dest));
    }

    /**
     * remove() deletes the files and empties the tour.
     */
    public function test_remove(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course);
        $plugin = $assign->get_submission_plugin_by_type('vrtour');
        $this->setUser($student);

        $submission = $this->give_tour($assign, $student, 1);
        $this->assertTrue($plugin->remove($submission));
        $this->assertTrue($plugin->is_empty($submission));
        $this->assertSame([], tour_manager::scenes(tour_manager::get_row((int)$submission->id)));
        $this->assertSame([], tour_manager::list_assets($assign->get_context(), (int)$submission->id));
    }

    /**
     * get_files() lists the uploads (never the smaller copies) and the tour as JSON; the summary counts.
     */
    public function test_get_files_and_summary(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course);
        $plugin = $assign->get_submission_plugin_by_type('vrtour');
        $this->setUser($student);

        $submission = $this->give_tour($assign, $student, 2);
        get_file_storage()->create_file_from_string([
            'contextid' => $assign->get_context()->id,
            'component' => tour_manager::COMPONENT,
            'filearea' => tour_manager::FILEAREA,
            'itemid' => $submission->id,
            'filepath' => '/1/variants/',
            'filename' => 'mobile.jpg',
        ], 'small');

        $files = $plugin->get_files($submission, $student);
        $this->assertArrayHasKey('tour.json', $files);
        $this->assertArrayHasKey('1-room.jpg', $files);
        $this->assertArrayNotHasKey('1-mobile.jpg', $files);
        $this->assertCount(2, $files);

        $showviewlink = false;
        $summary = $plugin->view_summary($submission, $showviewlink);
        $this->assertTrue($showviewlink);
        $expected = get_string('summary', 'assignsubmission_vrtour', (object)['photos' => 1, 'points' => 2]);
        $this->assertStringContainsString(s($expected), $summary);
    }

    /**
     * The summary says whether the tour can be handed in; the full view shows the tour, with a caption
     * for each photo, then a readable outline, folded for the student and open for a grader.
     */
    public function test_readiness_and_outline(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course, ['assignsubmission_vrtour_minpoints' => 3]);
        $plugin = $assign->get_submission_plugin_by_type('vrtour');
        $this->setUser($student);

        $submission = $this->give_tour($assign, $student, 2);
        $showviewlink = false;
        $summary = $plugin->view_summary($submission, $showviewlink);
        $short = get_string('checkshort', 'assignsubmission_vrtour', (object)['points' => 2, 'min' => 3]);
        $this->assertStringContainsString(s($short), $summary);
        $this->assertStringContainsString('data-ready="0"', $summary);

        $submission = $this->give_tour($assign, $student, 3);
        $summary = $plugin->view_summary($submission, $showviewlink);
        $ok = get_string('checkok', 'assignsubmission_vrtour', (object)['points' => 3, 'min' => 3]);
        $this->assertStringContainsString(s($ok), $summary);
        $this->assertStringContainsString('data-ready="1"', $summary);

        $view = $plugin->view($submission);
        $this->assertStringContainsString('data-region="assignsubmission_vrtour-outline"', $view);
        $photo = get_string('outlinephoto', 'assignsubmission_vrtour', (object)[
            'number' => 1,
            'name' => 'Photo s' . $submission->id,
        ]);
        $this->assertStringContainsString(s($photo), $view);
        $this->assertStringNotContainsString('[[', $view);
        $this->assertStringContainsString('data-region="assignsubmission_vrtour-stage"', $view);
        $this->assertLessThan(
            strpos($view, 'data-region="assignsubmission_vrtour-outline"'),
            strpos($view, 'data-region="assignsubmission_vrtour-stage"')
        );
        $this->assertDoesNotMatchRegularExpression('/<details[^>]*\bopen\b/', $view);

        $this->setAdminUser();
        $this->assertMatchesRegularExpression('/<details[^>]*\bopen\b/', $plugin->view($submission));
    }

    /**
     * The caption over the viewer names each photo, counts its points of interest and its links.
     */
    public function test_captions(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->create_tour_assign($course);
        $plugin = $assign->get_submission_plugin_by_type('vrtour');
        $scenes = [
            ['id' => 'a', 'name' => 'Hall', 'interactables' => [
                ['kind' => 'hotspot', 'content' => ['title' => 'Whale', 'text' => 'Big']],
                ['kind' => 'hotspot', 'content' => ['title' => 'Lion', 'text' => 'Old']],
                ['kind' => 'portal', 'target' => ['scene' => 'b']],
            ]],
            ['id' => 'b', 'name' => 'Garden', 'interactables' => []],
        ];
        $method = new \ReflectionMethod($plugin, 'captions');
        $captions = $method->invoke($plugin, $scenes);
        $this->assertSame(['a', 'b'], array_keys($captions));
        $this->assertSame(get_string('captionphoto', 'assignsubmission_vrtour', (object)[
            'number' => 1, 'total' => 2, 'name' => 'Hall',
        ]), $captions['a']['title']);
        $this->assertSame(
            get_string('captionpoints', 'assignsubmission_vrtour', 2) . ' · ' .
                get_string('captionlinks', 'assignsubmission_vrtour', 'Garden'),
            $captions['a']['cue']
        );
        $this->assertSame(get_string('captionnopoints', 'assignsubmission_vrtour'), $captions['b']['cue']);
    }

    /**
     * The submission form offers the editor as the main button, named for a new or a started tour, and
     * warns about unsaved fields only when the form has other submission types.
     */
    public function test_form_entry(): void {
        global $CFG;
        require_once($CFG->libdir . '/formslib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $render = function (\assign $assign, $submission) use ($student): string {
            $mform = new \MoodleQuickForm('test', 'post', '');
            $assign->get_submission_plugin_by_type('vrtour')
                ->get_form_elements_for_user($submission, $mform, new \stdClass(), $student->id);
            return $mform->getElement('assignsubmission_vrtour_summary')->toHtml();
        };

        $assign = $this->create_tour_assign($course);
        $html = $render($assign, null);
        $this->assertStringContainsString('btn btn-primary', $html);
        $this->assertStringContainsString(get_string('edittourstart', 'assignsubmission_vrtour'), $html);
        $this->assertStringNotContainsString(get_string('edittournote', 'assignsubmission_vrtour'), $html);

        $submission = $this->give_tour($assign, $student, 1);
        $this->assertStringContainsString(get_string('edittourcontinue', 'assignsubmission_vrtour'), $render($assign, $submission));

        $withtext = $this->create_tour_assign($course, ['assignsubmission_onlinetext_enabled' => 1]);
        $this->assertStringContainsString(get_string('edittournote', 'assignsubmission_vrtour'), $render($withtext, null));
    }

    /**
     * Every template renders with its strings (no "[[" left).
     */
    public function test_templates_render(): void {
        global $PAGE;
        $this->resetAfterTest();
        $PAGE->set_url('/');
        $output = $PAGE->get_renderer('core');
        $item = ['done' => false, 'label' => 'At least one 360° photo', 'count' => '0 so far'];
        $contexts = [
            'illustration' => [],
            'checklist' => ['items' => [$item]],
            'form_card' => ['started' => false, 'items' => [$item], 'editurl' => '#', 'editlabel' => 'Build your tour',
                'note' => '', 'owneronly' => '', 'hidesave' => 1],
            'nocamera' => ['open' => true],
            'start_card' => ['requirements' => 'x', 'practice' => [['name' => 'Museum hall', 'thumb' => '#', 'url' => '#']],
                'nocamera' => ['open' => true]],
            'stage' => ['rootid' => 'x'],
            'outline' => ['open' => false, 'ready' => false, 'verdict' => 'x', 'unreachable' => 'y',
                'photos' => [['title' => 't', 'thumb' => '#',
                'start' => true, 'reachable' => false, 'nopoints' => true, 'points' => [], 'links' => []]]],
            'readiness' => ['ready' => false, 'text' => 'x'],
            'summary' => ['text' => 'x', 'url' => '#', 'readiness' => ['ready' => true, 'text' => 'y']],
            'message_summary' => ['name' => 'x', 'text' => 'y'],
            'tour' => ['viewer' => [], 'outline' => []],
            'viewer_back' => ['url' => '#', 'label' => 'x'],
            'leave_note' => ['text' => 'x', 'editurl' => '#'],
            'upload_note' => [],
            'editor_guide' => ['requirements' => 'x', 'nocamera' => ['open' => false]],
            'editor_page' => ['wrapid' => 'x', 'hasphoto' => true, 'handin' => true,
                'tips' => [['key' => 'first', 'html' => '<strong>x</strong>']],
                'guide' => ['requirements' => 'x', 'nocamera' => ['open' => false]],
                'startcard' => ['requirements' => 'x', 'practice' => [], 'nocamera' => ['open' => true]],
                'editor' => ['rootid' => 'x', 'cmid' => 1, 'viewurl' => null], 'doneurl' => '#'],
        ];
        foreach ($contexts as $name => $context) {
            $html = $output->render_from_template('assignsubmission_vrtour/' . $name, $context);
            $this->assertNotSame('', trim($html), $name);
            $this->assertStringNotContainsString('[[', $html, $name);
            // A '}}' inside a template's comment ends the comment, and its rest lands on the page.
            $this->assertStringNotContainsString('}}', $html, $name);
        }
    }

    /**
     * No script is written into a page: the editor page's behaviour is the AMD module editor_page, and its arguments
     * stay under the size core warns about.
     */
    public function test_no_inline_javascript(): void {
        global $PAGE;
        $this->resetAfterTest();
        set_debugging(DEBUG_DEVELOPER);
        $root = dirname(__DIR__);
        foreach (['locallib.php', 'lib.php', 'classes/form/asset_upload.php', 'classes/local/tour_manager.php'] as $file) {
            $this->assertStringNotContainsString('js_amd_inline', file_get_contents($root . '/' . $file), $file);
        }

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course);
        $cmid = (int)$assign->get_course_module()->id;
        $this->setUser($student);
        $assign = new \assign(\context_module::instance($cmid), null, null);
        $PAGE->set_url(new \moodle_url('/mod/assign/view.php', ['id' => $cmid, 'action' => 'viewpluginpage']));
        $html = $assign->get_submission_plugin_by_type('vrtour')->view_page('edit');
        $code = $PAGE->requires->get_end_code();
        $this->assertDebuggingNotCalled();
        $this->assertStringContainsString('assignsubmission_vrtour/editor_page', $code);
        $this->assertStringNotContainsString('vrroom-editor-scene', $code);
        // The page has what the module looks for: the wrap it is given, its four tips and the hand-in button.
        $this->assertStringContainsString('id="assignsubmission_vrtour-editorwrap-' . $cmid . '"', $html);
        $this->assertSame(4, substr_count($html, '<template data-tip='));
        $this->assertStringContainsString('data-action="assignsubmission_vrtour-handin"', $html);
        $this->assertStringContainsString('data-region="vrroom-editor"', $html);
        $this->assertStringNotContainsString('[[', $html);
    }

    /**
     * The viewer's data is printed raw into script elements, so nothing in a tour's names may end them.
     */
    public function test_viewer_data_cannot_leave_its_script_element(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course);
        $this->setUser($student);
        $submission = $this->give_tour($assign, $student, 1);
        $scene = $this->photo_scene('s1', $this->ref(1, 'room.jpg'), [$this->hotspot('h1')]);
        $scene['name'] = '</script><img src=x onerror=alert(1)>';
        $DB->set_field(tour_manager::TABLE, 'scenesjson', json_encode([$scene]), ['submission' => $submission->id]);

        $view = $assign->get_submission_plugin_by_type('vrtour')->view($submission);
        $this->assertSame(2, substr_count($view, '</script>'));
        $this->assertStringNotContainsString('<img src=x', $view);
        $this->assertSame(2, preg_match_all('~<script type="application/json" id="[^"]+">(.*?)</script>~s', $view, $m));
        $this->assertIsArray(json_decode($m[1][0], true));
        $this->assertStringContainsString($scene['name'], json_decode($m[1][1], true)['s1']['title']);
    }

    /**
     * The editor's next-step tips reach the page as cleaned HTML, even when an admin has customised a tip string
     * with markup that is not safe.
     */
    public function test_editor_tips_are_cleaned(): void {
        global $CFG, $PAGE;
        $this->resetAfterTest();

        $dir = make_request_directory();
        mkdir($dir . '/en_local', $CFG->directorypermissions);
        $tip = 'Look <img src=x onerror=alert(1)> then <strong>add</strong> <!--<script>alert(2)</script>';
        file_put_contents(
            $dir . '/en_local/assignsubmission_vrtour.php',
            '<?php $string[\'tipfirstpoint\'] = ' . var_export($tip, true) . ';'
        );
        $CFG->langlocalroot = $dir;
        get_string_manager(true)->reset_caches();
        $this->assertSame($tip, get_string('tipfirstpoint', 'assignsubmission_vrtour'));

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course, ['assignsubmission_vrtour_minpoints' => 2]);
        $cmid = (int)$assign->get_course_module()->id;
        $this->setUser($student);
        // The course module as the student sees it (the one above was read before the student logged in).
        $assign = new \assign(\context_module::instance($cmid), null, null);
        $PAGE->set_url(new \moodle_url('/mod/assign/view.php', ['id' => $cmid, 'action' => 'viewpluginpage']));
        $html = $assign->get_submission_plugin_by_type('vrtour')->view_page('edit');

        $this->assertSame(1, preg_match('~<template data-tip="first">(.*?)</template>~s', $html, $m));
        $this->assertStringContainsString('<strong>add</strong>', $m[1]);
        $this->assertStringNotContainsString('onerror', $m[1]);
        $this->assertStringNotContainsString('<script', $m[1]);
        $this->assertStringNotContainsString('alert(2)', $PAGE->requires->get_end_code());
    }

    /**
     * "Hand in my tour" leads to core's submit confirmation only when the tour is ready, the tour is all there is
     * to hand in and the student may still change the submission; it never hands anything in itself.
     */
    public function test_hand_in_from_the_editor(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $target = function (\assign $assign, bool $handin): array {
            [$url, $message] = $assign->get_submission_plugin_by_type('vrtour')->leave_target($handin);
            return [$url->get_param('action'), $message];
        };

        // Drafts on, a ready tour: hand in goes to core's confirmation; plain leaving does not.
        $assign = $this->create_tour_assign($course, ['assignsubmission_vrtour_minpoints' => 1]);
        $submission = $this->give_tour($assign, $student, 1);
        $this->assertSame(['submit', ''], $target($assign, true));
        $this->assertSame([null, get_string('tourdonedraftready', 'assignsubmission_vrtour')], $target($assign, false));
        $this->assertNotSame(
            ASSIGN_SUBMISSION_STATUS_SUBMITTED,
            $DB->get_field('assign_submission', 'status', ['id' => $submission->id])
        );

        // A locked submission: no hand in.
        $flags = $assign->get_user_flags($student->id, true);
        $flags->locked = 1;
        $assign->update_user_flags($flags);
        $this->assertNull($target($assign, true)[0]);

        // Not ready yet: back to the assignment with what is missing.
        $assign = $this->create_tour_assign($course, ['assignsubmission_vrtour_minpoints' => 3]);
        $this->give_tour($assign, $student, 1);
        $this->assertNull($target($assign, true)[0]);

        // Another submission type is on: the form has more to fill in, so no hand in from the editor.
        $assign = $this->create_tour_assign($course, ['assignsubmission_onlinetext_enabled' => 1]);
        $this->give_tour($assign, $student, 1);
        $this->assertNull($target($assign, true)[0]);

        // Without drafts: the submission form, where Save changes hands it in.
        $assign = $this->create_tour_assign($course, ['submissiondrafts' => 0]);
        $this->give_tour($assign, $student, 1);
        $this->assertSame('editsubmission', $target($assign, true)[0]);
    }

    /**
     * The viewer's per-photo captions grow with the tour (names, links, translated words), so they are not
     * passed as js_call_amd() arguments, which core limits to 1024 characters with developer debugging.
     */
    public function test_viewer_captions_stay_out_of_js_call_amd(): void {
        global $PAGE;
        $this->resetAfterTest();
        set_debugging(DEBUG_DEVELOPER);
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course, ['assignsubmission_vrtour_maxphotos' => 12]);
        $plugin = $assign->get_submission_plugin_by_type('vrtour');
        $this->setUser($student);
        $submission = $this->give_tour($assign, $student, 1);
        $ref = $this->ref(1, 'room.jpg');
        $scenes = [];
        for ($i = 1; $i <= 12; $i++) {
            $scene = $this->photo_scene('s' . $i, $ref, [$this->hotspot('h' . $i)]);
            $scene['name'] = 'The east wing of the old library, upper gallery ' . $i;
            $scenes[] = $scene;
        }
        tour_manager::store($assign, $submission, $scenes);

        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/assign/view.php', ['id' => $assign->get_course_module()->id]);
        $PAGE->set_context($assign->get_context());
        $view = $plugin->view($submission);
        $this->assertDebuggingNotCalled();
        // The captions still reach the page, in its JSON.
        $this->assertStringContainsString('The east wing of the old library, upper gallery 12', $view);
    }

    /**
     * "Download submissions" keeps every upload, also two with the same name: core keeps only each file's
     * basename (mod/assign/classes/downloader.php), with folders or without.
     */
    public function test_download_keeps_uploads_of_the_same_name(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course);
        $plugin = $assign->get_submission_plugin_by_type('vrtour');
        $this->setUser($student);
        $submission = $this->give_tour($assign, $student, 1);
        $this->add_upload($assign, $submission, 2, 'room.jpg', $this->jpeg(1024, 512));
        tour_manager::store($assign, $submission, [
            $this->photo_scene('a', $this->ref(1, 'room.jpg')),
            $this->photo_scene('b', $this->ref(2, 'room.jpg')),
        ]);

        foreach ([true, false] as $fullpath) {
            $submission->exportfullpath = $fullpath;
            $files = $plugin->get_files($submission, $student);
            unset($files['tour.json']);
            $names = array_map('basename', array_keys($files));
            $this->assertCount(2, $files);
            $this->assertCount(2, array_unique($names), 'Uploads overwrite each other in the ZIP: ' . implode(', ', $names));
        }
    }

    /**
     * A tour that is handed in no longer says it is "Ready to hand in", for the student or the graders.
     */
    public function test_handed_in_tour_is_not_called_ready_to_hand_in(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course, ['assignsubmission_vrtour_minpoints' => 3]);
        $plugin = $assign->get_submission_plugin_by_type('vrtour');
        $this->setUser($student);
        $submission = $this->give_tour($assign, $student, 4);
        $DB->set_field('assign_submission', 'status', ASSIGN_SUBMISSION_STATUS_SUBMITTED, ['id' => $submission->id]);
        $submission->status = ASSIGN_SUBMISSION_STATUS_SUBMITTED;

        $showviewlink = false;
        $summary = $plugin->view_summary($submission, $showviewlink);
        $ready = get_string('checkok', 'assignsubmission_vrtour', (object)['points' => 4, 'min' => 3]);
        $this->assertStringNotContainsString(s($ready), $summary);
        $handedin = get_string('checkhandedin', 'assignsubmission_vrtour', (object)['points' => 4, 'min' => 3]);
        $this->assertStringContainsString(s($handedin), $summary);
    }
}
