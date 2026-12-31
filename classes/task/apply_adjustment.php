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

namespace quiz_psychometrics\task;

use quiz_psychometrics\local\adjustment;

/**
 * Drops a question or changes its key, and regrades the attempts.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class apply_adjustment extends \core\task\adhoc_task {
    #[\Override]
    public function get_name() {
        return get_string('taskadjustment', 'quiz_psychometrics');
    }

    #[\Override]
    public function retry_until_success(): bool {
        // Regrading twice would save a second version of the question. A person has to look at a failure first.
        return false;
    }

    #[\Override]
    public function execute() {
        global $DB;
        $action = $DB->get_record('quiz_psychometrics_actions', ['id' => $this->get_custom_data()->actionid ?? 0]);
        if (!$action || (int) $action->status !== adjustment::QUEUED) {
            return;
        }
        \core_php_time_limit::raise(HOURSECS);
        raise_memory_limit(MEMORY_EXTRA);
        try {
            adjustment::apply($action);
        } catch (\Throwable $e) {
            $details = json_decode((string) $action->detailsjson, true) ?: [];
            // Only messages of Moodle are meant for people. The rest goes to the log of the task.
            $details['error'] = $e instanceof \moodle_exception
                ? $e->getMessage() : get_string('applyfailed', 'quiz_psychometrics');
            adjustment::set_status($action, adjustment::FAILED, $details);
            throw $e;
        }
    }
}
