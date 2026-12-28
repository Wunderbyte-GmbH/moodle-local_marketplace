// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Page of the customer terms: opens the form and shows the new state after the form or the assistant saved (#2658).
 *
 * @module     local_marketplace/customer_terms
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Fragment from 'core/fragment';
import ModalForm from 'core_form/modalform';
import Notification from 'core/notification';
import Templates from 'core/templates';
import {getString} from 'core/str';

const REGION = '[data-region="local_marketplace-customerterms"]';
const PREVIEW = '[data-region="local_marketplace-customerterms-preview"]';
const EDIT = '[data-action="local_marketplace-customerterms-edit"]';
const RUN_COMPLETED = 'local_wizard_ai_run_completed';

/**
 * Replaces the page content by its current state; an open preview stays open.
 *
 * @param {Number} contextid Context of the provider course.
 */
const reload = async(contextid) => {
    const region = document.querySelector(REGION);
    if (!region) {
        return;
    }
    const open = region.querySelector(PREVIEW)?.open;
    try {
        const html = await Fragment.loadFragment('local_marketplace', 'customer_terms', contextid, {});
        await Templates.replaceNode(region, html, '');
        const preview = document.querySelector(PREVIEW);
        if (open && preview) {
            preview.open = true;
        }
    } catch (error) {
        Notification.exception(error);
    }
};

/**
 * Opens the form with the stored supplements.
 *
 * @param {HTMLElement} button
 * @param {Number} contextid
 */
const edit = (button, contextid) => {
    const form = new ModalForm({
        formClass: 'local_marketplace\\form\\customer_terms_form',
        args: {courseid: button.dataset.courseid},
        modalConfig: {title: getString('customerterms_edit', 'local_marketplace'), large: true},
        returnFocus: button,
    });
    form.addEventListener(form.events.FORM_SUBMITTED, async() => {
        await reload(contextid);
        document.querySelector(EDIT)?.focus();
    });
    form.show();
};

/**
 * Starts listening.
 *
 * @param {Number} contextid Context of the provider course.
 */
export const init = (contextid) => {
    document.addEventListener('click', (event) => {
        const button = event.target.closest(EDIT);
        if (button) {
            edit(button, contextid);
        }
    });
    document.addEventListener(RUN_COMPLETED, () => reload(contextid));
};
