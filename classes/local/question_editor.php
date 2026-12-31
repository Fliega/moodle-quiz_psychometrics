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

namespace quiz_psychometrics\local;

use core_question\local\bank\question_version_status;
use moodle_exception;
use question_bank;
use stdClass;

/**
 * Saves a new version of a choice question that differs from the old one only in its right answers.
 *
 * The question type expects the data of its editing form. This class builds that data from the stored question, including all
 * files, and leaves the saving to the question type. The old version stays in the question bank.
 *
 * @package    quiz_psychometrics
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class question_editor {
    /**
     * Saves the new version.
     *
     * @param int $questionid Version to start from.
     * @param string[] $keys Keys of the options that earn full marks, see data_normalizer::add_options().
     * @return int Id of the new version.
     */
    public static function save_with_keys(int $questionid, array $keys): int {
        global $CFG;
        require_once($CFG->libdir . '/questionlib.php');
        require_once($CFG->libdir . '/filelib.php');
        $old = question_bank::load_question_data($questionid);
        if (!in_array($old->qtype, ['multichoice', 'truefalse'], true) || ($old->options->single ?? 1) == 0) {
            throw new moodle_exception('applytype', 'quiz_psychometrics');
        }
        $form = self::common_data($old);
        $right = self::right_answers($old, $keys);
        if ($old->qtype === 'truefalse') {
            self::add_truefalse($form, $old, $right);
        } else {
            self::add_multichoice($form, $old, $right);
        }
        $question = new stdClass();
        $question->id = $old->id;
        $question->qtype = $old->qtype;
        $question->category = $old->category;
        $question->createdby = $old->createdby;
        $question = question_bank::get_qtype($old->qtype)->save_question($question, $form);
        self::copy_extras($old, (int) $question->id);
        question_bank::notify_question_edited((int) $question->id);
        return (int) $question->id;
    }

    /**
     * Ids of the answers that match the keys.
     *
     * @param stdClass $old
     * @param string[] $keys
     * @return int[]
     */
    private static function right_answers(stdClass $old, array $keys): array {
        $answers = $old->options->answers;
        ksort($answers);
        $seen = [];
        $right = [];
        foreach ($answers as $answer) {
            $text = trim((string) $answer->answer);
            $seen[$text] = ($seen[$text] ?? 0) + 1;
            if (in_array(sha1($seen[$text] . '|' . $text), $keys, true)) {
                $right[] = (int) $answer->id;
            }
        }
        if (!$right || count($right) !== count($keys)) {
            // The question was edited after the analysis, and one of the chosen options is not in it any more.
            throw new moodle_exception('applymoved', 'quiz_psychometrics');
        }
        return $right;
    }

    /**
     * Fields that all question types share.
     *
     * @param stdClass $old
     * @return stdClass
     */
    private static function common_data(stdClass $old): stdClass {
        $form = new stdClass();
        $form->category = $old->category . ',' . $old->contextid;
        $form->name = $old->name;
        $form->parent = $old->parent;
        $form->penalty = $old->penalty;
        $form->defaultmark = $old->defaultmark;
        $form->idnumber = $old->idnumber ?? '';
        $form->status = $old->status ?? question_version_status::QUESTION_STATUS_READY;
        $form->questiontext = self::text($old, 'question', 'questiontext', $old->id, $old->questiontext, $old->questiontextformat);
        $form->generalfeedback = self::text(
            $old,
            'question',
            'generalfeedback',
            $old->id,
            $old->generalfeedback,
            $old->generalfeedbackformat
        );
        $hints = array_values($old->hints ?? []);
        foreach ($hints as $i => $hint) {
            $form->hint[$i] = self::text($old, 'question', 'hint', $hint->id, $hint->hint, $hint->hintformat);
            $form->hintclearwrong[$i] = $hint->clearwrong;
            $form->hintshownumcorrect[$i] = $hint->shownumcorrect;
        }
        $form->numhints = count($hints);
        return $form;
    }

    /**
     * Fields of a multiple choice question.
     *
     * @param stdClass $form
     * @param stdClass $old
     * @param int[] $right
     */
    private static function add_multichoice(stdClass $form, stdClass $old, array $right): void {
        $form->single = 1;
        foreach (['layout', 'answernumbering', 'shuffleanswers', 'showstandardinstruction', 'shownumcorrect'] as $name) {
            $form->$name = $old->options->$name;
        }
        foreach (['correctfeedback', 'partiallycorrectfeedback', 'incorrectfeedback'] as $name) {
            $format = $name . 'format';
            $form->$name = self::text($old, 'question', $name, $old->id, $old->options->$name, $old->options->$format);
        }
        $answers = $old->options->answers;
        ksort($answers);
        foreach (array_values($answers) as $i => $answer) {
            $form->answer[$i] = self::text($old, 'question', 'answer', $answer->id, $answer->answer, $answer->answerformat);
            $form->feedback[$i] = self::text(
                $old,
                'question',
                'answerfeedback',
                $answer->id,
                $answer->feedback,
                $answer->feedbackformat
            );
            $form->fraction[$i] = spool::new_fraction((float) $answer->fraction, in_array((int) $answer->id, $right, true));
        }
    }

    /**
     * Fields of a true/false question.
     *
     * @param stdClass $form
     * @param stdClass $old
     * @param int[] $right
     */
    private static function add_truefalse(stdClass $form, stdClass $old, array $right): void {
        if (count($right) !== 1) {
            throw new moodle_exception('applyboth', 'quiz_psychometrics');
        }
        $true = $old->options->answers[$old->options->trueanswer];
        $false = $old->options->answers[$old->options->falseanswer];
        $form->correctanswer = $right[0] === (int) $true->id ? 1 : 0;
        $form->showstandardinstruction = $old->options->showstandardinstruction ?? 0;
        $form->feedbacktrue = self::text($old, 'question', 'answerfeedback', $true->id, $true->feedback, $true->feedbackformat);
        $form->feedbackfalse = self::text($old, 'question', 'answerfeedback', $false->id, $false->feedback, $false->feedbackformat);
    }

    /**
     * A text field with its files in a draft area, as an editor would send it.
     *
     * @param stdClass $old
     * @param string $component
     * @param string $area
     * @param int $itemid
     * @param string|null $text
     * @param int|string $format
     * @return array
     */
    private static function text(stdClass $old, string $component, string $area, $itemid, ?string $text, $format): array {
        $draftid = 0;
        $text = file_prepare_draft_area(
            $draftid,
            $old->contextid,
            $component,
            $area,
            (int) $itemid,
            ['subdirs' => true],
            (string) $text
        );
        return ['text' => $text, 'format' => (int) $format, 'itemid' => $draftid];
    }

    /**
     * Copies tags and custom fields, which belong to a version and are not handled by the question type.
     *
     * @param stdClass $old
     * @param int $newid
     */
    private static function copy_extras(stdClass $old, int $newid): void {
        $context = \context::instance_by_id($old->contextid);
        $tags = \core_tag_tag::get_item_tags_array('core_question', 'question', $old->id);
        if ($tags) {
            \core_tag_tag::set_item_tags('core_question', 'question', $newid, $context, $tags);
        }
        if (!class_exists('\qbank_customfields\customfield\question_handler')) {
            return;
        }
        $handler = \qbank_customfields\customfield\question_handler::create();
        foreach ($handler->get_instance_data($old->id) as $data) {
            if (!$data->get('id')) {
                continue;
            }
            $record = $data->to_record();
            unset($record->id);
            $record->instanceid = $newid;
            $copy = \core_customfield\data_controller::create(0, $record, $data->get_field());
            $copy->save();
            $component = 'customfield_' . $data->get_field()->get('type');
            $contextid = $data->get('contextid');
            $files = get_file_storage()->get_area_files($contextid, $component, 'value', $data->get('id'), 'id', false);
            foreach ($files as $file) {
                get_file_storage()->create_file_from_storedfile(['itemid' => $copy->get('id')], $file);
            }
        }
    }
}
