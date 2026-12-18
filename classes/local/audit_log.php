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
 * Shared audit log query for block_playerhud.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\local;

use moodle_url;

/**
 * Builds the combined item/trade/quest audit log query.
 *
 * Extracted from the teacher's Reports tab and the student's own History tab, which used to
 * keep two independent copies of this query. Both renderers call get_logs() for the raw,
 * paginated data, then keep their own presentation loop (badge classes, icons, and the
 * teacher-only revoke link), since that part genuinely differs between the two views.
 *
 * @package block_playerhud
 */
class audit_log {
    /** @var array Language string of the Type column for each event type. */
    private const TYPE_STRINGS = [
        'item' => 'report_type_item',
        'item_revoked' => 'report_type_revoked',
        'item_consumed' => 'report_type_consumed',
        'trade' => 'report_type_trade',
        'quest' => 'report_type_quest',
    ];

    /**
     * The text the Type column shows for an event type.
     *
     * @param string $eventtype The event_type column of a log row.
     * @return string Translated label.
     */
    public static function type_label(string $eventtype): string {
        return get_string(self::TYPE_STRINGS[$eventtype] ?? 'report_type_other', 'block_playerhud');
    }

    /**
     * The text the Details column shows for a stored details key.
     *
     * @param string $details The details column of a log row: an item's source tag, or the fixed key of a trade or quest.
     * @return string Translated label, or the key itself when it has no string.
     */
    public static function detail_label(string $details): string {
        if ($details === 'trade_completed') {
            return get_string('report_status_transaction', 'block_playerhud');
        }
        if ($details === 'quest_claim') {
            return get_string('quest_status_completed', 'block_playerhud');
        }
        $key = 'report_src_' . $details;
        return get_string_manager()->string_exists($key, 'block_playerhud') ? get_string($key, 'block_playerhud') : $details;
    }

    /**
     * Get the paginated, filtered and sorted audit log for a single student.
     *
     * @param int $instanceid The block instance ID.
     * @param int $userid The student whose log is being read.
     * @param int $page Current page.
     * @param string $sort Sort column.
     * @param string $dir Sort direction.
     * @param string $filtertype Type filter.
     * @param string $filtertext Text filter.
     * @param int $showall Show all records flag.
     * @param moodle_url $baseurl Base URL for pagination.
     * @param \core\output\core_renderer|\core\output\bootstrap_renderer $output The renderer used
     *        to build the paging bar. May still be the bootstrap_renderer stand-in when called
     *        from the teacher's Reports tab, since manage.php builds tab content before calling
     *        $OUTPUT->header().
     * @return array {logs: \stdClass[], paging_bar: string, total: int, limitfrom: int}.
     *
     * The returned 'details' and 'event_type' columns are keys: detail_label() and type_label()
     * give the text the pages show, and the text filter and the sort on those columns use it.
     * block_playerhud_stack_log's own 'source' column is reused both as a grant's origin tag ('map',
     * 'playerwords'...) and, via external_items::consume(), as a spend's origin tag — the same
     * literal tag either way. A 'consumed_' prefix is added here whenever the row is a spend
     * (delta < 0) from anything other than the generic 'consumed'/'revoked' sources, so a caller-specific tag
     * like 'playerwords' resolves to a distinct report_src_consumed_playerwords string instead of
     * colliding with the grant-side report_src_playerwords string.
     */
    public static function get_logs(
        int $instanceid,
        int $userid,
        int $page,
        string $sort,
        string $dir,
        string $filtertype,
        string $filtertext,
        int $showall,
        moodle_url $baseurl,
        \core\output\core_renderer|\core\output\bootstrap_renderer $output
    ): array {
        global $DB;

        $concatitem  = $DB->sql_concat("'item_'", "inv.id");
        $concattrade = $DB->sql_concat("'trade_'", "tl.id");
        $concatquest = $DB->sql_concat("'quest_'", "ql.id");
        $concatstack = $DB->sql_concat("'stack_'", "sl.id");
        $concatconsumedsrc = $DB->sql_concat("'consumed_'", "sl.source");

        $innersql = "
            SELECT {$concatitem} AS uniqueid,
                   CASE WHEN inv.source = 'revoked' THEN 'item_revoked'
                        WHEN inv.source = 'consumed' THEN 'item_consumed'
                        ELSE 'item' END AS event_type,
                   i.name AS object_name, inv.timecreated,
                   inv.source AS details, i.image AS icon,
                   CASE
                       WHEN inv.source = 'revoked' THEN -inv.xpawarded
                       ELSE inv.xpawarded
                   END AS xp_gained,
                   i.id AS itemid, inv.id AS inventory_id, 0 AS trade_id, 0 AS stack_log_id,
                   CASE WHEN inv.source IN ('revoked', 'consumed') THEN -1 ELSE 1 END AS qty,
                   0 AS timerevoked
              FROM {block_playerhud_inventory} inv
              JOIN {block_playerhud_items} i ON inv.itemid = i.id
             WHERE inv.userid = :u1 AND i.blockinstanceid = :p1
            UNION ALL
            SELECT {$concattrade} AS uniqueid, 'trade' AS event_type, t.name AS object_name, tl.timecreated,
                   'trade_completed' AS details, '⚖️' AS icon, 0 AS xp_gained, 0 AS itemid,
                   0 AS inventory_id, t.id AS trade_id, 0 AS stack_log_id, 0 AS qty, 0 AS timerevoked
              FROM {block_playerhud_trade_log} tl
              JOIN {block_playerhud_trades} t ON tl.tradeid = t.id
             WHERE tl.userid = :u2 AND t.blockinstanceid = :p2
            UNION ALL
            SELECT {$concatquest} AS uniqueid, 'quest' AS event_type, q.name AS object_name, ql.timecreated,
                   'quest_claim' AS details, q.image_done AS icon, ql.xpawarded AS xp_gained,
                   0 AS itemid, 0 AS inventory_id, 0 AS trade_id, 0 AS stack_log_id, 0 AS qty,
                   0 AS timerevoked
              FROM {block_playerhud_quest_log} ql
              JOIN {block_playerhud_quests} q ON ql.questid = q.id
             WHERE ql.userid = :u3 AND q.blockinstanceid = :p3
            UNION ALL
            SELECT {$concatstack} AS uniqueid,
                   CASE WHEN sl.source = 'revoked' THEN 'item_revoked'
                        WHEN sl.delta < 0 THEN 'item_consumed'
                        ELSE 'item' END AS event_type,
                   i.name AS object_name, sl.timecreated,
                   CASE
                       WHEN sl.delta < 0 AND sl.source NOT IN ('consumed', 'revoked') THEN {$concatconsumedsrc}
                       ELSE sl.source
                   END AS details, i.image AS icon,
                   CASE
                       WHEN sl.source = 'revoked' THEN -sl.xpawarded
                       ELSE sl.xpawarded
                   END AS xp_gained,
                   i.id AS itemid, 0 AS inventory_id, 0 AS trade_id, sl.id AS stack_log_id,
                   sl.delta AS qty, sl.timerevoked
              FROM {block_playerhud_stack_log} sl
              JOIN {block_playerhud_items} i ON sl.itemid = i.id
             WHERE sl.userid = :u4 AND i.blockinstanceid = :p4";

        $params = [
            'u1' => $userid,
            'p1' => $instanceid,
            'u2' => $userid,
            'p2' => $instanceid,
            'u3' => $userid,
            'p3' => $instanceid,
            'u4' => $userid,
            'p4' => $instanceid,
        ];

        $allowedsorts = ['timecreated', 'event_type', 'object_name', 'xp_gained', 'details'];
        if (!in_array($sort, $allowedsorts)) {
            $sort = 'timecreated';
        }
        $dir = (strtoupper($dir) === 'ASC') ? 'ASC' : 'DESC';

        // The Type and Details columns store keys and show translated labels: the text filter and the sort work on
        // the labels, the ones the student or teacher reads.
        $detaillabels = [];
        if (!empty($filtertext) || $sort === 'details') {
            foreach ($DB->get_fieldset_sql("SELECT DISTINCT details FROM ($innersql) combined_log", $params) as $details) {
                $detaillabels[(string) $details] = self::detail_label((string) $details);
            }
        }
        $typelabels = array_map(fn(string $key): string => get_string($key, 'block_playerhud'), self::TYPE_STRINGS);

        $where = "1=1";
        if (!empty($filtertype)) {
            $where .= " AND event_type = :ftype";
            $params['ftype'] = $filtertype;
        }
        if (!empty($filtertext)) {
            $needle = \core_text::strtolower($filtertext);
            $contains = fn(string $label): bool => \core_text::strpos(\core_text::strtolower($label), $needle) !== false;
            $conditions = [$DB->sql_like('object_name', ':ftext', false, false)];
            $params['ftext'] = '%' . $DB->sql_like_escape($filtertext) . '%';
            $details = array_keys(array_filter($detaillabels, $contains));
            if ($details) {
                [$insql, $inparams] = $DB->get_in_or_equal($details, SQL_PARAMS_NAMED, 'fdet');
                $conditions[] = "details $insql";
                $params += $inparams;
            }
            $types = array_keys(array_filter($typelabels, $contains));
            if ($types) {
                [$insql, $inparams] = $DB->get_in_or_equal($types, SQL_PARAMS_NAMED, 'ftyp');
                $conditions[] = "event_type $insql";
                $params += $inparams;
            }
            $where .= ' AND (' . implode(' OR ', $conditions) . ')';
        }

        $orderby = $sort;
        $orderparams = [];
        if ($sort === 'details') {
            [$orderby, $orderparams] = \block_playerhud\utils::sql_order_by_label('details', $detaillabels, 'odet');
        } else if ($sort === 'event_type') {
            [$orderby, $orderparams] = \block_playerhud\utils::sql_order_by_label('event_type', $typelabels, 'otyp');
        }

        $sqlcount = "SELECT COUNT(1) FROM ($innersql) combined_log WHERE $where";
        $totalrecords = $DB->count_records_sql($sqlcount, $params);

        $perpage = 30;
        if ($showall) {
            $limitfrom = 0;
            $limitnum = 0;
            $perpage = ($totalrecords > 0) ? $totalrecords : 30;
        } else {
            $limitfrom = $page * $perpage;
            $limitnum = $perpage;
        }

        // The unique id of each row breaks ties: a page must not repeat or skip rows with the same value.
        $sql = "SELECT * FROM ($innersql) combined_log WHERE $where ORDER BY {$orderby} {$dir}, uniqueid {$dir}";
        $logs = $DB->get_records_sql($sql, $params + $orderparams, $limitfrom, $limitnum);

        $pagingbar = $output->paging_bar($totalrecords, $page, $perpage, $baseurl);

        return [
            'logs' => $logs,
            'paging_bar' => $pagingbar,
            'total' => $totalrecords,
            'limitfrom' => $limitfrom,
        ];
    }
}
