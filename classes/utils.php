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
 * Utility functions for PlayerHUD block.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud;

use core\output\html_writer;

/**
 * Class utils
 *
 * General helper functions for image handling and display logic.
 *
 * @package    block_playerhud
 */
class utils {
    /** @var string Provider stored for an answer from Moodle's own AI subsystem (core_ai). */
    public const PROVIDER_COREAI = 'Moodle AI';

    /** @var string Provider stored for an answer from the custom OpenAI-compatible endpoint. */
    public const PROVIDER_CUSTOM = 'Custom AI';

    /** @var string Provider stored when the generator did not say which one answered. */
    public const PROVIDER_UNKNOWN = 'Unknown';

    /** @var string Provider stored for an action the Game Master assistant carried out. */
    public const PROVIDER_ASSISTANT = 'assistant';

    /**
     * @var int Pinned activity (the cmid in action_value) of a deadline item whose activity did not come in the
     *      restore. Not 0, which means "any activity": the item stays closed until the teacher picks another one.
     */
    public const ACTIVITY_MISSING = -1;

    /** @var int First filter_playerhud version that puts the code of a drop and the signature of a trade in its links. */
    public const FILTER_SENDS_CODES = 2026121801;

    /** @var int Characters the name columns hold. */
    private const NAME_MAXLENGTH = 255;

    /** @var string Inline formatting tags kept by the rich-text sanitizers, in strip_tags() format. */
    private const RICH_TEXT_TAGS = '<p><br><strong><b><em><i><u><ul><ol><li><a>';

    /**
     * Retrieves display data for an array of items in bulk to avoid N+1 queries.
     *
     * @param array $items Array of item objects (must have ->id and ->image).
     * @param \context $context The block context.
     * @return array Array of display data keyed by item ID.
     */
    public static function get_items_display_data(array $items, \context $context): array {
        $results = [];
        if (empty($items)) {
            return $results;
        }

        $fs = get_file_storage();

        // Bulk fetch all files for this block instance's item_image area.
        // Passing false to itemid forces Moodle to retrieve all items in this area.
        $allfiles = $fs->get_area_files(
            $context->id,
            'block_playerhud',
            'item_image',
            false,
            'itemid, sortorder DESC, id DESC',
            false
        );

        // Group files by itemid in memory.
        $filesbyitem = [];
        foreach ($allfiles as $f) {
            if ($f->get_filesize() > 0) {
                if (!isset($filesbyitem[$f->get_itemid()])) {
                    $filesbyitem[$f->get_itemid()] = $f;
                }
            }
        }

        // Process each item using the in-memory map.
        foreach ($items as $item) {
            $itemid = $item->id;
            $image = $item->image ?? '';
            if (isset($filesbyitem[$itemid])) {
                $f = $filesbyitem[$itemid];
                $url = local\media::get_url($f);

                $results[$itemid] = [
                    'url' => $url,
                    'is_image' => true,
                    'content' => $url,
                ];
            } else if (strpos($image, 'http') === 0) {
                $results[$itemid] = [
                    'url' => $image,
                    'is_image' => true,
                    'content' => $image,
                ];
            } else {
                $results[$itemid] = [
                    'url' => null,
                    'is_image' => false,
                    'content' => $image,
                ];
            }
        }

        return $results;
    }

    /**
     * Returns the correct URL for the item image or formatted HTML for emojis.
     * Refactored to act as a wrapper for the bulk method.
     *
     * @param \stdClass $item The item object from DB.
     * @param \context $context The block context.
     * @return array Data array ['url', 'is_image', 'content'].
     */
    public static function get_item_display_data(\stdClass $item, \context $context): array {
        $results = self::get_items_display_data([$item->id => $item], $context);
        return $results[$item->id];
    }

    /**
     * Returns the class evolution image URL for a pre-calculated tier (1-5).
     *
     * Performs a cascade fallback: if no image is configured for the requested
     * tier, tries the previous tier until tier 1. When no file is found at a tier,
     * also checks the emoji_tier{N} field — if it contains an absolute URL (starts
     * with "http") it is treated as an image URL. Returns null when nothing is found.
     *
     * @param \stdClass $class The class object (must have ->id).
     * @param int $tier Desired tier, 1-5.
     * @param \context $context The block context.
     * @return string|null The image URL or null.
     */
    public static function get_class_evolution_image_by_tier(
        \stdClass $class,
        int $tier,
        \context $context
    ): ?string {
        $tier = max(1, min(5, $tier));
        $chosentier = $tier;
        $fs = get_file_storage();

        while ($chosentier >= 1) {
            $files = $fs->get_area_files(
                $context->id,
                'block_playerhud',
                'class_image_' . $chosentier,
                $class->id,
                'sortorder',
                false
            );

            foreach ($files as $f) {
                if (!$f->is_directory() && $f->get_filesize() > 0) {
                    return local\media::get_url($f);
                }
            }

            $emojifield = 'emoji_tier' . $chosentier;
            $emojivalue = $class->$emojifield ?? '';
            if (!empty($emojivalue) && strpos($emojivalue, 'http') === 0) {
                return $emojivalue;
            }

            $chosentier--;
        }

        return null;
    }

    /**
     * Returns the emoji character fallback for the given portrait tier (1-5).
     *
     * Cascades from the requested tier down to tier 1. Returns the first non-empty
     * emoji_tier{N} value that is NOT an absolute URL (i.e. an emoji character).
     * Returns null when no emoji is configured at any tier.
     *
     * @param \stdClass $class The class object (must have emoji_tier1..5 properties).
     * @param int $tier Desired tier, 1-5.
     * @return string|null The emoji character or null.
     */
    public static function get_class_portrait_emoji_by_tier(\stdClass $class, int $tier): ?string {
        $chosentier = max(1, min(5, $tier));

        while ($chosentier >= 1) {
            $emojifield = 'emoji_tier' . $chosentier;
            $emojivalue = $class->$emojifield ?? '';
            if (!empty($emojivalue) && strpos($emojivalue, 'http') !== 0) {
                return $emojivalue;
            }
            $chosentier--;
        }

        return null;
    }

    /**
     * Calculate the class portrait tier (1-5) based on completed story chapters.
     *
     * This is independent from the XP-based tier used for widget colour coding.
     * Mapping: 0 chapters → 1, 1 → 2, 2-3 → 3, 4-5 → 4, 6+ → 5.
     *
     * @param int $instanceid Block instance ID.
     * @param int $userid User ID.
     * @return int Portrait tier between 1 and 5.
     */
    public static function get_class_portrait_tier(int $instanceid, int $userid): int {
        global $DB;

        $progress = $DB->get_record(
            'block_playerhud_rpg_progress',
            ['blockinstanceid' => $instanceid, 'userid' => $userid]
        );

        if (!$progress || empty($progress->completed_chapters)) {
            return 1;
        }

        $completed = json_decode($progress->completed_chapters, true);

        if (!is_array($completed)) {
            return 1;
        }

        // One star per completed chapter, capped at five, so a freshly-assigned
        // character starts at a single star and reaches five stars at five chapters.
        return max(1, min(5, count($completed)));
    }

    /**
     * Check whether content (item, quest, or trade reward) is visible for the user's RPG class.
     *
     * An empty value or '0' in the required-class field means the content is public (no restriction).
     * Otherwise the stored value is a comma-separated list of class IDs; '0' in that list also
     * means public.
     *
     * @param string $requiredclassids Comma-separated class IDs allowed to see the content.
     * @param int    $userclassid      The current user's RPG class ID (0 if none selected).
     * @return bool True if the content should be visible to the user.
     */
    public static function is_visible_for_class(string $requiredclassids, int $userclassid): bool {
        if (empty($requiredclassids) || $requiredclassids === '0') {
            return true;
        }

        $allowedarray = explode(',', $requiredclassids);

        return in_array('0', $allowedarray) || in_array((string) $userclassid, $allowedarray);
    }

    /**
     * Removes one class id from a comma-separated list of allowed class ids.
     *
     * An empty result means no restriction is left, which the plugin writes as '0' (public). A
     * list that already contains '0' is public and is returned unchanged.
     *
     * @param string $csv The stored list, e.g. "3,7" or "0".
     * @param int $classid The class id to remove.
     * @return string The list without that id, or '0' when nothing is left.
     */
    public static function remove_class_from_list(string $csv, int $classid): string {
        $ids = array_filter(array_map('trim', explode(',', $csv)), static fn(string $id): bool => $id !== '');
        if (in_array('0', $ids, true)) {
            return $csv;
        }
        $kept = array_values(array_filter($ids, static fn(string $id): bool => (int) $id !== $classid));

        return $kept ? implode(',', $kept) : '0';
    }

    /**
     * The items of an instance as select options, disabled ones included and marked as such.
     *
     * A trade or quest can still reference an item that was disabled for a while. If the form
     * offered only enabled items, opening such a trade or quest would show an empty select for
     * that line and saving it would silently drop the item. The server accepts any item of the
     * instance, so the form now lists them all.
     *
     * @param int $instanceid Block instance ID.
     * @return string[] Display names keyed by item ID, in name order.
     */
    public static function get_item_select_options(int $instanceid): array {
        global $DB;

        $items = $DB->get_records(
            'block_playerhud_items',
            ['blockinstanceid' => $instanceid],
            'name ASC',
            'id, name, enabled'
        );
        $options = [];
        foreach ($items as $item) {
            $name = format_string($item->name);
            $options[$item->id] = $item->enabled ? $name : get_string('item_option_disabled', 'block_playerhud', $name);
        }

        return $options;
    }

    /**
     * The sentence that tells a teacher which quests were switched off by a deletion.
     *
     * @param \stdClass[] $quests The quests that were switched off (each with a name).
     * @param string $stringkey Language string that takes the list of names as its parameter.
     * @return string A space followed by the sentence, or '' when no quest was affected.
     */
    public static function disabled_quests_notice(array $quests, string $stringkey): string {
        if (!$quests) {
            return '';
        }
        $names = array_map(static fn(\stdClass $quest): string => s(self::plain_string($quest->name)), $quests);

        return ' ' . get_string($stringkey, 'block_playerhud', implode(', ', $names));
    }

    /**
     * Requires a block/playerhud capability and that the block is not hidden from the user.
     *
     * Denying moodle/block:view on the instance is Moodle's way of hiding a block from a role.
     * The profile section and the file serving already treat it that way; the student area, the
     * collection and trade pages and the student web services must too, or a student the teacher
     * hid the block from could still read the ranking and keep playing. Whoever may manage the
     * instance is not locked out, since the teacher needs to see the game to run it.
     *
     * @param \context_block $context The block instance context.
     * @param string $capability The block/playerhud capability the entry point needs.
     * @return void
     * @throws \required_capability_exception When either capability is missing.
     */
    public static function require_block_access(\context_block $context, string $capability): void {
        require_capability($capability, $context);
        if (!has_capability('block/playerhud:manage', $context)) {
            require_capability('moodle/block:view', $context);
        }
    }

    /**
     * The context of a PlayerHUD block instance, refusing the id of any other block.
     *
     * Capabilities of the course reach the context of every block in it, so the id of an HTML or
     * calendar block of the same course would pass every capability and course check, and the
     * page or web service would then write game data under an id the plugin never cleans up.
     *
     * @param int $instanceid Block instance ID received by the entry point.
     * @return \context_block
     * @throws \dml_missing_record_exception When the id is not a PlayerHUD block instance.
     */
    public static function get_block_context(int $instanceid): \context_block {
        global $DB;

        $DB->get_record('block_instances', ['id' => $instanceid, 'blockname' => 'playerhud'], 'id', MUST_EXIST);
        return \context_block::instance($instanceid);
    }

    /**
     * Tells whether the current user may edit one activity, checked in that activity's own context.
     *
     * Checking moodle/course:manageactivities in the course is not enough to rewrite an activity:
     * a role override on the activity itself can still forbid it, and Moodle's own editing
     * actions honour that override.
     *
     * @param int $cmid Course module ID.
     * @return bool True when the user holds moodle/course:manageactivities in the activity context.
     */
    public static function can_edit_activity(int $cmid): bool {
        $context = \context_module::instance($cmid, IGNORE_MISSING);

        return $context && has_capability('moodle/course:manageactivities', $context);
    }

    /**
     * Runs a piece of work whose writes must all be kept or all be undone.
     *
     * @param callable $work The work to run; its result is returned.
     * @return mixed What the work returned.
     * @throws \Throwable Whatever the work threw, after its writes were undone.
     */
    public static function in_transaction(callable $work): mixed {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $result = $work();
            $transaction->allow_commit();
            return $result;
        } catch (\Throwable $e) {
            if (!$transaction->is_disposed()) {
                $transaction->rollback($e);
            }
            throw $e;
        }
    }

    /**
     * Whether the current user may edit the activities of a course, needed to place a drop in one of them.
     *
     * @param int $courseid Course ID.
     * @return bool
     */
    public static function can_edit_course_activities(int $courseid): bool {
        return has_capability('moodle/course:manageactivities', \context_course::instance($courseid));
    }

    /**
     * Builds the failure result returned when the user may not edit the targeted activity.
     *
     * @return array Result structure with success false and the missing-capability message.
     */
    public static function activity_permission_failure(): array {
        return [
            'success' => false,
            'message' => get_string(
                'nopermissions',
                'error',
                get_capability_string('moodle/course:manageactivities')
            ),
        ];
    }

    /**
     * Returns the name of an AI provider as it is shown.
     *
     * The generic labels are stored in English (they are also the values already kept in older log rows) and
     * translated here; a brand name such as Gemini or Groq is shown as it is.
     *
     * @param string $stored The provider as stored or returned by the generator.
     * @return string
     */
    public static function provider_label(string $stored): string {
        $labels = [
            self::PROVIDER_COREAI => 'ai_provider_coreai',
            self::PROVIDER_CUSTOM => 'ai_provider_custom',
            self::PROVIDER_UNKNOWN => 'ai_provider_unknown',
            self::PROVIDER_ASSISTANT => 'ai_provider_assistant',
            '' => 'ai_provider_unknown',
        ];

        return isset($labels[$stored]) ? get_string($labels[$stored], 'block_playerhud') : $stored;
    }

    /**
     * Fits a name into the 255 characters its column holds.
     *
     * For names built from another one: an activity's name can be longer than that by itself, and a sentence around any
     * name adds to it. A name that fits is kept as it is; one that does not becomes plain text before being cut, so
     * the cut never leaves half a multilang tag behind.
     *
     * @param string $name The name to store.
     * @return string The name, 255 characters at most.
     */
    public static function fit_name(string $name): string {
        if (\core_text::strlen($name) <= self::NAME_MAXLENGTH) {
            return $name;
        }

        return \core_text::substr(self::plain_string($name), 0, self::NAME_MAXLENGTH);
    }

    /**
     * Returns a stored name or title as plain text, ready for a double-mustache template.
     *
     * The string filters (multilang, ...) are applied, then markup is stripped and entities are
     * decoded so the template can escape the text exactly once. format_string() alone cannot do
     * this: its result is HTML, and with the site setting "formatstringstriptags" off it goes
     * through the HTML cleaner and carries "&amp;" even when asked not to escape.
     *
     * @param string|null $string The stored text.
     * @param \context|null $context Context for the filters; defaults to the page context.
     * @return string Plain text, unescaped.
     */
    public static function plain_string(?string $string, ?\context $context = null): string {
        if ($string === null || $string === '') {
            return '';
        }

        $options = $context === null ? [] : ['context' => $context];
        $formatted = format_string($string, true, $options);

        return html_entity_decode(strip_tags($formatted), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Generates a unique drop code for a given block instance.
     *
     * Uses Moodle's random_string(6) (base-36, 2.17 billion combinations) and
     * retries until the code is not already in use within the same instance,
     * matching the strategy used by block_stash.
     *
     * @param int $blockinstanceid The block instance ID to scope uniqueness.
     * @return string A unique 6-character alphanumeric code (uppercase).
     */
    public static function generate_drop_code(int $blockinstanceid): string {
        global $DB;
        do {
            $code = strtoupper(random_string(6));
            $exists = $DB->record_exists('block_playerhud_drops', [
                'blockinstanceid' => $blockinstanceid,
                'code'            => $code,
            ]);
        } while ($exists);
        return $code;
    }

    /**
     * Whether a drop or a trade reached through a shortcode must come with its code (drop) or link signature (trade).
     *
     * Both are what only the content holding the shortcode shows; asking for them keeps a student from collecting a drop
     * or making a trade by its id alone, from content they cannot see or before it is placed anywhere. An older
     * filter_playerhud sends neither, so while the site runs one its links keep working as before; the site version of
     * the filter is not something a student can change.
     *
     * @return bool True when a request without the right code or signature is refused.
     */
    public static function shortcode_code_required(): bool {
        $version = get_config('filter_playerhud', 'version');
        return $version === false || (int) $version >= self::FILTER_SENDS_CODES;
    }

    /**
     * Refuses a code that does not match the stored one.
     *
     * An empty code passes only while shortcode_code_required() allows it. A code sent is always checked.
     *
     * @param string|null $stored Code stored on the drop or trade, null when the record does not exist.
     * @param string $code Code the request carries.
     * @return bool Whether the request may go on.
     */
    public static function shortcode_code_matches(?string $stored, string $code): bool {
        if ($code === '') {
            return !self::shortcode_code_required();
        }
        return $stored !== null && $stored !== '' && hash_equals(strtoupper($stored), strtoupper($code));
    }

    /**
     * Signs the link that makes a trade left out of the shop.
     *
     * The code of a trade only says which trade a shortcode shows: older trades keep the one derived from their id and
     * creation time, so from the link of one trade a student could work out the code of a neighbouring one. The link
     * carries this signature instead, made with a secret of the site that no page shows, so it cannot be worked out for
     * another trade.
     *
     * @param int $tradeid Trade ID.
     * @return string 16-character uppercase signature.
     */
    public static function trade_link_token(int $tradeid): string {
        return self::sign('trade:' . $tradeid);
    }

    /**
     * Signs a text with a secret of the site that no page shows, created the first time something is signed.
     *
     * @param string $subject What is signed, starting with its kind so that a signature is never good for another one.
     * @return string 16-character uppercase signature.
     */
    public static function sign(string $subject): string {
        $secret = (string) get_config('block_playerhud', 'tradelinksecret');
        if ($secret === '') {
            $secret = random_string(32);
            set_config('tradelinksecret', $secret, 'block_playerhud');
        }
        return strtoupper(substr(hash_hmac('sha256', $subject, $secret), 0, 16));
    }

    /**
     * Refuses a trade link whose signature does not match.
     *
     * An empty signature passes only while shortcode_code_required() allows it. A signature sent is always checked.
     *
     * @param int $tradeid Trade ID.
     * @param string $token Signature the request carries.
     * @return bool Whether the request may go on.
     */
    public static function trade_link_matches(int $tradeid, string $token): bool {
        if ($token === '') {
            return !self::shortcode_code_required();
        }
        return hash_equals(self::trade_link_token($tradeid), strtoupper($token));
    }

    /**
     * Builds an ORDER BY expression that sorts a column of stored keys by the labels the page shows for them.
     *
     * A column holding an internal key (a quest type number, a source tag) sorts by the key, which is not the order of
     * the translated labels a user reads. This ranks the keys by their labels, in the user's language, and sorts by the
     * rank.
     *
     * @param string $column Column holding the key.
     * @param array $labels Label shown for each key, keyed by the key.
     * @param string $prefix Prefix of the named parameters.
     * @return array [string $sql, array $params] Expression for ORDER BY; a key with no label sorts last.
     */
    public static function sql_order_by_label(string $column, array $labels, string $prefix): array {
        if (empty($labels)) {
            return [$column, []];
        }
        \core_collator::asort($labels);
        $sql = "CASE {$column}";
        $params = [];
        $rank = 0;
        foreach (array_keys($labels) as $key) {
            $rank++;
            $sql .= " WHEN :{$prefix}{$rank} THEN {$rank}";
            $params[$prefix . $rank] = $key;
        }
        $rank++;
        return [$sql . " ELSE {$rank} END", $params];
    }

    /**
     * The trade code filter_playerhud derived from the id before codes were stored.
     *
     * Kept as the code of every trade that had one this way, so shortcodes already written in course
     * content keep resolving; the concatenation mirrors the old filter exactly, null included.
     *
     * @param int $tradeid Trade ID.
     * @param int|string|null $timecreated Trade creation time as stored.
     * @return string 6-character uppercase code.
     */
    public static function legacy_trade_code(int $tradeid, $timecreated): string {
        return strtoupper(substr(md5($tradeid . '_' . $timecreated), 0, 6));
    }

    /**
     * Gives a new trade its shortcode code and stores it.
     *
     * Uses the id-derived code an older filter_playerhud would compute, so a site running a newer
     * block with an older filter still resolves new shortcodes; a random one only on a collision.
     *
     * @param int $tradeid ID of a trade already inserted.
     * @return string The stored code.
     */
    public static function assign_trade_code(int $tradeid): string {
        global $DB;
        $trade = $DB->get_record('block_playerhud_trades', ['id' => $tradeid], 'id, blockinstanceid, timecreated', MUST_EXIST);
        $code = self::legacy_trade_code((int) $trade->id, $trade->timecreated);
        $params = ['bi' => $trade->blockinstanceid, 'id' => $trade->id];
        $taken = 'blockinstanceid = :bi AND code = :code AND id <> :id';
        while ($DB->record_exists_select('block_playerhud_trades', $taken, $params + ['code' => $code])) {
            $code = strtoupper(random_string(6));
        }
        $DB->set_field('block_playerhud_trades', 'code', $code, ['id' => $trade->id]);
        return $code;
    }

    /**
     * Finds the course module ID of the course's own news/announcements forum, if one exists.
     *
     * @param int $courseid Course ID.
     * @return int|null The forum's cmid, or null when the course has no news forum.
     */
    public static function find_news_forum_cmid(int $courseid): ?int {
        $forum = self::find_news_forum($courseid);

        return $forum ? (int) $forum->cmid : null;
    }

    /**
     * Finds the course's own news/announcements forum, if one exists.
     *
     * A forum the teacher has deleted stays in the database until the cron removes it, and is not returned.
     *
     * @param int $courseid Course ID.
     * @return \stdClass|null The forum's id, intro and cmid, or null when the course has no news forum.
     */
    public static function find_news_forum(int $courseid): ?\stdClass {
        global $DB;

        $sql = "SELECT f.id, f.intro, cm.id AS cmid
                  FROM {forum} f
                  JOIN {course_modules} cm ON cm.instance = f.id
                  JOIN {modules} m ON m.id = cm.module
                 WHERE m.name = 'forum'
                   AND f.course = :courseid
                   AND f.type = 'news'
                   AND cm.deletioninprogress = 0
              ORDER BY cm.id ASC";
        $forums = $DB->get_records_sql($sql, ['courseid' => $courseid], 0, 1);

        return $forums ? reset($forums) : null;
    }

    /**
     * Build the HTML that replaces the user picture when an avatar item is equipped.
     *
     * @param \stdClass $item The equipped item record.
     * @param \context $context Block context.
     * @param \renderer_base $output Renderer.
     * @param array|null $media Entry of get_items_display_data() for the item, when a list was already loaded: without
     *     it every call reads the whole image area of the block.
     * @return string HTML string.
     */
    public static function get_avatar_html(
        \stdClass $item,
        \context $context,
        \renderer_base $output,
        ?array $media = null
    ): string {
        $media ??= self::get_item_display_data($item, $context);

        if ($media['is_image']) {
            return html_writer::img(
                $media['url'],
                '',
                ['class' => 'ph-avatar-img rounded-circle shadow-sm', 'aria-hidden' => 'true']
            );
        }

        // The html_writer tag() call does not escape its content, and strip_tags() leaves a lone "<" or "&" behind.
        $emoji = s(strip_tags($media['content']));
        return html_writer::tag(
            'div',
            html_writer::tag('span', $emoji, ['aria-hidden' => 'true']),
            ['class' => 'ph-avatar-emoji rounded-circle shadow-sm']
        );
    }

    /**
     * Sanitize a rich-text value submitted via a Moodle 'editor' form element.
     *
     * Restricts the value to a small allowlist of inline formatting tags before running
     * it through Moodle's own HTML cleaner. This is defense in depth against an admin or
     * editingteacher pasting fully rendered page markup into the field — e.g. copying the
     * visible text out of an already-open modal also drags along its surrounding
     * <div class="modal">...<div class="modal-content"> skeleton, which Moodle's default
     * purifier profile keeps untouched (div/class are ordinary allowed HTML) and which
     * then renders as a nested modal-in-modal when later reinjected via {{{description}}}.
     *
     * @param string $html Raw HTML submitted by the rich-text editor.
     * @return string Sanitized HTML safe to persist and later render with format_text().
     */
    public static function sanitize_rich_description(string $html): string {
        $stripped = strip_tags($html, self::RICH_TEXT_TAGS);
        return clean_param($stripped, PARAM_CLEANHTML);
    }

    /**
     * Sanitize the content of a story scene submitted via its 'editor' form element.
     *
     * Same allowlist as sanitize_rich_description() plus images, so a scene can carry an
     * illustration. div and class stay out, so the pasted modal skeleton that allowlist guards
     * against is still removed. Run it on the editor text before
     * file_postupdate_standard_editor(), while image sources are still real draft-file URLs:
     * PARAM_CLEANHTML drops event handler attributes, javascript: sources and data: images.
     *
     * @param string $html Raw HTML submitted by the scene editor.
     * @return string Sanitized HTML safe to persist and later render with format_text().
     */
    public static function sanitize_scene_content(string $html): string {
        $stripped = strip_tags($html, self::RICH_TEXT_TAGS . '<img>');
        return clean_param($stripped, PARAM_CLEANHTML);
    }

    /**
     * Format an item quantity compactly for display (1000 -> "1k", 1500 -> "1.5k",
     * 1000000 -> "1M"), leaving values under a thousand as plain numbers.
     *
     * The exact value is never lost by this call — callers keep it available separately
     * (e.g. in a data-count attribute) for tooltips or accessible text.
     *
     * @param int $value Value to format.
     * @return string Compact representation.
     */
    public static function format_compact_number(int $value): string {
        $abs  = abs($value);
        $sign = $value < 0 ? '-' : '';

        if ($abs >= 1000000) {
            $short = format_float($abs / 1000000, 1, true, true);
            return $sign . $short . 'M';
        }

        if ($abs >= 1000) {
            $short = format_float($abs / 1000, 1, true, true);
            return $sign . $short . 'k';
        }

        return (string)$value;
    }

    /**
     * Builds the collection-count text for a drop, e.g. "Collection 1 of 2" or, for an
     * unlimited drop, "Collection 7 of ∞" — the real collection count is shown either way,
     * only the denominator differs.
     *
     * $events (how many times the drop was collected) is compared against maxusage, never a
     * unit total: maxusage limits collection EVENTS, not units, so a drop whose value-per-
     * collection is greater than 1 would otherwise appear to reach its usage limit after fewer
     * real collections than configured.
     *
     * @param int $events Number of times the drop was collected.
     * @param int $maxusage Maximum collection events allowed (0 = unlimited).
     * @return string Human-readable collection-count text.
     */
    public static function format_drop_progress_count(int $events, int $maxusage): string {
        if ($maxusage <= 0) {
            return get_string('drop_progress_count_infinite', 'block_playerhud', $events);
        }

        return get_string('drop_progress_count', 'block_playerhud', (object) [
            'count' => $events,
            'maxusage' => $maxusage,
        ]);
    }

    /**
     * Builds the compact collection-count text for a drop's corner badge, e.g. "1 of 2" or,
     * for an unlimited drop, "7 of ∞" — the same figures as format_drop_progress_count(), just
     * without the leading "Collection" word. The card badge has little horizontal room, and the
     * word is redundant once the number already sits next to the item's icon and collect button.
     *
     * @param int $events Number of times the drop was collected.
     * @param int $maxusage Maximum collection events allowed (0 = unlimited).
     * @return string Compact collection-count text.
     */
    public static function format_drop_progress_badge(int $events, int $maxusage): string {
        if ($maxusage <= 0) {
            return get_string('drop_progress_badge_infinite', 'block_playerhud', $events);
        }

        return get_string('drop_progress_badge', 'block_playerhud', (object) [
            'count' => $events,
            'maxusage' => $maxusage,
        ]);
    }

    /**
     * Builds the per-collection quantity text for a drop, e.g. "Qty/collection: 2".
     *
     * Deliberately the drop's configured value-per-collection, not a running total of what the
     * student has accumulated from it — this describes the collection POINT itself (what
     * collecting it now would grant), which is a different question from "how much do I own in
     * total" (answered by the inventory/backpack view, which does sum across every source).
     *
     * @param int $value Quantity granted per collection (the drop's own configured value).
     * @return string Human-readable quantity text.
     */
    public static function format_drop_qty_per_collection(int $value): string {
        return get_string('drop_qty_per_collection', 'block_playerhud', $value);
    }

    /**
     * Puts a list of rows in the order of a name shown to the user, following the rules of the language.
     *
     * Accented letters take their place in the alphabet and numbers sort by value. A usort() by another
     * criterion can follow: it is stable, so rows that tie keep this order.
     *
     * @param array[] $rows Rows to sort.
     * @param string $key Key of the name in each row.
     * @return array[] The sorted rows, reindexed.
     */
    public static function sort_by_name(array $rows, string $key): array {
        \core_collator::asort_array_of_arrays_by_key($rows, $key, \core_collator::SORT_NATURAL);
        return array_values($rows);
    }

    /**
     * Decodes a block instance's configuration, whatever state configdata is in.
     *
     * A block added through the interface stores an empty string until it is first configured,
     * while one created by the data generator, a script or another plugin may store NULL. Both,
     * and any value that does not decode to an object, give an empty configuration.
     *
     * @param \stdClass $blockinstance block_instances record (configdata is read).
     * @return \stdClass The configuration; empty when there is none.
     */
    public static function get_block_config(\stdClass $blockinstance): \stdClass {
        $raw = base64_decode($blockinstance->configdata ?? '', true);
        $config = ($raw !== false && $raw !== '') ? unserialize_object($raw) : null;
        return is_object($config) ? $config : new \stdClass();
    }

    /**
     * The custom help text of a block, which its configuration keeps as an editor value or as a plain string.
     *
     * @param \stdClass $config Block configuration.
     * @return string Empty when there is none.
     */
    public static function get_help_text(\stdClass $config): string {
        $help = $config->help_content ?? '';
        return is_array($help) ? (string) ($help['text'] ?? '') : (string) $help;
    }

    /**
     * Stores the custom help text in a block configuration, keeping the shape the value already has.
     *
     * @param \stdClass $config Block configuration, changed in place.
     * @param string $text New text.
     * @return void
     */
    public static function set_help_text(\stdClass $config, string $text): void {
        if (is_array($config->help_content ?? null)) {
            $config->help_content['text'] = $text;
        } else {
            $config->help_content = $text;
        }
    }

    /**
     * Brings an activity's calendar events up to date after its text was changed directly.
     *
     * Activities that copy their description into calendar events (assignment, quiz, lesson,
     * feedback and others) do it in their update hook, which a direct write to the table skips.
     * Without this the event keeps the old text, and the next ordinary edit of the activity copies
     * the new text over it. Activities without such a callback have no events to refresh.
     *
     * @param string $modname Module name, e.g. assign.
     * @param int $cmid Course module ID.
     * @param int $courseid Course ID.
     * @return void
     */
    public static function refresh_activity_events(string $modname, int $cmid, int $courseid): void {
        global $DB;

        $callback = component_callback_exists('mod_' . $modname, 'refresh_events');
        if (!$callback) {
            return;
        }

        $cm = get_coursemodule_from_id($modname, $cmid, $courseid);
        $instance = $cm ? $DB->get_record($modname, ['id' => $cm->instance]) : false;
        if (!$instance) {
            return;
        }

        // A failure in another plugin's refresh must not undo the shortcode edit that already happened.
        try {
            $callback($courseid, $instance, $cm);
        } catch (\Throwable $e) {
            debugging('block_playerhud: refreshing the events of ' . $modname . ' ' . $cmid . ' failed: '
                . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /** @var string[] The block setting that turns each student-side feature on or off. */
    private const FEATURE_FLAGS = [
        'items'   => 'enable_items',
        'quests'  => 'enable_quests',
        'rpg'     => 'enable_rpg',
        'ranking' => 'enable_ranking',
    ];

    /** @var string[] The feature each tab of the student area belongs to. */
    private const TAB_FEATURES = [
        'collection' => 'items',
        'shop'       => 'items',
        'quests'     => 'quests',
        'chapters'   => 'rpg',
        'ranking'    => 'ranking',
    ];

    /** @var string[] Tabs offered as the landing page, in order, when the requested one is not available. */
    private const LANDING_TABS = ['collection', 'quests', 'chapters', 'ranking', 'history'];

    /**
     * Tells whether the teacher left a feature turned on in the block settings.
     *
     * A setting that was never saved counts as on, like the block's own defaults.
     *
     * @param \stdClass $config The block configuration.
     * @param string $feature One of items, quests, rpg or ranking.
     * @return bool True when the feature is on.
     */
    public static function config_feature_enabled(\stdClass $config, string $feature): bool {
        $flag = self::FEATURE_FLAGS[$feature];
        return !isset($config->{$flag}) || !empty($config->{$flag});
    }

    /**
     * Tells whether a feature is turned on for a block instance.
     *
     * @param int $instanceid Block instance ID.
     * @param string $feature One of items, quests, rpg or ranking.
     * @return bool True when the feature is on.
     */
    public static function is_feature_enabled(int $instanceid, string $feature): bool {
        global $DB;

        $blockinstance = $DB->get_record('block_instances', ['id' => $instanceid]);
        $config = $blockinstance ? self::get_block_config($blockinstance) : new \stdClass();

        return self::config_feature_enabled($config, $feature);
    }

    /**
     * Refuses an action of a feature the teacher turned off.
     *
     * The tabs of a disabled feature are only hidden from the navigation, which is not enforcement:
     * the services and pages behind them are reachable with a saved URL or a direct call.
     *
     * @param int $instanceid Block instance ID.
     * @param string $feature One of items, quests, rpg or ranking.
     * @return void
     * @throws \moodle_exception When the feature is off.
     */
    public static function require_feature(int $instanceid, string $feature): void {
        if (!self::is_feature_enabled($instanceid, $feature)) {
            throw new \moodle_exception('error_feature_disabled', 'block_playerhud');
        }
    }

    /**
     * The tab of the student area to show: the requested one, or the first available landing tab
     * when it was not asked for or belongs to a feature the teacher turned off.
     *
     * Values that are not tabs (the ranking privacy toggle) pass through untouched.
     *
     * @param string $requested The tab parameter of the request.
     * @param \stdClass $config The block configuration.
     * @return string The tab to show.
     */
    public static function resolve_student_tab(string $requested, \stdClass $config): string {
        $feature = self::TAB_FEATURES[$requested] ?? null;
        if ($requested !== '' && ($feature === null || self::config_feature_enabled($config, $feature))) {
            return $requested;
        }

        foreach (self::LANDING_TABS as $tab) {
            $landingfeature = self::TAB_FEATURES[$tab] ?? null;
            if ($landingfeature === null || self::config_feature_enabled($config, $landingfeature)) {
                return $tab;
            }
        }

        return 'history';
    }

    /**
     * The highest level a player of the instance can reach, 20 when the block was never configured.
     *
     * @param int $instanceid Block instance ID.
     * @return int The configured maximum level, at least 1.
     */
    public static function get_max_levels(int $instanceid): int {
        global $DB;

        $blockinstance = $DB->get_record('block_instances', ['id' => $instanceid]);
        $config = $blockinstance ? self::get_block_config($blockinstance) : new \stdClass();
        $maxlevels = (int) ($config->max_levels ?? 20);

        return $maxlevels > 0 ? $maxlevels : 20;
    }
}
