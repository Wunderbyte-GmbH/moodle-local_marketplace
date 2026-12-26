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
 * Keeps the setup checklist up to date while the assistant works (#3005).
 *
 * local_wizard tells the page when one of its actions is done, e.g. a new offer. The checklist is then read anew.
 *
 * @module     local_marketplace/onboarding_assistant
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Fragment from 'core/fragment';
import Notification from 'core/notification';
import Templates from 'core/templates';

const CHECKLIST = '[data-region="local_marketplace-setup"]';
const RUN_COMPLETED = 'local_wizard_ai_run_completed';

/**
 * Replaces the checklist by its current state.
 *
 * @param {Number} contextid Context of the provider course.
 */
const reload = async(contextid) => {
    const checklist = document.querySelector(CHECKLIST);
    if (!checklist) {
        return;
    }
    try {
        const html = await Fragment.loadFragment('local_marketplace', 'setup_checklist', contextid, {});
        await Templates.replaceNode(checklist, html, '');
    } catch (error) {
        Notification.exception(error);
    }
};

/**
 * Starts listening.
 *
 * @param {Number} contextid Context of the provider course.
 */
export const init = (contextid) => {
    document.addEventListener(RUN_COMPLETED, () => reload(contextid));
};
