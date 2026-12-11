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

use assignsubmission_vrtour\tests\tour_test_helper;

/**
 * Tests of the tour checks a restore applies to the JSON of a backup.
 *
 * @package    assignsubmission_vrtour
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\assignsubmission_vrtour\local\tour_manager::class)]
final class tour_manager_test extends \advanced_testcase {
    use tour_test_helper;

    /**
     * A tour the editor could have saved is restored as it is; an empty one is empty.
     */
    public function test_restorable_scenes_accepts_a_good_tour(): void {
        $this->resetAfterTest();
        $scenes = [$this->photo_scene('a1', $this->ref(1, 'room.jpg'), [$this->hotspot('h1'), $this->hotspot('h2')])];
        $restored = tour_manager::restorable_scenes(json_encode($scenes));
        $this->assertNotNull($restored);
        $this->assertCount(1, $restored);
        $this->assertSame([1, 2], tour_manager::counts($restored));
        $this->assertSame([], tour_manager::restorable_scenes(''));
        $this->assertSame([], tour_manager::restorable_scenes('[]'));
    }

    /**
     * A restored tour has no size cap and no cap on the points of interest on one photo (owner, 2026-12-05): one
     * photo with 600 points and over 2 MB of text is kept.
     */
    public function test_restorable_scenes_has_no_size_or_point_cap(): void {
        $this->resetAfterTest();
        $scene = $this->photo_scene('a1', $this->ref(1, 'room.jpg'), $this->many_points(600));
        $json = json_encode([$scene]);
        $this->assertGreaterThan(2097152, strlen($json));
        $restored = tour_manager::restorable_scenes($json);
        $this->assertNotNull($restored);
        $this->assertSame([1, 600], tour_manager::counts($restored));
    }

    /**
     * A tour that breaks one of the editor's rules is refused.
     *
     * @param string $case Which bad tour.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('bad_tour_provider')]
    public function test_restorable_scenes_refuses_a_bad_tour(string $case): void {
        $this->resetAfterTest();
        $scene = $this->photo_scene('a1', $this->ref(1, 'room.jpg'), [$this->hotspot('h1')]);
        switch ($case) {
            case 'notjson':
                $json = '{not json';
                break;
            case 'notlist':
                $json = json_encode(['a' => $scene]);
                break;
            case 'toomany':
                $scenes = [];
                for ($i = 1; $i <= tour_manager::MAX_PHOTOS + 1; $i++) {
                    $scenes[] = $this->photo_scene('a' . $i, $this->ref(1, 'room.jpg'));
                }
                $json = json_encode($scenes);
                break;
            case 'notphoto':
                $scene['environment'] = ['type' => 'preset', 'preset' => 'gallery'];
                unset($scene['interactables'][0]['placement']);
                $json = json_encode([$scene]);
                break;
            case 'kind':
                $scene['interactables'][0]['kind'] = 'grabbable';
                $json = json_encode([$scene]);
                break;
            case 'textformat':
                $scene['interactables'][0]['content']['textformat'] = '99';
                $json = json_encode([$scene]);
                break;
            default:
                $scene['schema'] = 'not-a-scene';
                $json = json_encode([$scene]);
        }
        $this->assertNull(tour_manager::restorable_scenes($json), $case);
    }

    /**
     * The bad tours of test_restorable_scenes_refuses_a_bad_tour.
     *
     * @return array
     */
    public static function bad_tour_provider(): array {
        return [
            'not JSON' => ['notjson'],
            'not a list' => ['notlist'],
            'more photos than any tour may have' => ['toomany'],
            'a room that is not a 360° photo' => ['notphoto'],
            'a kind of object a tour never holds' => ['kind'],
            'an unknown text format' => ['textformat'],
            'a scene that breaks the scene rules' => ['scenerules'],
        ];
    }

    /**
     * The outline lists each photo's points with plain-text starts, its links, the start photo and the
     * photos no link reaches.
     */
    public function test_outline(): void {
        $ref = $this->ref(1, 'room.jpg');
        $point = $this->hotspot('h1');
        $point['content']['title'] = 'The <b>whale</b>';
        $point['content']['text'] = '<p>Twenty <strong>metres</strong>   long.</p>';
        $link = [
            'id' => 'p1', 'kind' => 'portal', 'name' => 'To B',
            'placement' => ['yaw' => 0, 'pitch' => 0, 'distance' => 4],
            'target' => ['scene' => 'b', 'spawn' => 'sp-b'],
        ];
        $a = $this->photo_scene('a', $ref, [$point, $link]);
        $a['name'] = 'Hall';
        $b = $this->photo_scene('b', $ref);
        $b['name'] = 'Garden';
        $c = $this->photo_scene('c', $ref, [$this->hotspot('h2')]);
        $c['name'] = 'Attic';

        $outline = tour_manager::outline([$a, $b, $c]);
        $this->assertCount(3, $outline);
        $this->assertSame([1, 'Hall', true, true], [$outline[0]['number'], $outline[0]['name'], $outline[0]['start'],
            $outline[0]['reachable']]);
        $this->assertSame(['Garden'], $outline[0]['links']);
        $this->assertCount(1, $outline[0]['points']);
        // The title is kept as typed (escaped when shown); the text is reduced to plain text.
        $this->assertSame('The <b>whale</b>', $outline[0]['points'][0]['title']);
        $this->assertSame('hotspot', $outline[0]['points'][0]['kind']);
        $this->assertSame('Twenty metres long.', $outline[0]['points'][0]['text']);
        $this->assertTrue($outline[1]['reachable']);
        $this->assertSame([], $outline[1]['points']);
        $this->assertFalse($outline[1]['start']);
        // No link leads to the attic.
        $this->assertFalse($outline[2]['reachable']);
        $this->assertSame([], tour_manager::outline([]));
    }

    /**
     * A practice photo becomes a photo room of the tour, stored like an upload, and does not change the status.
     */
    public function test_add_practice_room(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course, ['assignsubmission_vrtour_maxphotos' => 2]);
        $this->setUser($student);
        $submission = tour_manager::require_editable_submission($assign);

        tour_manager::add_practice_room($assign, $submission, 'museum', 'Practice: Museum hall');
        $scenes = tour_manager::scenes(tour_manager::get_row((int)$submission->id));
        $this->assertCount(1, $scenes);
        $this->assertSame('Practice: Museum hall', $scenes[0]['name']);
        $this->assertSame('panorama', $scenes[0]['environment']['type']);
        $file = tour_manager::find_ref_file($assign->get_context(), (int)$submission->id, $scenes[0]['environment']['file']);
        $this->assertNotNull($file);
        $this->assertNotNull(tour_manager::thumb_url(
            $assign->get_context(),
            (int)$submission->id,
            $scenes[0]['environment']['file']
        ));
        $this->assertSame(ASSIGN_SUBMISSION_STATUS_NEW, $DB->get_field('assign_submission', 'status', ['id' => $submission->id]));

        tour_manager::add_practice_room($assign, $submission, 'ballroom', 'Practice: Old ballroom');
        // The assignment allows two photos: a third is refused.
        $this->expectException(\moodle_exception::class);
        tour_manager::add_practice_room($assign, $submission, 'musichall', 'Practice: Music hall');
    }

    /**
     * The editor's "This photo" panel shows the photo from the asset's previewurl (mod_vrroom 0.2.6, 65080a7):
     * the phone-sized copy, or the photo itself when it is no wider. Without it the student sees a placeholder.
     */
    public function test_photo_assets_carry_a_preview_url(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->create_tour_assign($course);
        $this->setUser($student);
        $submission = tour_manager::require_editable_submission($assign);
        tour_manager::add_practice_room($assign, $submission, 'museum', 'Practice: Museum hall');

        $assets = tour_manager::list_assets($assign->get_context(), (int)$submission->id);
        $this->assertCount(1, $assets);
        $this->assertTrue($assets[0]['panorama']);
        $this->assertArrayHasKey('previewurl', $assets[0]);
        $this->assertStringContainsString('/assignsubmission_vrtour/tour/' . $submission->id . '/1/', $assets[0]['previewurl']);
    }
}
