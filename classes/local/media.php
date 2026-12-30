<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Addresses of the images of the game and the rules to serve them.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\local;

use block_playerhud\controller\scenes;
use block_playerhud\story_manager;
use block_playerhud\utils;

/**
 * Builds the signed addresses of item and character images, and finds the file a request may have.
 *
 * The address of an item or character image carries a signature, so only a page that shows the image gives it away.
 * The rule cannot be "who has the item sees its image": the shop, a quest, a drop and the avatar of a classmate show,
 * on purpose, items that the student does not have, secret and restricted ones included. Without the signature,
 * changing the id in the address would show the image of any item.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class media {
    /** @var string[] File areas with one image per item or character, served by signed address. */
    private const SIGNED_AREAS = [
        'item_image',
        'class_image_1',
        'class_image_2',
        'class_image_3',
        'class_image_4',
        'class_image_5',
    ];

    /**
     * The signed address of an item or character image.
     *
     * @param \stored_file $file Image stored in one of the signed areas.
     * @return string Address, as HTML-safe text.
     */
    public static function get_url(\stored_file $file): string {
        $token = self::get_token((int) $file->get_contextid(), $file->get_filearea(), (int) $file->get_itemid());
        return \moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            'block_playerhud',
            $file->get_filearea(),
            $file->get_itemid(),
            '/' . $token . $file->get_filepath(),
            $file->get_filename()
        )->out();
    }

    /**
     * Finds the image a request asks for, if the user may have it.
     *
     * The caller has already checked that the user can see the block.
     *
     * @param \context_block $context Block context.
     * @param string $filearea File area of the request.
     * @param array $args The rest of the path: item id, signature (signed areas only), folders and file name.
     * @param int $userid User who asks.
     * @return \stored_file|null The file, or null when it does not exist or is not for this user.
     */
    public static function find_file(\context_block $context, string $filearea, array $args, int $userid): ?\stored_file {
        $itemid = (int) array_shift($args);
        if (in_array($filearea, self::SIGNED_AREAS, true)) {
            $token = (string) array_shift($args);
            $allowed = hash_equals(self::get_token((int) $context->id, $filearea, $itemid), $token);
        } else if ($filearea === scenes::FILEAREA) {
            $allowed = has_capability('block/playerhud:manage', $context, $userid)
                || story_manager::is_scene_open((int) $context->instanceid, $userid, $itemid);
        } else {
            $allowed = false;
        }

        $filename = (string) array_pop($args);
        if (!$allowed || $filename === '') {
            return null;
        }

        $filepath = $args ? '/' . implode('/', $args) . '/' : '/';
        $file = get_file_storage()->get_file($context->id, 'block_playerhud', $filearea, $itemid, $filepath, $filename);
        return $file && !$file->is_directory() ? $file : null;
    }

    /**
     * Signature of the images of an item or character.
     *
     * @param int $contextid Block context ID.
     * @param string $filearea File area.
     * @param int $itemid Item or character ID.
     * @return string Signature.
     */
    private static function get_token(int $contextid, string $filearea, int $itemid): string {
        return utils::sign("image:{$contextid}:{$filearea}:{$itemid}");
    }
}
