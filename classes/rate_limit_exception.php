<?php
// This file is part of the Zoom plugin for Moodle - https://moodle.org/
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
 * Exception class for Zoom rate limit errors.
 *
 * @package mod_zoom
 * @copyright 2026 Jonathan Champ
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_zoom;

/**
 * Zoom is rate limiting requests.
 */
class rate_limit_exception extends webservice_exception {
    /**
     * Constructor.
     *
     * @param string $response Web service response body.
     * @param int $errorcode Web service response error code.
     */
    public function __construct($response, $errorcode) {
        parent::__construct($response, $errorcode, 'zoomerr_ratelimit', 'mod_zoom');
    }
}
