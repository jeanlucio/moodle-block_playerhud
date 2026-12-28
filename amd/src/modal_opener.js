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
 * Opens a Bootstrap modal of the page, always through the same instance.
 *
 * Building a new Bootstrap modal on every click leaves the listeners of the previous one behind
 * (Bootstrap 5 adds one to the window for each instance), so the instance is kept per element.
 *
 * @module     block_playerhud/modal_opener
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define([], () => {
    'use strict';

    // Bootstrap 4 (Moodle 4.5) does not register an instance built with "new", so it is kept here.
    const instances = new WeakMap();

    return {
        /**
         * Moves the modal to the body and shows it.
         *
         * Bootstrap is required lazily: as a dependency of the module it breaks the module
         * definition on Moodle 4.5.
         *
         * @param {?HTMLElement} modalEl The modal element; nothing happens when it is missing.
         */
        open: (modalEl) => {
            if (!modalEl) {
                return;
            }
            document.body.appendChild(modalEl);
            require(['theme_boost/bootstrap/modal'], (BootstrapModal) => {
                if (!instances.has(modalEl)) {
                    instances.set(modalEl, new BootstrapModal(modalEl));
                }
                instances.get(modalEl).show();
            });
        },
    };
});
