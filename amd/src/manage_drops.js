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

define(['jquery', 'core/notification', 'core/copy_to_clipboard'], ($, Notification) => {

    /**
     * Manage Drops module.
     *
     * @module     block_playerhud/manage_drops
     * @copyright  2026 Jean Lúcio
     * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
     */
    return {
        init: function(config) {
            const currentItem = config.item;
            const langStrings = config.strings;
            let currentDropCode = 0;

            // DOM Elements.
            const $inputCode = $('#finalCode');
            const $previewBox = $('#previewContainer');
            const $groupTextLink = $('#textInputGroup');
            const $inputLinkText = $('#customText');
            const $groupCardOptions = $('#cardCustomOptions');
            const $inputBtnText = $('#customBtnText');
            const $inputBtnEmoji = $('#customBtnEmoji');

            $('#ph-codegen-modal').appendTo('body');

            /**
             * Cleans a label typed for the shortcode: the filter reads each attribute up to the next quote and
             * the shortcode up to the first closing bracket, so those characters would cut it short.
             *
             * @param {string|undefined} value Typed value.
             * @returns {string} The label without quotes and brackets.
             */
            const cleanLabel = value => (value || '').replace(/["'[\]]/g, '').trim();

            /**
             * Updates the preview and generated code in the modal.
             */
            const updateGenerator = () => {
                const modeRadio = $('input[name="codeMode"]:checked');
                const mode = modeRadio.length ? modeRadio.val() : 'card';

                const param = `code=${currentDropCode}`;
                let code = `[PLAYERHUD_DROP ${param}]`;

                // Handle visibility and preview generation based on selected mode.
                if (mode === 'text') {
                    $groupTextLink.show();
                    $groupCardOptions.hide();

                    const linkTxt = cleanLabel($inputLinkText.val()) || langStrings.defaultText;

                    code = `[PLAYERHUD_DROP ${param} mode=text text="${linkTxt}"]`;

                    // Use DOM construction so user-typed linkTxt is never treated as markup.
                    const $link = $('<a>', {
                        href: '#',
                        'class': 'text-primary fw-bold text-decoration-underline',
                        click: function() {
                            return false;
                        }
                    }).text(linkTxt);
                    $previewBox.empty().append($link);

                } else if (mode === 'image') {
                    $groupTextLink.hide();
                    $groupCardOptions.hide();

                    code = `[PLAYERHUD_DROP ${param} mode=image]`;

                    // Built via DOM methods (never string concatenation) so a stored item
                    // url/content value can never be interpreted as markup.
                    const $imgContent = currentItem.isImage ?
                        $('<img>', {src: currentItem.url, 'class': 'ph-gen-img-lg', alt: ''}) :
                        $('<span>', {'class': 'ph-gen-emoji-lg', 'aria-hidden': 'true'}).text(currentItem.content);

                    const $wrapper = $('<div>', {'class': 'ph-gen-preview-wrapper-img'}).append($imgContent);
                    $previewBox.empty().append($wrapper);

                } else {
                    // Card Mode.
                    $groupTextLink.hide();
                    $groupCardOptions.show();

                    const userTxt = cleanLabel($inputBtnText.val());
                    const userEmo = cleanLabel($inputBtnEmoji.val());
                    const previewTxt = userTxt || langStrings.takeBtn;
                    const previewEmo = userEmo || '🖐';

                    let extraAttrs = '';
                    if (userTxt !== '') {
                        extraAttrs += ` button_text="${userTxt}"`;
                    }
                    if (userEmo !== '') {
                        extraAttrs += ` button_emoji="${userEmo}"`;
                    }

                    code = `[PLAYERHUD_DROP ${param}${extraAttrs}]`;

                    // Build card preview with jQuery DOM methods so user-typed text and
                    // server item data are never interpreted as HTML markup.
                    const $iconContent = currentItem.isImage ?
                        $('<img>', {src: currentItem.url, 'class': 'ph-icon-contain', alt: ''}) :
                        $('<div>', {'class': 'fs-1 lh-1'}).text(currentItem.content);

                    const $card = $('<div>', {'class': 'ph-gen-preview-real-card card p-2 border shadow-sm position-relative'});
                    $('<div>', {'class': 'mb-2 d-flex align-items-center justify-content-center ph-h-60'})
                        .append($iconContent).appendTo($card);
                    $('<strong>', {'class': 'd-block mb-2 text-truncate ph-fs-09'})
                        .text(currentItem.name).appendTo($card);

                    const $btn = $('<button>', {'class': 'btn btn-primary btn-sm w-100 shadow-sm', type: 'button'});
                    if (previewEmo) {
                        $('<span>', {'aria-hidden': 'true', 'class': 'me-1'}).text(previewEmo).appendTo($btn);
                        $btn.append(document.createTextNode(` ${previewTxt}`));
                    } else {
                        $btn.text(previewTxt);
                    }
                    $btn.appendTo($card);
                    $previewBox.empty().append($card);
                }

                $inputCode.val(code);
            };

            /**
             * Handles input changes to update the generator preview.
             *
             * @param {Event} e The change/input event.
             */
            const handleChange = (e) => {
                const $target = $(e.target);
                if ($target.hasClass('js-mode-trigger') ||
                    $target.is('#customText') ||
                    $target.is('#customBtnText') ||
                    $target.is('#customBtnEmoji')) {
                    updateGenerator();
                }
            };

            // Event Listeners.
            $('#ph-select-all').on('change', function() {
                const isChecked = $(this).is(':checked');
                $('.ph-bulk-check').prop('checked', isChecked).trigger('change');
            });

            $('body').on('change', '.ph-bulk-check, #ph-select-all', () => {
                const count = $('.ph-bulk-check:checked').length;
                const $btn = $('#ph-btn-bulk-delete');

                if (count > 0) {
                    $btn.removeClass('disabled').removeAttr('disabled');
                    const btnText = count === 1
                        ? langStrings.delete_one_item
                        : langStrings.delete_n_items.replace('%d', count);
                    $btn.html(`<i class="fa fa-trash" aria-hidden="true"></i> ${btnText}`);
                } else {
                    $btn.addClass('disabled').attr('disabled', 'disabled');
                    $btn.html(`<i class="fa fa-trash" aria-hidden="true"></i> ${langStrings.delete_selected}`);
                }
            });

            $('body').on('click', '#ph-btn-bulk-delete', (e) => {
                e.preventDefault();
                const count = $('.ph-bulk-check:checked').length;
                if (count === 0) {
                    return;
                }

                Notification.confirm(
                    langStrings.confirm_title,
                    langStrings.confirm_bulk,
                    langStrings.yes,
                    langStrings.cancel,
                    () => {
                        $('#bulk-action-form').submit();
                    }
                );
            });

            $('body').on('click', (e) => {
                const $target = $(e.target);

                // A. Single Delete Action.
                const $deleteBtn = $target.closest('.js-delete-btn');
                if ($deleteBtn.length) {
                    e.preventDefault();
                    Notification.confirm(
                        langStrings.confirm_title,
                        $deleteBtn.attr('data-confirm-msg'),
                        langStrings.yes,
                        langStrings.cancel,
                        () => {
                            window.location.href = $deleteBtn.attr('href');
                        }
                    );
                    return;
                }

                // B. Open Generator Modal.
                const $trigger = $target.closest('.js-open-gen-modal');
                if ($trigger.length) {
                    e.preventDefault();
                    currentDropCode = $trigger.attr('data-dropcode');

                    $('#modeCard').prop('checked', true);
                    $inputLinkText.val('');
                    $inputBtnText.val('');
                    $inputBtnEmoji.val('');

                    updateGenerator();

                    const modalEl = document.getElementById('ph-codegen-modal');
                    if (modalEl) {
                        document.body.appendChild(modalEl);
                        require(['theme_boost/bootstrap/modal'], (BootstrapModal) => {
                            new BootstrapModal(modalEl).show();
                        });
                    }
                }
            });

            $('body').on('change input', handleChange);

        }
    };
});
