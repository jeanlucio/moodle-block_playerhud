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
 * Database stand-in that lets another request change a table at the worst moment.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\tests;

/**
 * Forwards every call to the real database and applies a change just before the first write to a table.
 *
 * That is what a request sees when its first write to a row waits for another one to commit: everything
 * it read before the write is out of date, and everything it reads after it is not. Code that reads a
 * balance, writes, and trusts the first reading loses the other change; code that reserves the row with a
 * write and only then reads the balance keeps it.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class racing_database {
    /** @var string[] Methods that write to existing rows, all taking the table as their first argument. */
    private const WRITES = ['set_field', 'set_field_select', 'update_record'];

    /** @var \moodle_database The real database. */
    private \moodle_database $db;

    /** @var string Table whose first write is raced. */
    private string $table;

    /** @var string[] Methods that count as a write to the table. */
    private array $writes;

    /** @var \Closure|null The change of the other request, null once applied. */
    private ?\Closure $change;

    /**
     * Wraps the real database.
     *
     * @param \moodle_database $db The real database.
     * @param string $table Table whose first write is raced.
     * @param \Closure $change The change of the other request; receives the real database.
     * @param string[] $writes Methods that count as a write.
     */
    private function __construct(\moodle_database $db, string $table, \Closure $change, array $writes) {
        $this->db = $db;
        $this->table = $table;
        $this->change = $change;
        $this->writes = $writes;
    }

    /**
     * Runs a piece of work while another request changes a table just before the first write to it.
     *
     * @param string $table Table whose first write is raced.
     * @param \Closure $change The change of the other request; receives the real database.
     * @param \Closure $work The code under test.
     * @param string[] $writes Methods that count as a write; a change that throws on a deletion stands in for a
     *     request that stops there.
     * @return mixed What the work returned.
     */
    public static function run(string $table, \Closure $change, \Closure $work, array $writes = self::WRITES): mixed {
        global $DB;

        $real = $DB;
        $DB = new self($real, $table, $change, $writes);
        try {
            return $work();
        } finally {
            $DB = $real;
        }
    }

    /**
     * Forwards a call, applying the pending change first when it is the raced write.
     *
     * @param string $method Method name.
     * @param array $arguments Arguments of the call.
     * @return mixed
     */
    public function __call(string $method, array $arguments): mixed {
        if ($this->change !== null && $arguments && $arguments[0] === $this->table && in_array($method, $this->writes, true)) {
            $change = $this->change;
            $this->change = null;
            $change($this->db);
        }
        return $this->db->$method(...$arguments);
    }
}
