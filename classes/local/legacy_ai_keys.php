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

namespace block_playerhud\local;

/**
 * Removes the AI keys that old versions stored in the block configuration.
 *
 * Versions 1.0.0 to 1.1.1 saved apikey_gemini and apikey_groq in each block instance's configdata.
 * Since 1.1.2 the keys live in user preferences and nothing reads these fields, but they stayed in
 * the database in plain text and travelled in every course backup and duplication. The upgrade
 * clears them from the instances of the site, and the restore from instances coming from an old
 * backup. The values are not moved anywhere: there is no telling whose key it was.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class legacy_ai_keys {
    /**
     * The configuration fields old versions used for the keys.
     *
     * @var string[]
     */
    public const FIELDS = ['apikey_gemini', 'apikey_groq'];

    /**
     * Clears the legacy keys from every PlayerHUD instance of the site.
     *
     * @return int The number of instances that held a legacy key.
     */
    public static function strip_all(): int {
        global $DB;

        $instances = $DB->get_records('block_instances', ['blockname' => 'playerhud'], '', 'id, configdata');

        return self::strip_records($instances);
    }

    /**
     * Clears the legacy keys from one block instance.
     *
     * @param int $instanceid The block instance.
     * @return bool True when the instance held a legacy key.
     */
    public static function strip_instance(int $instanceid): bool {
        global $DB;

        $instances = $DB->get_records('block_instances', ['id' => $instanceid, 'blockname' => 'playerhud'], '', 'id, configdata');

        return self::strip_records($instances) > 0;
    }

    /**
     * Rewrites the configdata of the given instances that hold a legacy key.
     *
     * The configuration is decoded and encoded the way block_base does, and only the instances that
     * change are written.
     *
     * @param \stdClass[] $instances Records with id and configdata.
     * @return int The number of instances written.
     */
    private static function strip_records(array $instances): int {
        global $DB;

        $changed = 0;
        foreach ($instances as $instance) {
            if (empty($instance->configdata)) {
                continue;
            }
            $config = unserialize_object(base64_decode($instance->configdata));
            if (!is_object($config)) {
                continue;
            }
            $found = false;
            foreach (self::FIELDS as $field) {
                if (property_exists($config, $field)) {
                    unset($config->$field);
                    $found = true;
                }
            }
            if (!$found) {
                continue;
            }
            // One write per instance that held a key; the others are left alone.
            $DB->update_record('block_instances', (object) [
                'id' => $instance->id,
                'configdata' => base64_encode(serialize($config)),
                'timemodified' => time(),
            ]);
            $changed++;
        }

        return $changed;
    }
}
