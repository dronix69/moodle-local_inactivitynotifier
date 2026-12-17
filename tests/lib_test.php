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
 * Tests for the Inactivity Notifier library functions.
 *
 * @package   local_inactivitynotifier
 * @copyright 2026 Daniel Ferrada
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_inactivitynotifier;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../lib.php');

/**
 * Tests for notification formatting and delivery modes.
 *
 * @package   local_inactivitynotifier
 * @copyright 2026 Daniel Ferrada
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lib_test extends \advanced_testcase {
    /**
     * Set up the test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Create a course and a student for message tests.
     *
     * @return array Course and student records.
     */
    private function create_course_and_student(): array {
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user([
            'firstname' => 'Ana',
            'lastname' => 'Prueba',
        ]);
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        return [$course, $student];
    }

    /**
     * The default plain-text body must not contain HTML tags or entities.
     *
     * @covers ::local_inactivitynotifier_send_message
     */
    public function test_default_plain_body_is_plain_text(): void {
        [$course, $student] = $this->create_course_and_student();
        set_config('notification_mode', 'both', 'local_inactivitynotifier');

        $sink = $this->redirectMessages();
        $result = \local_inactivitynotifier_send_message($student, $course, 7);
        $messages = $sink->get_messages_by_component('local_inactivitynotifier');
        $sink->close();

        $this->assertTrue($result);
        $this->assertCount(1, $messages);

        $message = reset($messages);
        $this->assertSame('inactivity_notification', $message->eventtype);
        $this->assertStringNotContainsString('<br', $message->fullmessage);
        $this->assertStringNotContainsString('&nbsp;', $message->fullmessage);
        $this->assertStringContainsString(
            \core_text::strtolower($course->fullname),
            \core_text::strtolower($message->fullmessage)
        );
    }

    /**
     * Custom templates replace variables and produce clean plain text.
     *
     * @covers ::local_inactivitynotifier_send_message
     */
    public function test_custom_template_replaces_variables(): void {
        [$course, $student] = $this->create_course_and_student();
        set_config('notification_mode', 'both', 'local_inactivitynotifier');
        set_config('email_subject', 'Hola {{firstname}} - {{coursename}}', 'local_inactivitynotifier');
        set_config('email_body', '<p>Hola {{firstname}}, vuelve a {{coursename}}.</p>', 'local_inactivitynotifier');

        $sink = $this->redirectMessages();
        $result = \local_inactivitynotifier_send_message($student, $course, 10);
        $messages = $sink->get_messages_by_component('local_inactivitynotifier');
        $sink->close();

        $this->assertTrue($result);
        $this->assertCount(1, $messages);

        $message = reset($messages);
        $this->assertStringContainsString('Hola Ana - ' . $course->fullname, $message->subject);
        $this->assertStringContainsString('Hola Ana, vuelve a ' . $course->fullname . '.', $message->fullmessage);
        $this->assertStringNotContainsString('<p>', $message->fullmessage);
    }

    /**
     * Popup-only mode must not trigger the email processor.
     *
     * @covers ::local_inactivitynotifier_send_message
     */
    public function test_popup_only_mode_does_not_send_email(): void {
        global $DB;

        [$course, $student] = $this->create_course_and_student();
        set_config('notification_mode', 'popup_only', 'local_inactivitynotifier');

        $emailsink = $this->redirectEmails();
        $result = \local_inactivitynotifier_send_message($student, $course, 7);
        $emails = $emailsink->get_messages();
        $emailsink->close();

        $this->assertTrue($result);
        $this->assertCount(0, $emails);
        $this->assertTrue($DB->record_exists('notifications', [
            'component' => 'local_inactivitynotifier',
            'eventtype' => 'inactivity_notification_popup',
            'useridto' => $student->id,
        ]));
    }

    /**
     * Both mode uses the default provider and can deliver email.
     *
     * @covers ::local_inactivitynotifier_send_message
     */
    public function test_both_mode_uses_default_provider(): void {
        [$course, $student] = $this->create_course_and_student();
        set_config('notification_mode', 'both', 'local_inactivitynotifier');

        $sink = $this->redirectMessages();
        $result = \local_inactivitynotifier_send_message($student, $course, 7);
        $messages = $sink->get_messages_by_component('local_inactivitynotifier');
        $sink->close();

        $this->assertTrue($result);
        $this->assertCount(1, $messages);
        $this->assertSame('inactivity_notification', reset($messages)->eventtype);
    }

    /**
     * Email-only mode sends an email directly without creating a notification.
     *
     * @covers ::local_inactivitynotifier_send_message
     */
    public function test_email_only_mode_sends_email_without_popup(): void {
        global $DB;

        [$course, $student] = $this->create_course_and_student();
        set_config('notification_mode', 'email_only', 'local_inactivitynotifier');

        $emailsink = $this->redirectEmails();
        $result = \local_inactivitynotifier_send_message($student, $course, 7);
        $emails = $emailsink->get_messages();
        $emailsink->close();

        $this->assertTrue($result);
        $this->assertCount(1, $emails);
        $this->assertFalse($DB->record_exists('notifications', [
            'component' => 'local_inactivitynotifier',
            'useridto' => $student->id,
        ]));
    }

    /**
     * Inactive users are returned once even with multiple enrolments.
     *
     * @covers ::local_inactivitynotifier_get_inactive_users
     */
    public function test_get_inactive_users_deduplicates_enrolments(): void {
        global $DB;

        [$course, $student] = $this->create_course_and_student();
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

        $inactive = \local_inactivitynotifier_get_inactive_users($course->id, 7);
        $this->assertCount(1, $inactive);
        $this->assertArrayHasKey($student->id, $inactive);
    }
}
