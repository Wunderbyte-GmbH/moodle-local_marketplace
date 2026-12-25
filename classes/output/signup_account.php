<?php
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

namespace local_marketplace\output;

use local_marketplace\local\signup\account;
use local_marketplace\local\signup\draft;
use moodle_url;
use renderable;
use renderer_base;
use templatable;

/**
 * Account step of the signup: verify the account by a linked login or by a link sent by mail (#2990).
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signup_account implements renderable, templatable {
    /**
     * Constructor.
     *
     * @param draft $draft Draft of the visitor.
     * @param string $formhtml The form for name and email address.
     */
    public function __construct(
        /** @var draft Draft of the visitor. */
        private readonly draft $draft,
        /** @var string Rendered form. */
        private readonly string $formhtml
    ) {
    }

    /**
     * Data for the template.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $issuers = [];
        foreach (account::issuers() as $issuer) {
            $issuers[] = [
                'name' => format_string($issuer->get_display_name()),
                'image' => (string)$issuer->get('image'),
                'url' => (new moodle_url('/local/marketplace/signup_link.php', [
                    'issuerid' => $issuer->get('id'),
                    'sesskey' => sesskey(),
                ]))->out(false),
            ];
        }
        $pending = $this->draft->has_pending_email();
        return [
            'issuers' => $issuers,
            'hasissuers' => !empty($issuers),
            'pending' => $pending,
            'pendingtext' => $pending ? get_string('signup_account_pending', 'local_marketplace', (object)[
                'email' => s((string)$this->draft->get('email')),
                'hours' => (int)round(draft::EMAIL_TOKEN_TTL / HOURSECS),
            ]) : '',
            'formhtml' => $this->formhtml,
        ];
    }
}
