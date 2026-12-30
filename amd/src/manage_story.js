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
 * Manage story AMD module — chapter delete confirmation and teacher preview.
 *
 * @module     block_playerhud/manage_story
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/ajax', 'core/notification', 'jquery', 'block_playerhud/ws_error'], (Ajax, Notification, $, WsError) => {

    let instanceid = 0;
    let courseid = 0;
    let strings = {};

    let testModal = null;
    let testContent = null;
    let testChoices = null;

    /**
     * Open the test/preview modal.
     */
    /**
     * Show a loading spinner in the test modal body.
     */
    function showTestLoader() {
        if (testContent) {
            testContent.innerHTML =
                '<div class="text-center text-muted py-5">' +
                '<i class="fa fa-circle-o-notch fa-spin fa-3x" aria-hidden="true"></i>' +
                '</div>';
        }
        if (testChoices) {
            testChoices.innerHTML = '';
        }
    }

    /**
     * Build a close button for the modal footer.
     *
     * @return {HTMLButtonElement} Close button element.
     */
    function buildCloseBtn() {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-secondary';
        btn.setAttribute('data-bs-dismiss', 'modal');
        btn.setAttribute('data-dismiss', 'modal');
        btn.textContent = strings.close;
        return btn;
    }

    /**
     * Build the notice that the preview reached the end of the chapter.
     *
     * @param {string} message The text of the notice.
     * @param {boolean} large True when it stands in for the scene, false when it goes below one.
     * @return {HTMLDivElement} The notice.
     */
    const buildFinishedNotice = (message, large) => {
        const icon = document.createElement('i');
        icon.className = `fa fa-check-circle text-success ${large ? 'fa-3x' : 'me-1'}`;
        icon.setAttribute('aria-hidden', 'true');
        const text = document.createElement(large ? 'h4' : 'span');
        text.className = large ? 'mt-3' : 'fw-bold text-success';
        text.textContent = message;
        const notice = document.createElement('div');
        notice.className = large ? 'text-center py-5' : 'w-100 text-center mb-2';
        notice.append(icon, text);
        return notice;
    };

    /**
     * Render a preview node in the test modal.
     *
     * @param {Object} data Web service response data.
     */
    function renderTestNode(data) {
        if (data.finished) {
            const message = data.message || '';
            // A chapter can end on a last scene, which still has to be read, or on a choice that leads nowhere.
            if (testContent && data.node) {
                testContent.innerHTML = data.node.content;
            } else if (testContent) {
                testContent.replaceChildren(buildFinishedNotice(message, true));
            }
            if (testChoices) {
                testChoices.replaceChildren(...(data.node ? [buildFinishedNotice(message, false)] : []), buildCloseBtn());
            }
            return;
        }

        if (!data.node) {
            return;
        }

        if (testContent) {
            testContent.innerHTML = data.node.content;
        }
        if (!testChoices) {
            return;
        }
        testChoices.innerHTML = '';

        if (data.node.choices && data.node.choices.length > 0) {
            data.node.choices.forEach((ch) => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = `btn ${ch.btnclass} m-1 px-4 py-2`;
                btn.textContent = ch.text;
                if (ch.disabled) {
                    btn.disabled = true;
                }
                btn.addEventListener('click', () => {
                    previewNav(ch.id);
                });
                testChoices.appendChild(btn);
            });
        } else {
            testChoices.appendChild(buildCloseBtn());
        }
    }

    /**
     * Shows a failed preview request inside the test modal, in place of the scene.
     *
     * A refusal the server raised on purpose (an empty chapter, a missing scene) ends there: a
     * dialog on top of the open modal would fight its focus trap. Anything else is a real failure
     * and also opens the exception dialog.
     *
     * @param {Object} ex The failure core/ajax rejected with.
     */
    const showFailure = (ex) => {
        if (testContent) {
            const errDiv = document.createElement('div');
            errDiv.className = 'alert alert-danger';
            errDiv.setAttribute('role', 'alert');
            errDiv.textContent = ex.message;
            testContent.replaceChildren(errDiv);
        }
        if (!WsError.isExpected(ex)) {
            Notification.exception(ex);
        }
    };

    /**
     * Load the starting node of a chapter for preview.
     *
     * @param {number} chapterid Chapter ID.
     */
    function previewStart(chapterid) {
        showTestLoader();
        Ajax.call([{
            methodname: 'block_playerhud_load_scene',
            args: {
                instanceid: instanceid,
                courseid: courseid,
                chapterid: chapterid,
                preview: true,
            },
            done: function(data) {
                renderTestNode(data);
            },
            fail: showFailure,
        }]);
    }

    /**
     * Navigate to the next preview node.
     *
     * @param {number} choiceid Choice ID.
     */
    function previewNav(choiceid) {
        showTestLoader();
        Ajax.call([{
            methodname: 'block_playerhud_make_choice',
            args: {
                instanceid: instanceid,
                courseid: courseid,
                choiceid: choiceid,
                preview: true,
            },
            done: function(data) {
                renderTestNode(data);
            },
            fail: showFailure,
        }]);
    }

    /**
     * Wire up the delete confirmation modal for chapters.
     */
    function initChapterDelete() {
        const modal = document.getElementById('ph-confirm-delete-chapter');
        const msgEl = document.getElementById('ph-delete-chapter-msg');
        const urlEl = document.getElementById('ph-delete-chapter-url');

        if (!msgEl || !urlEl) {
            return;
        }

        // Move modal to <body> to avoid z-index conflicts with the block drawer.
        if (modal) {
            document.body.appendChild(modal);
        }

        document.querySelectorAll('[data-action="delete-chapter"]').forEach((btn) => {
            btn.addEventListener('click', () => {
                msgEl.textContent = btn.getAttribute('data-confirm-msg');
                urlEl.href = btn.getAttribute('data-delete-url');
            });
        });
    }

    return {
        /**
         * Initialise for the chapter management tab.
         *
         * @param {number} iid Block instance ID.
         * @param {number} cid Course ID.
         * @param {Object} strs Localised string map.
         */
        init: function(iid, cid, strs) {
            instanceid = iid;
            courseid = cid;
            strings = strs || {};

            initChapterDelete();

            testModal = document.getElementById('ph-story-test-modal');
            testContent = document.getElementById('ph-test-content');
            testChoices = document.getElementById('ph-test-choices');

            // Move modal to <body> to avoid z-index conflicts with the block drawer.
            if (testModal) {
                document.body.appendChild(testModal);
            }

            // Use jQuery's .on() so this works in both:
            // - Moodle 4.5 (Bootstrap 4): show.bs.modal fires as a jQuery event.
            // - Moodle 5.1 (Bootstrap 5): Bootstrap 5 also triggers a jQuery event
            //   when window.jQuery is present (via its EventHandler layer).
            if (testModal) {
                $(testModal).on('show.bs.modal', (e) => {
                    const trigger = e.relatedTarget;
                    if (!trigger) {
                        return;
                    }
                    const chid = parseInt(trigger.getAttribute('data-chapterid'), 10);
                    showTestLoader();
                    previewStart(chid);
                });
            }
        },

        /**
         * Initialise the scene delete confirmation on manage_scenes.php.
         */
        initSceneDelete: function() {
            const modal = document.getElementById('ph-confirm-delete-scene');
            const msgEl = document.getElementById('ph-delete-scene-msg');
            const urlEl = document.getElementById('ph-delete-scene-url');

            if (!msgEl || !urlEl) {
                return;
            }

            // Move modal to <body> to avoid z-index conflicts with the block drawer.
            if (modal) {
                document.body.appendChild(modal);
            }

            document.querySelectorAll('[data-action="delete-scene"]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    msgEl.textContent = btn.getAttribute('data-confirm-msg');
                    urlEl.href = btn.getAttribute('data-delete-url');
                });
            });
        },
    };
});
