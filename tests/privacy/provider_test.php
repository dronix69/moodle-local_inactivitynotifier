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
 * Privacy tests for local_inactivitynotifier.
 *
 * @package   local_inactivitynotifier
 * @copyright 2026 Daniel Ferrada
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_inactivitynotifier\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\core_userlist_provider;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;

/**
 * Privacy tests for the Inactivity Notifier provider.
 *
 * @package   local_inactivitynotifier
 * @copyright 2026 Daniel Ferrada
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \local_inactivitynotifier\privacy\provider
 */
final class provider_test extends provider_testcase {
    /**
     * Set up the test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Add a notification history record.
     *
     * @param int $userid User ID.
     * @param int $courseid Course ID.
     * @param int|null $timesent Timestamp.
     * @return int Record ID.
     */
    private function add_sent_record(int $userid, int $courseid, ?int $timesent = null): int {
        global $DB;

        return $DB->insert_record('local_inactivitynotifier_sent', (object)[
            'userid' => $userid,
            'courseid' => $courseid,
            'timesent' => $timesent ?? time(),
        ]);
    }

    /**
     * The provider declares metadata and implements the userlist interface.
     */
    public function test_metadata_and_interfaces(): void {
        $this->assertContains(core_userlist_provider::class, class_implements(provider::class));

        $metadata = provider::get_metadata(new collection('local_inactivitynotifier'));
        $this->assertNotEmpty($metadata->get_collection());
    }

    /**
     * Contexts are returned only for courses where the user has notification history.
     */
    public function test_get_contexts_for_userid(): void {
        $user1 = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();
        $course1 = $this->getDataGenerator()->create_course();
        $course2 = $this->getDataGenerator()->create_course();

        $this->add_sent_record($user1->id, $course1->id);
        $this->add_sent_record($user1->id, $course2->id);
        $this->add_sent_record($user2->id, $course1->id);

        $contextlist = provider::get_contexts_for_userid($user1->id);
        $contextids = array_map('intval', $contextlist->get_contextids());
        $this->assertCount(2, $contextids);
        $this->assertContains((int)\context_course::instance($course1->id)->id, $contextids);
        $this->assertContains((int)\context_course::instance($course2->id)->id, $contextids);
    }

    /**
     * Users with records in a course context are returned.
     */
    public function test_get_users_in_context(): void {
        $user1 = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();
        $user3 = $this->getDataGenerator()->create_user();
        $course1 = $this->getDataGenerator()->create_course();
        $course2 = $this->getDataGenerator()->create_course();

        $this->add_sent_record($user1->id, $course1->id);
        $this->add_sent_record($user2->id, $course1->id);
        $this->add_sent_record($user3->id, $course2->id);

        $context = \context_course::instance($course1->id);
        $userlist = new userlist($context, 'local_inactivitynotifier');
        provider::get_users_in_context($userlist);

        $userids = $userlist->get_userids();
        $this->assertCount(2, $userids);
        $this->assertContains((int)$user1->id, array_map('intval', $userids));
        $this->assertContains((int)$user2->id, array_map('intval', $userids));
        $this->assertNotContains((int)$user3->id, array_map('intval', $userids));
    }

    /**
     * User data is exported in the corresponding course context.
     */
    public function test_export_user_data(): void {
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($course->id);

        $this->add_sent_record($user->id, $course->id, time() - 3600);

        $contextlist = new approved_contextlist($user, 'local_inactivitynotifier', [$context->id]);
        provider::export_user_data($contextlist);

        $this->assertTrue(writer::with_context($context)->has_any_data());
    }

    /**
     * Deleting a user removes only records from the approved course context.
     */
    public function test_delete_data_for_user(): void {
        global $DB;

        $user1 = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();
        $course1 = $this->getDataGenerator()->create_course();
        $course2 = $this->getDataGenerator()->create_course();
        $context1 = \context_course::instance($course1->id);

        $this->add_sent_record($user1->id, $course1->id);
        $this->add_sent_record($user1->id, $course2->id);
        $this->add_sent_record($user2->id, $course1->id);

        $contextlist = new approved_contextlist($user1, 'local_inactivitynotifier', [$context1->id]);
        provider::delete_data_for_user($contextlist);

        $this->assertFalse($DB->record_exists('local_inactivitynotifier_sent', [
            'userid' => $user1->id,
            'courseid' => $course1->id,
        ]));
        $this->assertTrue($DB->record_exists('local_inactivitynotifier_sent', [
            'userid' => $user1->id,
            'courseid' => $course2->id,
        ]));
        $this->assertTrue($DB->record_exists('local_inactivitynotifier_sent', [
            'userid' => $user2->id,
            'courseid' => $course1->id,
        ]));
    }

    /**
     * Bulk deletion removes only approved users in the approved context.
     */
    public function test_delete_data_for_users(): void {
        global $DB;

        $user1 = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();
        $course1 = $this->getDataGenerator()->create_course();
        $course2 = $this->getDataGenerator()->create_course();
        $context1 = \context_course::instance($course1->id);

        $this->add_sent_record($user1->id, $course1->id);
        $this->add_sent_record($user2->id, $course1->id);
        $this->add_sent_record($user1->id, $course2->id);

        $approveduserlist = new approved_userlist($context1, 'local_inactivitynotifier', [$user1->id]);
        provider::delete_data_for_users($approveduserlist);

        $this->assertFalse($DB->record_exists('local_inactivitynotifier_sent', [
            'userid' => $user1->id,
            'courseid' => $course1->id,
        ]));
        $this->assertTrue($DB->record_exists('local_inactivitynotifier_sent', [
            'userid' => $user2->id,
            'courseid' => $course1->id,
        ]));
        $this->assertTrue($DB->record_exists('local_inactivitynotifier_sent', [
            'userid' => $user1->id,
            'courseid' => $course2->id,
        ]));
    }

    /**
     * Deleting all data in a context removes records only for that course.
     */
    public function test_delete_data_for_all_users_in_context(): void {
        global $DB;

        $user1 = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();
        $course1 = $this->getDataGenerator()->create_course();
        $course2 = $this->getDataGenerator()->create_course();
        $context1 = \context_course::instance($course1->id);

        $this->add_sent_record($user1->id, $course1->id);
        $this->add_sent_record($user2->id, $course1->id);
        $this->add_sent_record($user1->id, $course2->id);

        provider::delete_data_for_all_users_in_context($context1);

        $this->assertFalse($DB->record_exists('local_inactivitynotifier_sent', ['courseid' => $course1->id]));
        $this->assertTrue($DB->record_exists('local_inactivitynotifier_sent', [
            'userid' => $user1->id,
            'courseid' => $course2->id,
        ]));
    }
}
