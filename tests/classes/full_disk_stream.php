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
 * File stand-in for a disk that fills up.
 *
 * @package    block_playerhud
 * @category   test
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_playerhud\tests;

/**
 * Stream wrapper that opens like any file and then keeps only as many bytes as it is told to.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class full_disk_stream {
    /** @var string Protocol the wrapper answers to. */
    public const PROTOCOL = 'playerhudfulldisk';

    /** @var int Bytes that still fit on the disk. */
    public static int $space = 0;

    /** @var bool Whether what was written can be flushed. */
    public static bool $flushes = true;

    /** @var bool Whether the file exists. */
    public static bool $exists = false;

    /** @var resource|null Stream context, set by PHP. */
    public $context;

    /**
     * Registers the wrapper and empties the disk.
     *
     * @param int $space Bytes that fit on the disk.
     * @param bool $flushes Whether what was written can be flushed.
     * @return string Path of a file on that disk.
     */
    public static function start(int $space, bool $flushes = true): string {
        if (!in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }
        self::$space = $space;
        self::$flushes = $flushes;
        self::$exists = false;

        return self::PROTOCOL . '://copy.json';
    }

    /**
     * Opens the file, which works even on a full disk.
     *
     * @return bool
     */
    public function stream_open(): bool {
        self::$exists = true;
        return true;
    }

    /**
     * Keeps what fits.
     *
     * @param string $data Data to write.
     * @return int Bytes kept.
     */
    public function stream_write(string $data): int {
        $kept = min(strlen($data), self::$space);
        self::$space -= $kept;
        return $kept;
    }

    /**
     * Flushes what was written.
     *
     * @return bool
     */
    public function stream_flush(): bool {
        return self::$flushes;
    }

    /**
     * Describes the file, or says that it does not exist.
     *
     * @return array|false
     */
    public function url_stat(): array|false {
        return self::$exists ? ['mode' => 0100644, 'size' => 0] : false;
    }

    /**
     * Deletes the file.
     *
     * @return bool
     */
    public function unlink(): bool {
        self::$exists = false;
        return true;
    }
}
