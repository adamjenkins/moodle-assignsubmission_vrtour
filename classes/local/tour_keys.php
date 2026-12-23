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

/**
 * Keeps of a tour's rooms only what a tour can hold.
 *
 * The rooms are mod_vrroom scene documents, and VR room's viewer knows much more than a tour uses: people whose words
 * come from a script, sounds from an address, packages. Its validator lets unknown keys through. A tour is written by a
 * student and opened by a grader, so every key is listed here, with its type, as mod_vrroom's editor writes them for
 * photo rooms. Anything else is left out: of what is saved, of what is restored, and of what is read, so a tour
 * stored earlier is safe as well.
 *
 * @package    assignsubmission_vrtour
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class tour_keys {
    /** @var string[] A reference to one of the submission's files. */
    private const FILE = ['area' => 'string', 'itemid' => 'number', 'filepath' => 'string', 'filename' => 'string'];

    /** @var array The keys of a room, but for its objects. A tour has no zones and no blocks: only empty lists stay. */
    private const SCENE = [
        'schema' => 'string',
        'id' => 'string',
        'name' => 'string',
        'environment' => ['type' => 'string', 'file' => self::FILE, 'northoffset' => 'number', 'sky' => 'string'],
        'spawn' => [['id' => 'string', 'name' => 'string', 'position' => 'vector', 'yaw' => 'number']],
        'zones' => 'emptylist',
        'props' => 'emptylist',
    ];

    /** @var array The keys every object can have. */
    private const ITEM = [
        'id' => 'string',
        'kind' => 'string',
        'name' => 'string',
        'placement' => ['yaw' => 'number', 'pitch' => 'number', 'distance' => 'number'],
        'position' => 'vector',
        'rotation' => 'vector',
        'scale' => 'vector',
        'zone' => 'null',
    ];

    /** @var array The further keys of each kind of object. */
    private const KINDS = [
        'hotspot' => [
            'content' => [
                'title' => 'string',
                'text' => 'string',
                'textformat' => 'string',
                'media' => [self::FILE],
                'question' => 'null',
            ],
        ],
        'portal' => ['target' => ['scene' => 'string', 'spawn' => 'string'], 'width' => 'number', 'height' => 'number'],
        'image' => [
            'file' => self::FILE,
            'alt' => 'string',
            'width' => 'number',
            'height' => 'number',
            'opens' => 'stringornull',
        ],
        'text' => ['text' => 'string', 'width' => 'number', 'height' => 'number'],
        'media' => [
            'media' => 'string',
            'file' => self::FILE,
            'width' => 'number',
            'height' => 'number',
            'loop' => 'bool',
            'autoplay' => 'bool',
            'opens' => 'stringornull',
        ],
    ];

    /**
     * The rooms with only the keys a tour can hold, each of its type, in the order they came in.
     *
     * @param array $scenes Scene documents.
     * @return array[]
     */
    public static function clean(array $scenes): array {
        $clean = [];
        foreach ($scenes as $scene) {
            if (!is_array($scene)) {
                continue;
            }
            $kept = [];
            foreach ($scene as $key => $value) {
                if ($key === 'interactables') {
                    $kept[$key] = self::items($value);
                } else if (isset(self::SCENE[$key])) {
                    $value = self::value($value, self::SCENE[$key], $ok);
                    if ($ok) {
                        $kept[$key] = $value;
                    }
                }
            }
            $clean[] = $kept;
        }
        return $clean;
    }

    /**
     * The objects of a room, without those of a kind a tour cannot hold.
     *
     * @param mixed $items The room's interactables.
     * @return array[]
     */
    private static function items($items): array {
        $clean = [];
        foreach (is_array($items) ? $items : [] as $item) {
            $kind = is_array($item) ? ($item['kind'] ?? null) : null;
            if (is_string($kind) && isset(self::KINDS[$kind])) {
                $clean[] = self::fields($item, self::ITEM + self::KINDS[$kind]);
            }
        }
        return $clean;
    }

    /**
     * The listed keys of an object whose values have the listed type.
     *
     * @param array $object The object.
     * @param array $spec Key => type, as value() takes it.
     * @return array
     */
    private static function fields(array $object, array $spec): array {
        $clean = [];
        foreach ($object as $key => $value) {
            if (isset($spec[$key])) {
                $value = self::value($value, $spec[$key], $ok);
                if ($ok) {
                    $clean[$key] = $value;
                }
            }
        }
        return $clean;
    }

    /**
     * A value cleaned to its type.
     *
     * @param mixed $value The value.
     * @param string|array $type The name of a plain type; [spec] for a list of objects; key => type for an object.
     * @param bool|null $ok Set to whether the value has that type. An object with none of its keys has not.
     * @return mixed
     */
    private static function value($value, $type, ?bool &$ok) {
        if (is_array($type)) {
            $ok = is_array($value);
            if (!$ok) {
                return null;
            }
            if (array_is_list($type)) {
                $clean = [];
                foreach ($value as $object) {
                    if (is_array($object) && ($object = self::fields($object, $type[0]))) {
                        $clean[] = $object;
                    }
                }
                return $clean;
            }
            $clean = self::fields($value, $type);
            $ok = (bool)$clean;
            return $clean;
        }
        $ok = match ($type) {
            'string' => is_string($value),
            'stringornull' => $value === null || is_string($value),
            'number' => self::is_number($value),
            'bool' => is_bool($value),
            'null' => $value === null,
            'emptylist' => $value === [],
            'vector' => is_array($value) && array_is_list($value) && count($value) === 3
                && count(array_filter($value, [self::class, 'is_number'])) === 3,
        };
        return $value;
    }

    /**
     * Whether a value is a finite number.
     *
     * @param mixed $value The value.
     * @return bool
     */
    private static function is_number($value): bool {
        return is_int($value) || (is_float($value) && is_finite($value));
    }
}
