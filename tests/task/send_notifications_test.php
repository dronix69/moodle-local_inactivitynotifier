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

/**
 * Tests for the scheduled notification task.
 *
 * @package   local_inactivitynotifier
 * @copyright 2026 Daniel Ferrada
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_inactivitynotifier\task;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../lib.php');

/**
 * Tests for the send_notifications scheduled task.
 *
 * @package   local_inactivitynotifier
 * @copyright 2026 Daniel Ferrada
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_inactivitynotifier\task\send_notifications
 */
final class send_notifications_test extends \advanced_testcase {
    /**
     * Set up the test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        set_config('enabled', 1, 'local_inactivitynotifier');
        set_config('inactivedays', 7, 'local_inactivitynotifier');
        set_config('remind_frequency', 7, 'local_inactivitynotifier');
        set_config('onlyvisible', 1, 'local_inactivitynotifier');
        set_config('excluded_courses', '', 'local_inactivitynotifier');
        set_config('excluded_categories', '', 'local_inactivitynotifier');
        set_config('history_retention_days', 365, 'local_inactivitynotifier');
        set_config('notification_mode', 'both', 'local_inactivitynotifier');
    }

    /**
     * Create a course with an inactive student.
     *
     * @return array Course, student and context.
     */
    private function create_inactive_course(): array {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user([
            'firstname' => 'Alumno',
            'lastname' => 'Inactivo',
            'email' => 'inactivo@example.com',
        ]);
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        $this->set_course_last_access($student->id, $course->id, time() - (10 * DAYSECS));

        return [$course, $student];
    }

    /**
     * Set the last course access timestamp for a user.
     *
     * @param int $userid User ID.
     * @param int $courseid Course ID.
     * @param int $timeaccess Timestamp.
     */
    private function set_course_last_access(int $userid, int $courseid, int $timeaccess): void {
        global $DB;

        $record = $DB->get_record('user_lastaccess', ['userid' => $userid, 'courseid' => $courseid]);
        if ($record) {
            $DB->set_field('user_lastaccess', 'timeaccess', $timeaccess, ['id' => $record->id]);
        } else {
            $DB->insert_record('user_lastaccess', (object)[
                'userid' => $userid,
                'courseid' => $courseid,
                'timeaccess' => $timeaccess,
            ]);
        }
    }

    /**
     * Execute the task and capture its output.
     *
     * @return string Captured output.
     */
    private function execute_task(): string {
        ob_start();
        (new send_notifications())->execute();

        return ob_get_clean();
    }

    /**
     * Inactive students are notified once and reminders respect the frequency.
     */
    public function test_notifies_inactive_student_once_without_pii_in_output(): void {
        global $DB;

        [$course, $student] = $this->create_inactive_course();
        $active = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($active->id, $course->id, 'student');
        $this->set_course_last_access($active->id, $course->id, time() - DAYSECS);

        $sink = $this->redirectMessages();
        $output = $this->execute_task();
        $messages = $sink->get_messages_by_component('local_inactivitynotifier');
        $sink->close();

        $this->assertCount(1, $messages);
        $this->assertEquals($student->id, reset($messages)->useridto);
        $this->assertSame(1, $DB->count_records('local_inactivitynotifier_sent', [
            'userid' => $student->id,
            'courseid' => $course->id,
        ]));
        $this->assertStringNotContainsString($student->email, $output);
        $this->assertStringNotContainsString($student->firstname, $output);

        $sink = $this->redirectMessages();
        $this->execute_task();
        $messages = $sink->get_messages_by_component('local_inactivitynotifier');
        $sink->close();

        $this->assertCount(0, $messages);
        $this->assertSame(1, $DB->count_records('local_inactivitynotifier_sent', [
            'userid' => $student->id,
            'courseid' => $course->id,
        ]));
    }

    /**
     * Students with multiple active enrolments are notified only once.
     */
    public function test_duplicate_enrolments_notify_once(): void {
        global $DB;

        [$course, $student] = $this->create_inactive_course();
        $manual = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $secondenrol = clone $manual;
        unset($secondenrol->id);
        $secondenrol->name = 'Manual 2';
        $secondenrol->id = $DB->insert_record('enrol', $secondenrol);
        $DB->insert_record('user_enrolments', (object)[
            'status' => 0,
            'enrolid' => $secondenrol->id,
            'userid' => $student->id,
            'timestart' => 0,
            'timeend' => 0,
            'modifierid' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $sink = $this->redirectMessages();
        $this->execute_task();
        $messages = $sink->get_messages_by_component('local_inactivitynotifier');
        $sink->close();

        $this->assertCount(1, $messages);
        $this->assertSame(1, $DB->count_records('local_inactivitynotifier_sent', [
            'userid' => $student->id,
            'courseid' => $course->id,
        ]));
    }

    /**
     * Excluded courses and categories are skipped.
     */
    public function test_excluded_course_is_not_notified(): void {
        [$course, $student] = $this->create_inactive_course();
        set_config('excluded_courses', (string)$course->id, 'local_inactivitynotifier');

        $sink = $this->redirectMessages();
        $this->execute_task();
        $messages = $sink->get_messages_by_component('local_inactivitynotifier');
        $sink->close();

        $this->assertCount(0, $messages);
    }

    /**
     * Old notification history is removed during task execution.
     */
    public function test_old_history_is_removed(): void {
        global $DB;

        [$course, $student] = $this->create_inactive_course();
        set_config('history_retention_days', 30, 'local_inactivitynotifier');

        $recordid = $DB->insert_record('local_inactivitynotifier_sent', (object)[
            'userid' => $student->id,
            'courseid' => $course->id,
            'timesent' => time() - (40 * DAYSECS),
        ]);

        $sink = $this->redirectMessages();
        $this->execute_task();
        $sink->close();

        $this->assertFalse($DB->record_exists('local_inactivitynotifier_sent', ['id' => $recordid]));
    }
}
