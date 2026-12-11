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

namespace local_businessintelligence\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/pdflib.php');

/**
 * PDF document for exported reports: footer with source and page numbers.
 *
 * @package    local_businessintelligence
 * @copyright  2026 AkosMD Tech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_pdf extends \pdf {

    /** @var string footer text (left) */
    public $footertext = '';

    /**
     * Unicode font that also has the rupee sign.
     *
     * @return string
     */
    public static function font(): string {
        return 'freesans';
    }

    /**
     * Page footer.
     */
    // phpcs:ignore moodle.NamingConventions.ValidFunctionName.LowercaseMethod
    public function Footer() {
        $this->SetY(-11);
        $this->SetFont(self::font(), '', 7.5);
        $this->SetTextColor(91, 114, 133);
        $this->SetDrawColor(227, 233, 239);
        $this->Line($this->lMargin, $this->GetY() - 1, $this->getPageWidth() - $this->rMargin, $this->GetY() - 1);
        $this->Cell(0, 6, $this->footertext, 0, 0, 'L');
        $this->SetX($this->lMargin);
        $this->Cell(0, 6, $this->getAliasNumPage() . ' / ' . $this->getAliasNbPages(), 0, 0, 'R');
    }
}
