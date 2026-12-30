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
 * Timer logic for PlayerHUD Block.
 *
 * @module     block_playerhud/timers
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['jquery'], ($) => {
    return {
        /**
         * Starts the countdowns of the page.
         *
         * @param {Object} strings Labels, plus "now": the server time in Unix seconds when the page was built.
         */
        init: function(strings) {
            // Avoid running multiple intervals if init is called multiple times.
            if (window.phTimerInterval) {
                return;
            }

            // The deadlines come from the server, so they are counted against its clock: a device whose clock runs fast
            // would see them expire early and reload a page that still has to wait. Filters before "now" send nothing.
            const offset = strings.now ? (strings.now * 1000) - Date.now() : 0;
            let firstRun = true;

            // Update function.
            const updateTimers = () => {
                const now = Math.floor((Date.now() + offset) / 1000);
                let reloadNeeded = false;

                $('.ph-timer').each(function() {
                    const el = $(this);
                    // If already marked for reloading, skip.
                    if (el.data('reloading')) {
                        return;
                    }

                    const deadline = parseInt(el.attr('data-deadline'));
                    if (isNaN(deadline)) {
                        return;
                    }

                    const diff = deadline - now;
                    if (diff <= 0) {
                        // --- TIME UP ---
                        el.text(strings.ready);
                        el.removeClass('text-muted').addClass('text-success fw-bold');

                        // Mark element to avoid processing again.
                        el.data('reloading', true);
                        // One that is already over as the page opens would be over again after a reload, in a loop.
                        reloadNeeded = reloadNeeded || !firstRun;

                    } else {
                        // --- COUNTING ---
                        const m = Math.floor(diff / 60);
                        const s = diff % 60;
                        const timeString = `${m} ${strings.min} ${s < 10 ? '0' : ''}${s} ${strings.sec}`;

                        // Logic: Check if label "Next collection..." should be hidden.
                        // If data-no-label attribute exists, use empty string.
                        const showLabel = !el.attr('data-no-label');
                        const label = (showLabel && strings.label) ? `${strings.label} ` : '';

                        el.text(label + timeString);
                    }
                });

                firstRun = false;

                // If any timer finished, schedule page reload.
                if (reloadNeeded) {
                    setTimeout(() => {
                        location.reload();
                    }, 1500); // Wait 1.5 seconds before reloading.
                }
            };

            // Start loop (1 second).
            window.phTimerInterval = setInterval(updateTimers, 1000);
            // Run immediately.
            updateTimers();
        }
    };
});
