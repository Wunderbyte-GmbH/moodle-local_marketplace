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

namespace local_marketplace\output;

use core\output\named_templatable;
use local_marketplace\local\offer;
use renderable;
use renderer_base;

/**
 * Card of an offer, the same on the offers page, the provider page and the front page (#3010).
 *
 * Cards stand in an element with the class local_marketplace-offercards, which puts them in columns.
 *
 * @package    local_marketplace
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class offer_card implements named_templatable, renderable {
    /** @var string[] Categories with an own drawing, pix/offer/<category>.svg. */
    private const DRAWINGS = ['sport', 'dance', 'creative', 'cooking', 'wellness', 'children'];

    /**
     * Constructor.
     *
     * @param offer $offer
     * @param string $category Category that chooses the drawing of an offer without a picture.
     * @param int $headinglevel Level of the title in the page around the card.
     * @param \moodle_url|null $providerurl Page of the provider; null leaves the name without a link.
     */
    public function __construct(
        /** @var offer The offer. */
        private readonly offer $offer,
        /** @var string Category of the offer. */
        private readonly string $category = '',
        /** @var int Level of the title. */
        private readonly int $headinglevel = 3,
        /** @var \moodle_url|null Page of the provider. */
        private readonly ?\moodle_url $providerurl = null
    ) {
    }

    /**
     * Name of the template.
     *
     * @param renderer_base $renderer
     * @return string
     */
    public function get_template_name(renderer_base $renderer): string {
        return 'local_marketplace/offer_card';
    }

    /**
     * Data for the template.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $drawing = in_array($this->category, self::DRAWINGS, true) ? $this->category : 'default';
        return [
            'id' => $this->offer->id(),
            'headinglevel' => $this->headinglevel,
            'title' => $this->offer->title(),
            'url' => $this->offer->url()->out(false),
            'pictureurl' => $this->offer->picture_url()
                ?? $output->image_url('offer/' . $drawing, 'local_marketplace')->out(false),
            'provider' => $this->offer->provider_name(),
            'providerurl' => $this->providerurl ? $this->providerurl->out(false) : '',
            'when' => $this->offer->when(),
            'place' => $this->offer->place(),
            'price' => $this->offer->price(),
            'places' => $this->offer->places_text(),
            'placesstate' => $this->offer->places_state(),
        ];
    }
}
