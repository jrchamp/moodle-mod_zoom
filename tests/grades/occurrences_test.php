<?php
// This file is part of the Zoom plugin for Moodle - http://moodle.org/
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
 * Unit tests for cumulative grading of recurring meetings.
 *
 * @package    mod_zoom
 * @copyright  2026 Mezbaur Are Rafi
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_zoom\grades;

use advanced_testcase;
use backup;
use backup_controller;
use cache;
use cache_store;
use grade_grade;
use grade_item;
use restore_controller;
use stdClass;

/**
 * Tests for cumulative grading of recurring meetings.
 *
 * @covers \mod_zoom\grades\occurrences
 */
final class occurrences_test extends advanced_testcase {
    /** @var stdClass */
    private $course;

    /** @var int one minute before the tests start, so that windows are open */
    private $now;

    /**
     * Set up.
     */
    public function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        require_once($CFG->dirroot . '/mod/zoom/lib.php');
        require_once($CFG->dirroot . '/mod/zoom/locallib.php');
        require_once($CFG->libdir . '/gradelib.php');

        set_config('firstabletojoin', 15, 'zoom');
        $this->course = $this->getDataGenerator()->create_course();
        $this->now = time();
    }

    /**
     * Build Zoom occurrences as populate_zoom_from_response() returns them.
     *
     * @param array $sessions list of [occurrence id, start, duration in seconds]
     * @return stdClass[]
     */
    private function occurrences(array $sessions) {
        $occurrences = [];
        foreach ($sessions as [$id, $start, $duration]) {
            $occurrences[] = (object) [
                'occurrence_id' => (string) $id,
                'start_time' => $start,
                'duration' => $duration,
                'status' => 'available',
            ];
        }

        return $occurrences;
    }

    /**
     * Create a recurring meeting with a fixed time.
     *
     * @param array $sessions list of [occurrence id, start, duration in seconds]
     * @param string $method grading method
     * @param int $grade points per occurrence
     * @param int|null $since cumulativegradingstart, null to leave the one set on creation
     * @return stdClass zoom record
     */
    private function create_meeting(array $sessions, $method = 'entry', $grade = 100, $since = null) {
        global $DB;

        $zoom = $this->getDataGenerator()->create_module('zoom', [
            'course' => $this->course->id,
            'recurring' => 1,
            'recurrence_type' => ZOOM_RECURRINGTYPE_DAILY,
            'grade' => $grade,
            'grading_method' => $method,
            'start_time' => $sessions ? $sessions[0][1] : $this->now,
            'duration' => 1800,
            'occurrences' => $this->occurrences($sessions),
        ]);

        if ($since === null && $method === 'period' && $sessions) {
            // Meeting reports are only graded from when the activity was created, so it was created before its sessions.
            $since = min(array_column($sessions, 1)) - HOURSECS;
        }

        if ($since !== null) {
            $DB->set_field('zoom', 'cumulativegradingstart', $since, ['id' => $zoom->id]);
        }

        return $DB->get_record('zoom', ['id' => $zoom->id]);
    }

    /**
     * Run the calendar synchronisation with a new list of occurrences from Zoom.
     *
     * @param stdClass $zoom
     * @param array $sessions list of [occurrence id, start, duration in seconds]
     */
    private function sync(stdClass $zoom, array $sessions) {
        global $DB;

        $record = $DB->get_record('zoom', ['id' => $zoom->id]);
        $record->occurrences = $this->occurrences($sessions);
        occurrences::reset_next_occurrence_cache($record);
        zoom_calendar_item_update($record);
    }

    /**
     * Record a join the way zoom_load_meeting() does once its gate let it through.
     *
     * @param stdClass $zoom
     * @param int $userid
     * @param int|null $occurrence the occurrence the gate checked, null to let it look it up now
     */
    private function join(stdClass $zoom, $userid, $occurrence = null) {
        $cache = cache::make_from_params(
            cache_store::MODE_REQUEST,
            'zoom',
            'nextoccurrence',
            [],
            ['simplekeys' => true, 'simpledata' => true]
        );
        $cache->delete($zoom->id);
        if ($occurrence !== null) {
            $cache->set($zoom->id, $occurrence);
        } else {
            // Go through the same gate as zoom_load_meeting(), which fills the request cache grading reads.
            [, $available] = zoom_get_state($zoom);
            $this->assertTrue($available, 'The join gate lets the click through');
        }

        occurrences::record_join($zoom, $userid);
    }

    /**
     * Get the grade item maximum and a user's final grade, after a full regrade.
     *
     * @param stdClass $zoom
     * @param int $userid
     * @return array [grademax, finalgrade or null]
     */
    private function grade(stdClass $zoom, $userid) {
        grade_regrade_final_grades($this->course->id);
        $item = grade_item::fetch([
            'itemtype' => 'mod',
            'itemmodule' => 'zoom',
            'iteminstance' => $zoom->id,
            'itemnumber' => 0,
            'courseid' => $this->course->id,
        ]);
        $grade = grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid]);

        return [(float) $item->grademax, $grade && $grade->finalgrade !== null ? (float) $grade->finalgrade : null];
    }

    /**
     * Occurrence rows of a meeting.
     *
     * @param stdClass $zoom
     * @return stdClass[]
     */
    private function rows(stdClass $zoom) {
        global $DB;

        return array_values($DB->get_records('zoom_grade_occurrences', ['zoomid' => $zoom->id], 'occurrencetime ASC'));
    }

    /**
     * Enrol a new student.
     *
     * @return stdClass
     */
    private function student() {
        return $this->getDataGenerator()->create_and_enrol($this->course, 'student');
    }

    /**
     * Which activities are graded cumulatively.
     */
    public function test_scope(): void {
        global $DB;

        $sessions = [[1, $this->now + 3600, 1800]];
        $this->assertTrue(occurrences::applies($this->create_meeting($sessions)));

        $zoom = $this->create_meeting($sessions);
        $zoom->recurrence_type = ZOOM_RECURRINGTYPE_NOTIME;
        $this->assertFalse(occurrences::applies($zoom), 'No fixed time');

        $zoom = $this->create_meeting($sessions);
        $zoom->grade = -1;
        $this->assertFalse(occurrences::applies($zoom), 'Scale');

        $zoom = $this->create_meeting($sessions);
        $zoom->grade = 0;
        $this->assertFalse(occurrences::applies($zoom), 'No grade');

        $zoom = $this->create_meeting($sessions);
        $zoom->recurring = 0;
        $this->assertFalse(occurrences::applies($zoom), 'Not recurring');

        $zoom = $this->create_meeting($sessions);
        $DB->set_field('zoom', 'cumulativegradingstart', null, ['id' => $zoom->id]);
        $this->assertFalse(occurrences::applies($DB->get_record('zoom', ['id' => $zoom->id])), 'Existing activity');

        // A partial object, as the edit form gives, is completed from the database.
        $zoom = $this->create_meeting($sessions);
        $this->assertTrue(occurrences::applies((object) ['id' => $zoom->id]));
    }

    /**
     * The staging incident: a session moved three times with a scored join in between, the ids kept.
     */
    public function test_600_regression_same_occurrence_id(): void {
        $student = $this->student();
        // Each move keeps the session within the 15 minute join window, as on staging.
        $start = $this->now + 2 * MINSECS;
        $zoom = $this->create_meeting([[1, $start, 1200]], 'entry', 200);

        $this->join($zoom, $student->id);
        $this->sync($zoom, [[1, $start + 5 * MINSECS, 1200]]);
        $this->join($zoom, $student->id);
        $this->sync($zoom, [[1, $start + 10 * MINSECS, 1200]]);
        $this->join($zoom, $student->id);

        $rows = $this->rows($zoom);
        $this->assertCount(1, $rows);
        $this->assertEquals($start + 10 * MINSECS, $rows[0]->occurrencetime);
        $this->assertNull($rows[0]->flaggedforreview);
        $this->assertEquals([200.0, 200.0], $this->grade($zoom, $student->id));
    }

    /**
     * The staging incident when Zoom gives the moved session a new occurrence id, as it did on staging.
     */
    public function test_600_regression_new_occurrence_id(): void {
        $student = $this->student();
        $other = $this->student();
        $start = $this->now + 2 * MINSECS;
        $zoom = $this->create_meeting([[$start * 1000, $start, 1200]], 'entry', 200);

        $this->join($zoom, $student->id);
        $second = $start + 5 * MINSECS;
        $this->sync($zoom, [[$second * 1000, $second, 1200]]);
        $this->join($zoom, $student->id);
        $third = $start + 10 * MINSECS;
        $this->sync($zoom, [[$third * 1000, $third, 1200]]);
        $this->join($zoom, $student->id);
        $this->join($zoom, $other->id);

        $rows = $this->rows($zoom);
        $this->assertCount(1, $rows);
        $this->assertEquals($third, $rows[0]->occurrencetime);
        $this->assertEquals([200.0, 200.0], $this->grade($zoom, $student->id));
        $this->assertEquals([200.0, 200.0], $this->grade($zoom, $other->id));
    }

    /**
     * A series edit that renumbers every future session moves only the recorded one.
     */
    public function test_series_edit_moves_only_the_recorded_occurrence(): void {
        $student = $this->student();
        $start = $this->now + 5 * MINSECS;
        $zoom = $this->create_meeting([
            [1, $start, 1800],
            [2, $start + DAYSECS, 1800],
            [3, $start + 2 * DAYSECS, 1800],
        ]);
        $this->join($zoom, $student->id);

        $moved = $start + 10 * MINSECS;
        $this->sync($zoom, [
            [11, $moved, 1800],
            [12, $moved + DAYSECS, 1800],
            [13, $moved + 2 * DAYSECS, 1800],
        ]);

        $rows = $this->rows($zoom);
        $this->assertCount(1, $rows);
        $this->assertEquals($moved, $rows[0]->occurrencetime);
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $student->id));
    }

    /**
     * A session cancelled while it had a score is flagged and stops counting; it is never moved to the next one.
     */
    public function test_cancelled_scored_occurrence_is_flagged(): void {
        $student = $this->student();
        $start = $this->now + 5 * MINSECS;
        $zoom = $this->create_meeting([[1, $start, 1800], [2, $start + DAYSECS, 1800]]);
        $this->join($zoom, $student->id);
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $student->id));

        // Today's session disappears; tomorrow's event already existed, so it is not a replacement.
        $this->sync($zoom, [[2, $start + DAYSECS, 1800]]);

        $rows = $this->rows($zoom);
        $this->assertCount(1, $rows);
        $this->assertEquals($start, $rows[0]->occurrencetime);
        $this->assertNotNull($rows[0]->flaggedforreview);
        $this->assertCount(1, occurrences::get_flagged($zoom->id));
        $this->assertEquals([100.0, 0.0], $this->grade($zoom, $student->id));
    }

    /**
     * A session cancelled before anybody was credited leaves nothing behind.
     */
    public function test_cancelled_unscored_occurrence_is_deleted(): void {
        $start = $this->now + 5 * MINSECS;
        $zoom = $this->create_meeting([[1, $start, 1800], [2, $start + DAYSECS, 1800]]);
        occurrences::seed_and_close();
        $this->assertCount(1, $this->rows($zoom));

        $this->sync($zoom, [[2, $start + DAYSECS, 1800]]);
        $this->assertCount(0, $this->rows($zoom));
    }

    /**
     * Move a scored session onto the time of another recorded one.
     *
     * @return array [zoom, occurrence a, occurrence b, student a, student b]
     */
    private function make_collision() {
        $studenta = $this->student();
        $studentb = $this->student();
        $start = $this->now + 5 * MINSECS;
        $later = $start + 5 * MINSECS;
        $zoom = $this->create_meeting([[1, $start, 1800], [2, $later, 1800]]);

        $this->join($zoom, $studenta->id, $start);
        $this->join($zoom, $studentb->id, $later);
        $this->assertCount(2, $this->rows($zoom));

        // Session 1 is moved onto session 2's time, where an occurrence exists already.
        $this->sync($zoom, [[1, $later, 1800], [2, $later, 1800]]);

        [$a, $b] = $this->rows($zoom);
        $this->assertEquals($start, $a->occurrencetime);
        $this->assertNotNull($a->flaggedforreview);
        $this->assertNull($b->flaggedforreview);

        return [$zoom, $a, $b, $studenta, $studentb];
    }

    /**
     * A collision flags the moved occurrence and leaves it out of the maximum and the totals.
     */
    public function test_collision_is_flagged_and_excluded(): void {
        [$zoom, , , $studenta, $studentb] = $this->make_collision();

        $this->assertEquals([100.0, 0.0], $this->grade($zoom, $studenta->id));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $studentb->id));
    }

    /**
     * Resolving a collision by keeping the occurrence as a session of its own.
     */
    public function test_collision_keep(): void {
        [$zoom, $a, , $studenta, $studentb] = $this->make_collision();

        occurrences::resolve_flagged($zoom, $a->id, 'keep');

        $this->assertCount(0, occurrences::get_flagged($zoom->id));
        $this->assertEquals([200.0, 100.0], $this->grade($zoom, $studenta->id));
        $this->assertEquals([200.0, 100.0], $this->grade($zoom, $studentb->id));
    }

    /**
     * Resolving a collision by merging into the other occurrence.
     */
    public function test_collision_merge(): void {
        [$zoom, $a, $b, $studenta, $studentb] = $this->make_collision();

        occurrences::resolve_flagged($zoom, $a->id, 'merge', $b->id);

        $this->assertCount(1, $this->rows($zoom));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $studenta->id));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $studentb->id));
    }

    /**
     * Resolving a collision by discarding the occurrence.
     */
    public function test_collision_discard(): void {
        [$zoom, $a, , $studenta, $studentb] = $this->make_collision();

        occurrences::resolve_flagged($zoom, $a->id, 'discard');

        $this->assertCount(1, $this->rows($zoom));
        $this->assertEquals([100.0, 0.0], $this->grade($zoom, $studenta->id));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $studentb->id));
    }

    /**
     * When Zoom drops a session that has ended, its occurrence is kept and closed, or recorded if missing.
     */
    public function test_ended_event_cleanup_keeps_history(): void {
        $student = $this->student();
        $absent = $this->student();
        $first = $this->now - 3 * HOURSECS;
        $second = $this->now - 2 * HOURSECS;
        $next = $this->now + DAYSECS;
        $zoom = $this->create_meeting(
            [[1, $first, 1800], [2, $second, 1800], [3, $next, 1800]],
            'entry',
            100,
            $this->now - DAYSECS
        );
        $this->join($zoom, $student->id, $first);

        // Zoom no longer returns the two past sessions.
        $this->sync($zoom, [[3, $next, 1800]]);

        $rows = $this->rows($zoom);
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertNotNull($row->timeclosed);
            $this->assertNull($row->flaggedforreview);
        }

        $this->assertEquals([200.0, 100.0], $this->grade($zoom, $student->id));
        $this->assertEquals([200.0, 0.0], $this->grade($zoom, $absent->id));
    }

    /**
     * A session nobody joined is recorded and closed by the task, and counts with zeros.
     */
    public function test_zero_attendance_session(): void {
        $student = $this->student();
        $first = $this->now - 3 * HOURSECS;
        $second = $this->now - HOURSECS;
        $zoom = $this->create_meeting([[1, $first, 1800], [2, $second, 1800]], 'entry', 100, $this->now - DAYSECS);
        $this->join($zoom, $student->id, $first);

        $result = occurrences::seed_and_close();

        $this->assertEquals(['seeded' => 1, 'closed' => 2], $result);
        $rows = $this->rows($zoom);
        $this->assertCount(2, $rows);
        $this->assertNotNull($rows[1]->timeclosed);
        $this->assertEquals([200.0, 100.0], $this->grade($zoom, $student->id));

        // Running again changes nothing.
        $this->assertEquals(['seeded' => 0, 'closed' => 0], occurrences::seed_and_close());
    }

    /**
     * Sessions that started before the activity was graded cumulatively are never recorded.
     */
    public function test_seeding_cutoff(): void {
        $zoom = $this->create_meeting([
            [1, $this->now - 2 * DAYSECS, 1800],
            [2, $this->now - HOURSECS, 1800],
        ], 'entry', 100, $this->now - DAYSECS);

        occurrences::seed_and_close();

        $rows = $this->rows($zoom);
        $this->assertCount(1, $rows);
        $this->assertEquals($this->now - HOURSECS, $rows[0]->occurrencetime);
    }

    /**
     * A future session is not recorded before its window opens.
     */
    public function test_no_seeding_before_window(): void {
        $zoom = $this->create_meeting([[1, $this->now + HOURSECS, 1800]]);
        occurrences::seed_and_close();
        $this->assertCount(0, $this->rows($zoom));
    }

    /**
     * The join and the task recording the same session end with one occurrence, in either order.
     */
    public function test_join_and_task_race(): void {
        $student = $this->student();
        $start = $this->now + 5 * MINSECS;

        $zoom = $this->create_meeting([[1, $start, 1800]]);
        occurrences::seed_and_close();
        $this->join($zoom, $student->id);
        $this->assertCount(1, $this->rows($zoom));

        $zoom = $this->create_meeting([[1, $start, 1800]]);
        $this->join($zoom, $student->id);
        occurrences::seed_and_close();
        $this->assertCount(1, $this->rows($zoom));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $student->id));
    }

    /**
     * Joining again changes nothing.
     */
    public function test_repeated_joins(): void {
        global $DB;

        $student = $this->student();
        $zoom = $this->create_meeting([[1, $this->now + 5 * MINSECS, 1800]]);
        for ($i = 0; $i < 3; $i++) {
            $this->join($zoom, $student->id);
        }

        $rows = $this->rows($zoom);
        $this->assertCount(1, $rows);
        $this->assertEquals(1, $DB->count_records('zoom_grade_occurrence_users', ['occurrenceid' => $rows[0]->id]));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $student->id));

        // Joining again does not even write the grade.
        $itemid = $this->grade_item($zoom)->id;
        $DB->set_field('grade_grades', 'rawgrade', 55, ['itemid' => $itemid, 'userid' => $student->id]);
        $this->join($zoom, $student->id);
        $this->assertEquals(55, $DB->get_field('grade_grades', 'rawgrade', ['itemid' => $itemid, 'userid' => $student->id]));
    }

    /**
     * The activity grade item of a meeting.
     *
     * @param stdClass $zoom
     * @return grade_item
     */
    private function grade_item(stdClass $zoom) {
        return grade_item::fetch([
            'itemtype' => 'mod',
            'itemmodule' => 'zoom',
            'iteminstance' => $zoom->id,
            'itemnumber' => 0,
            'courseid' => $this->course->id,
        ]);
    }

    /**
     * A join that records an occurrence writes every grade; a join to a recorded one writes only the joiner's.
     */
    public function test_join_writes_all_grades_only_for_a_new_occurrence(): void {
        global $DB;

        $a = $this->student();
        $b = $this->student();
        $first = $this->now - 3 * HOURSECS;
        $second = $this->now + 5 * MINSECS;
        $zoom = $this->create_meeting([[1, $first, 1800], [2, $second, 1800]], 'entry', 100, $this->now - DAYSECS);

        // The first join records the occurrence.
        $this->join($zoom, $a->id, $first);
        $itemid = $this->grade_item($zoom)->id;
        $this->assertEquals(100.0, (float) $this->grade_item($zoom)->grademax);
        $rawgrade = function ($user) use ($DB, $itemid) {
            $grade = $DB->get_record('grade_grades', ['itemid' => $itemid, 'userid' => $user->id], '*', MUST_EXIST);
            return [(float) $grade->rawgrade, (float) $grade->rawgrademax];
        };
        $this->assertEquals([100.0, 100.0], $rawgrade($a));

        // Change student a's stored grade, so that writing it again would show.
        $DB->set_field('grade_grades', 'rawgrade', 55, ['itemid' => $itemid, 'userid' => $a->id]);

        // Student b joins the same occurrence: only b's grade is written, against the unchanged maximum.
        $this->join($zoom, $b->id, $first);
        $this->assertEquals([55.0, 100.0], $rawgrade($a));
        $this->assertEquals([100.0, 100.0], $rawgrade($b));
        $this->assertEquals(100.0, (float) $this->grade_item($zoom)->grademax);

        // Student b's join records the next occurrence: the maximum grows and every grade is written again.
        $this->join($zoom, $b->id, $second);
        $this->assertEquals(200.0, (float) $this->grade_item($zoom)->grademax);
        $this->assertEquals([100.0, 200.0], $rawgrade($a));
        $this->assertEquals([200.0, 200.0], $rawgrade($b));
        $this->assertEquals([200.0, 100.0], $this->grade($zoom, $a->id));
        $this->assertEquals([200.0, 200.0], $this->grade($zoom, $b->id));
    }

    /**
     * Overridden and locked grades keep their values on both kinds of join.
     */
    public function test_join_keeps_overridden_and_locked_grades(): void {
        $a = $this->student();
        $b = $this->student();
        $c = $this->student();
        $first = $this->now - 3 * HOURSECS;
        $second = $this->now + 5 * MINSECS;
        $zoom = $this->create_meeting([[1, $first, 1800], [2, $second, 1800]], 'entry', 100, $this->now - DAYSECS);
        $this->join($zoom, $a->id, $first);
        $this->join($zoom, $b->id, $first);

        $item = $this->grade_item($zoom);
        $item->update_final_grade($a->id, 42, 'test');
        grade_grade::fetch(['itemid' => $item->id, 'userid' => $b->id])->set_locked(1);

        // A join to the recorded occurrence.
        $this->join($zoom, $c->id, $first);
        $this->assertEquals([100.0, 42.0], $this->grade($zoom, $a->id));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $b->id));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $c->id));

        // A join that records a new occurrence and writes every grade.
        $this->join($zoom, $a->id, $second);
        $this->assertEquals([200.0, 42.0], $this->grade($zoom, $a->id));
        $this->assertEquals([200.0, 100.0], $this->grade($zoom, $b->id));
        $this->assertEquals([200.0, 100.0], $this->grade($zoom, $c->id));
        $this->assertTrue(grade_grade::fetch(['itemid' => $item->id, 'userid' => $a->id])->is_overridden() > 0);
        $this->assertTrue((bool) grade_grade::fetch(['itemid' => $item->id, 'userid' => $b->id])->is_locked());
    }

    /**
     * Four sessions of 100 points: totals out of 400.
     */
    public function test_cumulative_totals(): void {
        $students = [$this->student(), $this->student(), $this->student(), $this->student()];
        $times = [];
        $sessions = [];
        for ($i = 0; $i < 4; $i++) {
            $times[$i] = $this->now - (10 - $i) * HOURSECS;
            $sessions[] = [$i + 1, $times[$i], 1800];
        }

        $zoom = $this->create_meeting($sessions, 'entry', 100, $this->now - DAYSECS);

        // The students attend 4, 3, 2 and none of the sessions.
        $attended = [4, 3, 2, 0];
        foreach ($students as $k => $student) {
            for ($i = 0; $i < $attended[$k]; $i++) {
                $this->join($zoom, $student->id, $times[$i]);
            }
        }

        occurrences::seed_and_close();

        foreach ($students as $k => $student) {
            $this->assertEquals([400.0, (float) (100 * $attended[$k])], $this->grade($zoom, $student->id));
        }
    }

    /**
     * A student enrolled from the third session who attends both gets 200 out of 400.
     */
    public function test_late_enrollee(): void {
        global $DB;

        $times = [];
        $sessions = [];
        for ($i = 0; $i < 4; $i++) {
            $times[$i] = $this->now - (10 - $i) * HOURSECS;
            $sessions[] = [$i + 1, $times[$i], 1800];
        }

        $zoom = $this->create_meeting($sessions, 'entry', 100, $this->now - DAYSECS);
        $early = $this->student();
        $this->join($zoom, $early->id, $times[0]);
        $this->join($zoom, $early->id, $times[1]);
        occurrences::seed_and_close($times[1] + 1800 + 1);
        $this->assertCount(2, $this->rows($zoom));

        $late = $this->student();
        $this->join($zoom, $late->id, $times[2]);
        $this->join($zoom, $late->id, $times[3]);
        occurrences::seed_and_close();

        $this->assertEquals([400.0, 200.0], $this->grade($zoom, $late->id));
        $rows = $this->rows($zoom);
        foreach ([$rows[0], $rows[1]] as $row) {
            $conditions = ['occurrenceid' => $row->id, 'userid' => $late->id];
            $this->assertFalse($DB->record_exists('zoom_grade_occurrence_users', $conditions));
        }
        $this->assertEquals([400.0, 200.0], $this->grade($zoom, $early->id));
    }

    /**
     * The maximum grows without rescaling the grades stored earlier.
     */
    public function test_growing_maximum_does_not_rescale(): void {
        global $DB;

        $student = $this->student();
        $first = $this->now - 3 * HOURSECS;
        $second = $this->now + 5 * MINSECS;
        $zoom = $this->create_meeting([[1, $first, 1800], [2, $second, 1800]], 'entry', 100, $this->now - DAYSECS);

        $this->join($zoom, $student->id, $first);
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $student->id));

        // The second session opens; the student has not joined it.
        occurrences::seed_and_close();
        $this->assertEquals([200.0, 100.0], $this->grade($zoom, $student->id));

        $item = grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'zoom', 'iteminstance' => $zoom->id, 'itemnumber' => 0]);
        $grade = $DB->get_record('grade_grades', ['itemid' => $item->id, 'userid' => $student->id]);
        $this->assertEquals(200.0, (float) $grade->rawgrademax);
        $this->assertEquals(100.0, (float) $grade->rawgrade);
    }

    /**
     * Saving the activity or refreshing it never resets the cumulative maximum.
     */
    public function test_save_and_refresh_keep_maximum(): void {
        global $DB;

        $student = $this->student();
        $first = $this->now - 3 * HOURSECS;
        $second = $this->now + 5 * MINSECS;
        $sessions = [[1, $first, 1800], [2, $second, 1800]];
        $zoom = $this->create_meeting($sessions, 'entry', 100, $this->now - DAYSECS);
        $this->join($zoom, $student->id, $first);
        $this->join($zoom, $student->id, $second);
        $this->assertEquals([200.0, 200.0], $this->grade($zoom, $student->id));

        // What the edit form passes on save: no cumulativegradingstart.
        $form = $DB->get_record('zoom', ['id' => $zoom->id]);
        unset($form->cumulativegradingstart);
        zoom_grade_item_update($form);
        $this->assertEquals([200.0, 200.0], $this->grade($zoom, $student->id));

        zoom_update_grades($DB->get_record('zoom', ['id' => $zoom->id]));
        $this->assertEquals([200.0, 200.0], $this->grade($zoom, $student->id));

        $this->sync($zoom, $sessions);
        $this->assertEquals([200.0, 200.0], $this->grade($zoom, $student->id));

        // Changing the points per occurrence rescales the total, as the scores are shares.
        $DB->set_field('zoom', 'grade', 50, ['id' => $zoom->id]);
        zoom_grade_item_update($DB->get_record('zoom', ['id' => $zoom->id]));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $student->id));
    }

    /**
     * Add an attendance duration report with its participants and grade it as the task does.
     *
     * @param stdClass $zoom
     * @param string $uuid
     * @param int $start
     * @param int $end
     * @param array $participants list of [userid, join, leave]
     * @return int id of the report
     */
    private function report(stdClass $zoom, $uuid, $start, $end, array $participants) {
        global $DB;

        $detailsid = $DB->insert_record('zoom_meeting_details', (object) [
            'uuid' => $uuid,
            'meeting_id' => $zoom->meeting_id,
            'start_time' => $start,
            'end_time' => $end,
            'duration' => $end - $start,
            'topic' => 'Topic',
            'zoomid' => $zoom->id,
        ]);
        foreach ($participants as $i => [$userid, $join, $leave]) {
            $DB->insert_record('zoom_meeting_participants', (object) [
                'userid' => $userid,
                'zoomuserid' => 'z' . $userid . $uuid . $i,
                'uuid' => 'p' . $userid . $uuid . $i,
                'join_time' => $join,
                'leave_time' => $leave,
                'duration' => $leave - $join,
                'name' => 'User ' . $userid,
                'detailsid' => $detailsid,
            ]);
        }

        $task = new \mod_zoom\task\get_meeting_reports();
        ob_start();
        $task->grading_participant_upon_duration($DB->get_record('zoom', ['id' => $zoom->id]), $detailsid);
        ob_end_clean();

        return $detailsid;
    }

    /**
     * A late report of the same session corrects the 0 an absent student was given, and leaves the students who are not in it.
     */
    public function test_duration_late_report_corrects_zero(): void {
        $a = $this->student();
        $b = $this->student();
        $zoom = $this->create_meeting([[1, $this->now - 3 * HOURSECS, 3600]], 'period');
        $start = $this->now - 3 * HOURSECS;

        $this->report($zoom, 'r1', $start, $start + 3600, [[$a->id, $start, $start + 3600]]);
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $a->id));
        $this->assertEquals([100.0, 0.0], $this->grade($zoom, $b->id));

        // The host restarted the meeting; its report arrives later and has student b for half of it.
        $this->report($zoom, 'r2', $start + 3600 + 5 * MINSECS, $start + 7200 + 5 * MINSECS, [
            [$b->id, $start + 3600 + 5 * MINSECS, $start + 5400 + 5 * MINSECS],
        ]);

        $this->assertCount(1, $this->rows($zoom));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $a->id));
        $this->assertEquals([100.0, 50.0], $this->grade($zoom, $b->id));
    }

    /**
     * Overlapping reports of one session belong to one occurrence, which is counted once.
     */
    public function test_duration_overlapping_reports_share_one_occurrence(): void {
        $a = $this->student();
        $start = $this->now - 5 * HOURSECS;
        $zoom = $this->create_meeting([[1, $start, 3600]], 'period');

        $this->report($zoom, 'r1', $start, $start + 2400, [[$a->id, $start, $start + 2400]]);
        $this->report($zoom, 'r2', $start + 1200, $start + 3600, [[$a->id, $start + 1200, $start + 3600]]);

        $rows = $this->rows($zoom);
        $this->assertCount(1, $rows);
        $this->assertEquals($start, $rows[0]->reportstart);
        $this->assertEquals($start + 3600, $rows[0]->reportend);
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $a->id));
    }

    /**
     * Reports arriving out of order still belong to the same occurrence, and separate sessions stay separate.
     */
    public function test_duration_reports_out_of_order(): void {
        $a = $this->student();
        $start = $this->now - DAYSECS;
        $zoom = $this->create_meeting([[1, $start, 3600], [2, $start + DAYSECS - HOURSECS, 3600]], 'period');

        $this->report($zoom, 'late', $start + 2400, $start + 3600, [[$a->id, $start + 2400, $start + 3600]]);
        $this->report($zoom, 'early', $start, $start + 1800, [[$a->id, $start, $start + 1800]]);

        $rows = $this->rows($zoom);
        $this->assertCount(1, $rows);
        $this->assertEquals($start, $rows[0]->occurrencetime, 'The occurrence is recorded at the start of its session');
        $this->assertEquals($start, $rows[0]->reportstart);
        // Each report is graded on its own, and the student attended all of both.
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $a->id));

        // The next day's session is a separate occurrence.
        $this->report($zoom, 'next', $start + DAYSECS - HOURSECS, $start + DAYSECS, []);
        $this->assertCount(2, $this->rows($zoom));
        $this->assertEquals([200.0, 100.0], $this->grade($zoom, $a->id));
    }

    /**
     * A report of a restarted meeting is graded on its own, so a student who left before the restart keeps their score.
     *
     * Both reports of the session belong to one occurrence, so the maximum grows by one occurrence, not two.
     */
    public function test_duration_restarted_meeting(): void {
        global $DB;

        $a = $this->student();
        $b = $this->student();
        $previous = $this->now - DAYSECS - 3 * HOURSECS;
        $start = $this->now - 3 * HOURSECS;
        $zoom = $this->create_meeting([[1, $previous, 600], [2, $start, 600]], 'period', 70);

        // The previous session.
        $this->report($zoom, 'r87', $previous, $previous + 993, [
            [$a->id, $previous, $previous + 991],
            [$b->id, $previous + 75, $previous + 992],
        ]);
        [$max, $grade] = $this->grade($zoom, $a->id);
        $this->assertEquals(70.0, $max);
        $this->assertEqualsWithDelta(69.86, $grade, 0.01);
        $this->assertEqualsWithDelta(64.64, $this->grade($zoom, $b->id)[1], 0.01);

        // The first report of this session.
        $this->report($zoom, 'r92', $start, $start + 799, [
            [$b->id, $start, $start + 775],
            [$a->id, $start + 1, $start + 798],
        ]);
        [$max, $grade] = $this->grade($zoom, $a->id);
        $this->assertEquals(140.0, $max);
        $this->assertEqualsWithDelta(139.68, $grade, 0.01);
        $this->assertEqualsWithDelta(132.54, $this->grade($zoom, $b->id)[1], 0.01);

        // The host restarted the meeting after a gap, and only b is in the report of the restart.
        $restart = $start + 799 + 167;
        $this->report($zoom, 'r93', $restart, $restart + 572, [[$b->id, $restart, $restart + 572]]);

        $rows = $this->rows($zoom);
        $this->assertCount(2, $rows, 'Both reports belong to one occurrence');
        $this->assertEquals($start, $rows[1]->reportstart);
        $this->assertEquals($restart + 572, $rows[1]->reportend);

        // The score of a is not recalculated against the 799 + 572 seconds of both reports.
        $score = $DB->get_field('zoom_grade_occurrence_users', 'score', ['occurrenceid' => $rows[1]->id, 'userid' => $a->id]);
        $this->assertEqualsWithDelta(797 / 799, $score, 0.00001);
        [$max, $grade] = $this->grade($zoom, $a->id);
        $this->assertEquals(140.0, $max);
        $this->assertEqualsWithDelta(139.68, $grade, 0.01);

        // Student b keeps the higher of the two report scores.
        $score = $DB->get_field('zoom_grade_occurrence_users', 'score', ['occurrenceid' => $rows[1]->id, 'userid' => $b->id]);
        $this->assertEqualsWithDelta(1, $score, 0.00001);
        $this->assertEqualsWithDelta(134.64, $this->grade($zoom, $b->id)[1], 0.01);
    }

    /**
     * A student in more than one report of a session keeps the highest score, whatever order the reports arrive in.
     *
     * Rejoining a restarted meeting for a few minutes must not lower a score already earned.
     */
    public function test_duration_restarted_meeting_keeps_highest_score(): void {
        $start = $this->now - 3 * HOURSECS;
        $restart = $start + 799 + 167;
        $full = 70 * 775 / 799;

        // The full report first, then a short rejoin after the restart.
        $a = $this->student();
        $zoom = $this->create_meeting([[1, $start, 600]], 'period', 70);
        $this->report($zoom, 'r1', $start, $start + 799, [[$a->id, $start, $start + 775]]);
        $this->report($zoom, 'r2', $restart, $restart + 572, [[$a->id, $restart, $restart + 286]]);

        $this->assertCount(1, $this->rows($zoom));
        [$max, $grade] = $this->grade($zoom, $a->id);
        $this->assertEquals(70.0, $max);
        $this->assertEqualsWithDelta($full, $grade, 0.01);

        // The same reports in the other order give the same grade.
        $b = $this->student();
        $other = $this->create_meeting([[1, $start, 600]], 'period', 70);
        $this->report($other, 'o2', $restart, $restart + 572, [[$b->id, $restart, $restart + 286]]);
        $this->assertEqualsWithDelta(35.0, $this->grade($other, $b->id)[1], 0.01);
        $this->report($other, 'o1', $start, $start + 799, [[$b->id, $start, $start + 775]]);

        $this->assertCount(1, $this->rows($other));
        $this->assertEqualsWithDelta($full, $this->grade($other, $b->id)[1], 0.01);
    }

    /**
     * A report that arrives after the calendar synchronisation removed its ended event still counts.
     */
    public function test_duration_report_without_calendar_event(): void {
        global $DB;

        $a = $this->student();
        $start = $this->now - 3 * HOURSECS;
        $zoom = $this->create_meeting([[1, $start, 3600]], 'period', 100, $start - HOURSECS);

        // Zoom no longer lists the ended occurrence, so its event is removed. The session is remembered, but does not count yet.
        $this->sync($zoom, []);
        $this->assertEquals(0, $DB->count_records('event', ['modulename' => 'zoom', 'instance' => $zoom->id]));
        $this->assertCount(1, $this->rows($zoom));
        occurrences::recalculate($zoom);
        $this->assertEquals([100.0, null], $this->grade($zoom, $a->id));

        $this->report($zoom, 'r1', $start, $start + 3600, [[$a->id, $start, $start + 1800]]);

        $rows = $this->rows($zoom);
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]->flaggedforreview);
        $this->assertEquals([100.0, 50.0], $this->grade($zoom, $a->id));
    }

    /**
     * A session held outside the schedule, such as a student alone in a meeting started without the host, does not count.
     */
    public function test_duration_session_outside_schedule_is_flagged(): void {
        global $DB;

        $a = $this->student();
        $b = $this->student();
        $start = $this->now - DAYSECS;
        $zoom = $this->create_meeting([[1, $start, 3600], [2, $start + DAYSECS - 2 * HOURSECS, 3600]], 'period');

        $this->report($zoom, 'class', $start, $start + 3600, [[$a->id, $start, $start + 1800], [$b->id, $start, $start + 3600]]);
        $this->assertEquals([100.0, 50.0], $this->grade($zoom, $a->id));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $b->id));

        // Student a sits alone in the meeting twice between the sessions.
        $solo = $start + 6 * HOURSECS;
        $this->report($zoom, 'solo1', $solo, $solo + 1800, [[$a->id, $solo, $solo + 1800]]);
        $later = $solo + 3 * HOURSECS;
        $this->report($zoom, 'solo2', $later, $later + 600, [[$a->id, $later, $later + 600]]);

        $flagged = occurrences::get_flagged($zoom->id);
        $this->assertCount(2, $flagged);
        $this->assertCount(3, $this->rows($zoom));
        $this->assertEquals([100.0, 50.0], $this->grade($zoom, $a->id), 'The maximum and grades are unchanged');
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $b->id), 'Classmates are not given 0');

        // The next scheduled session counts as usual, though the host started it 10 minutes early.
        $next = $start + DAYSECS - 2 * HOURSECS;
        $this->report($zoom, 'next', $next - 10 * MINSECS, $next + 3600, [[$b->id, $next - 10 * MINSECS, $next + 3600]]);
        $this->assertEquals([200.0, 50.0], $this->grade($zoom, $a->id));
        $this->assertEquals([200.0, 200.0], $this->grade($zoom, $b->id));
        $this->assertCount(2, occurrences::get_flagged($zoom->id));

        // A teacher discards one solo session and keeps the other, which then counts like any session.
        [$first, $second] = array_values($flagged);
        occurrences::resolve_flagged($zoom, $first->id, 'discard');
        occurrences::resolve_flagged($zoom, $second->id, 'keep');
        $this->assertCount(0, occurrences::get_flagged($zoom->id));
        $this->assertEquals([300.0, 150.0], $this->grade($zoom, $a->id));
        $this->assertEquals([300.0, 200.0], $this->grade($zoom, $b->id));
        $this->assertEquals(0, $DB->count_records('zoom_grade_occurrences', ['id' => $first->id]));
    }

    /**
     * A host's test meeting before the first session does not count, and a later report of it stays with it.
     */
    public function test_duration_test_meeting_is_flagged(): void {
        $a = $this->student();
        $start = $this->now - 3 * HOURSECS;
        $test = $start - DAYSECS;
        $zoom = $this->create_meeting([[1, $start, 3600]], 'period', 100, $test - HOURSECS);

        // The host tests the meeting the day before, restarting it once.
        $this->report($zoom, 't1', $test, $test + 300, []);
        $this->report($zoom, 't2', $test + 600, $test + 900, []);
        $this->assertCount(1, occurrences::get_flagged($zoom->id), 'The restarted test meeting is one session');

        $this->report($zoom, 'class', $start, $start + 3600, [[$a->id, $start, $start + 3600]]);
        $this->assertCount(2, $this->rows($zoom));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $a->id));
    }

    /**
     * Activities that are not graded cumulatively keep the upstream behaviour.
     */
    public function test_other_activities_keep_upstream_behaviour(): void {
        global $DB;

        $student = $this->student();
        $start = $this->now + 5 * MINSECS;

        // An activity that existed before the upgrade.
        $zoom = $this->create_meeting([[1, $start, 1800]], 'entry', 100);
        $DB->set_field('zoom', 'cumulativegradingstart', null, ['id' => $zoom->id]);
        $zoom = $DB->get_record('zoom', ['id' => $zoom->id]);
        $this->sync($zoom, [[2, $start + 5 * MINSECS, 1800]]);
        occurrences::seed_and_close();
        zoom_grade_item_update($zoom, ['userid' => $student->id, 'rawgrade' => 100]);
        $this->assertCount(0, $this->rows($zoom));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $student->id));

        // A recurring meeting without a fixed time.
        $notime = $this->create_meeting([], 'entry', 100);
        $DB->set_field('zoom', 'recurrence_type', ZOOM_RECURRINGTYPE_NOTIME, ['id' => $notime->id]);
        occurrences::seed_and_close();
        $this->assertCount(0, $this->rows($notime));

        // A recurring meeting graded with a scale.
        $scale = $this->getDataGenerator()->create_scale();
        $scaled = $this->create_meeting([[1, $start, 1800]], 'entry', -$scale->id);
        occurrences::seed_and_close();
        $this->assertCount(0, $this->rows($scaled));

        // A recurring meeting without a grade.
        $ungraded = $this->create_meeting([[1, $start, 1800]], 'entry', 0);
        occurrences::seed_and_close();
        $this->assertCount(0, $this->rows($ungraded));

        // A meeting that is not recurring keeps its maximum at the activity grade.
        $single = $this->getDataGenerator()->create_module('zoom', [
            'course' => $this->course->id,
            'grade' => 60,
            'start_time' => $start,
        ]);
        zoom_grade_item_update($DB->get_record('zoom', ['id' => $single->id]), ['userid' => $student->id, 'rawgrade' => 60]);
        $this->assertEquals([60.0, 60.0], $this->grade($single, $student->id));
        $this->assertCount(0, $this->rows($single));
    }

    /**
     * The duration grading of a meeting that is not recurring is left exactly as upstream.
     *
     * Upstream means to only ever raise a grade, but it reads the old grades with grade_get_grades()
     * without user ids, which returns none, so the last report wins. That is kept as it is.
     */
    public function test_non_recurring_duration_unchanged(): void {
        global $DB;

        $a = $this->student();
        $start = $this->now - 3 * HOURSECS;
        $zoom = $this->getDataGenerator()->create_module('zoom', [
            'course' => $this->course->id,
            'grade' => 100,
            'grading_method' => 'period',
            'start_time' => $start,
            'duration' => 3600,
        ]);
        $zoom = $DB->get_record('zoom', ['id' => $zoom->id]);

        $this->report($zoom, 'n1', $start, $start + 3600, [[$a->id, $start, $start + 3600]]);
        $this->report($zoom, 'n2', $start, $start + 3600, [[$a->id, $start, $start + 600]]);

        $this->assertCount(0, $this->rows($zoom));
        [$max, $grade] = $this->grade($zoom, $a->id);
        $this->assertEquals(100.0, $max);
        $this->assertEqualsWithDelta(100 * 600 / 3600, $grade, 0.001);
    }

    /**
     * Reset and delete remove the occurrences, so a recalculation cannot bring grades back.
     */
    public function test_reset_and_delete(): void {
        global $DB;

        $student = $this->student();
        $zoom = $this->create_meeting([[1, $this->now + 5 * MINSECS, 1800]]);
        $this->join($zoom, $student->id);
        $this->assertCount(1, $this->rows($zoom));

        zoom_reset_userdata((object) ['courseid' => $this->course->id, 'reset_zoom_all' => 1]);
        $this->assertCount(0, $this->rows($zoom));
        occurrences::recalculate($zoom);
        $this->assertEquals([100.0, null], $this->grade($zoom, $student->id));

        $this->join($zoom, $student->id);
        $this->assertCount(1, $this->rows($zoom));
        $cm = get_coursemodule_from_instance('zoom', $zoom->id);
        course_delete_module($cm->id);
        $this->assertEquals(0, $DB->count_records('zoom_grade_occurrences', ['zoomid' => $zoom->id]));
        $this->assertEquals(0, $DB->count_records('zoom_grade_occurrence_users'));
    }

    /**
     * The hourly task does not record again the sessions held before a course reset.
     */
    public function test_reset_does_not_record_past_sessions_again(): void {
        global $DB;

        $student = $this->student();
        $past = $this->now - 3 * HOURSECS;
        $zoom = $this->create_meeting([[1, $past, 1800], [2, $this->now + DAYSECS, 1800]], 'entry', 100, $past - HOURSECS);
        occurrences::seed_and_close();
        $this->assertCount(1, $this->rows($zoom));
        $this->assertEquals([100.0, 0.0], $this->grade($zoom, $student->id));

        zoom_reset_userdata((object) ['courseid' => $this->course->id, 'reset_zoom_all' => 1]);
        $this->assertGreaterThanOrEqual($this->now, $DB->get_field('zoom', 'cumulativegradingstart', ['id' => $zoom->id]));

        // The past session's calendar event is still there, but it is not recorded or closed again.
        occurrences::seed_and_close();
        $this->assertCount(0, $this->rows($zoom));
        $this->assertEquals([100.0, null], $this->grade($zoom, $student->id));

        // Sessions after the reset are recorded as before.
        occurrences::seed_and_close($this->now + DAYSECS + HOURSECS);
        $this->assertCount(1, $this->rows($zoom));
    }

    /**
     * A report of a session held before a course reset is not graded when the reports task fetches it again.
     */
    public function test_reset_does_not_grade_earlier_reports_again(): void {
        global $DB;

        $a = $this->student();
        $b = $this->student();
        $start = $this->now - 3 * HOURSECS;
        $next = $this->now + 5 * MINSECS;
        $zoom = $this->create_meeting([[1, $start, 3600], [2, $next, 3600]], 'period');
        $this->report($zoom, 'r1', $start, $start + 3600, [[$a->id, $start, $start + 3600]]);
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $a->id));
        $this->assertEquals([100.0, 0.0], $this->grade($zoom, $b->id));

        zoom_reset_userdata((object) ['courseid' => $this->course->id, 'reset_zoom_all' => 1]);
        $zoom = $DB->get_record('zoom', ['id' => $zoom->id]);

        // The reset deleted the participants, so the task stores them again and grades the report.
        $this->report($zoom, 'r1again', $start, $start + 3600, [[$a->id, $start, $start + 3600]]);
        $this->assertCount(0, $this->rows($zoom));
        $this->assertEquals([100.0, null], $this->grade($zoom, $a->id));
        $this->assertEquals([100.0, null], $this->grade($zoom, $b->id));

        // A session held after the reset is graded as before.
        $this->report($zoom, 'r2', $next, $next + 3600, [[$b->id, $next, $next + 3600]]);
        $this->assertCount(1, $this->rows($zoom));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $b->id));
    }

    /**
     * A teacher can discard an occurrence that counts, such as one kept by mistake, but only resolve flagged ones.
     */
    public function test_discard_counted_occurrence(): void {
        $a = $this->student();
        $start = $this->now - DAYSECS;
        $zoom = $this->create_meeting([[1, $start, 3600], [2, $start + 20 * HOURSECS, 3600]], 'period');
        $this->report($zoom, 'r1', $start, $start + 3600, [[$a->id, $start, $start + 3600]]);
        $second = $start + 20 * HOURSECS;
        $this->report($zoom, 'r2', $second, $second + 3600, [[$a->id, $second, $second + 1800]]);
        $this->assertEquals([200.0, 150.0], $this->grade($zoom, $a->id));

        $counted = occurrences::get_counted($zoom);
        $this->assertCount(2, $counted);
        $this->assertEquals([1, 1], array_values(array_map('intval', array_column($counted, 'attended'))));
        [$first, $last] = array_values($counted);

        try {
            occurrences::resolve_flagged($zoom, $last->id, 'keep');
            $this->fail('Only a flagged occurrence can be kept');
        } catch (\moodle_exception $e) {
            $this->assertEquals('occurrencenotflagged', $e->errorcode);
        }

        occurrences::resolve_flagged($zoom, $last->id, 'discard');
        $this->assertCount(1, $this->rows($zoom));
        $this->assertEquals([100.0, 100.0], $this->grade($zoom, $a->id));
        $this->assertEquals($first->id, $this->rows($zoom)[0]->id);
    }

    /**
     * Back up and restore the course, with or without user data.
     *
     * @param bool $users
     * @param int $shift seconds to move the course start date by in the restore
     * @return int id of the new course
     */
    private function backup_and_restore($users, $shift = 0) {
        global $CFG, $USER;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $CFG->backup_file_logger_level = backup::LOG_NONE;

        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $this->course->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_value($users);
        $bc->execute_plan();
        $results = $bc->get_results();
        $file = $results['backup_destination'];
        $bc->destroy();

        $folder = 'zoomtest' . ($users ? 'users' : 'nousers') . $shift;
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $CFG->tempdir . '/backup/' . $folder);

        $newcourseid = \restore_dbops::create_new_course('Restored', 'R' . (int) $users, $this->course->category);
        $rc = new restore_controller(
            $folder,
            $newcourseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_value($users);
        if ($shift) {
            $rc->get_plan()->get_setting('course_startdate')->set_value($this->course->startdate + $shift);
        }

        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        return $newcourseid;
    }

    /**
     * Backup and restore with user data carry the occurrences and rebuild the grades.
     */
    public function test_backup_restore_with_users(): void {
        global $DB;

        $student = $this->student();
        $first = $this->now - 3 * HOURSECS;
        $zoom = $this->create_meeting(
            [[1, $first, 1800], [2, $this->now + 5 * MINSECS, 1800]],
            'entry',
            100,
            $this->now - DAYSECS
        );
        $this->join($zoom, $student->id, $first);
        occurrences::seed_and_close();

        $newcourseid = $this->backup_and_restore(true);

        $newzoom = $DB->get_record('zoom', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertNotEmpty($newzoom->cumulativegradingstart);
        $this->assertEquals(2, $DB->count_records('zoom_grade_occurrences', ['zoomid' => $newzoom->id]));

        $item = grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'zoom', 'iteminstance' => $newzoom->id, 'itemnumber' => 0]);
        $this->assertEquals(200.0, (float) $item->grademax);
        $grade = grade_grade::fetch(['itemid' => $item->id, 'userid' => $student->id]);
        $this->assertEquals(100.0, (float) $grade->finalgrade);
    }

    /**
     * A restore that shifts the course dates moves the cumulative grading start with the occurrences.
     */
    public function test_backup_restore_with_date_shift(): void {
        global $DB;

        $student = $this->student();
        $since = $this->now - DAYSECS;
        $first = $this->now - 3 * HOURSECS;
        $zoom = $this->create_meeting(
            [[1, $first, 1800], [2, $this->now + DAYSECS, 1800]],
            'entry',
            100,
            $since
        );
        $DB->set_field('zoom', 'name', 'Cumulative', ['id' => $zoom->id]);
        $this->join($zoom, $student->id, $first);

        // An activity that keeps the upstream grading must keep doing so.
        $legacy = $this->create_meeting([[1, $this->now + DAYSECS, 1800]]);
        $DB->set_field('zoom', 'cumulativegradingstart', null, ['id' => $legacy->id]);
        $DB->set_field('zoom', 'name', 'Legacy', ['id' => $legacy->id]);

        $shift = 7 * DAYSECS;
        $newcourseid = $this->backup_and_restore(true, $shift);

        $newzoom = $DB->get_record('zoom', ['course' => $newcourseid, 'name' => 'Cumulative'], '*', MUST_EXIST);
        $this->assertEquals($since + $shift, $newzoom->cumulativegradingstart);
        $occurrence = $DB->get_record('zoom_grade_occurrences', ['zoomid' => $newzoom->id], '*', MUST_EXIST);
        $this->assertEquals($first + $shift, $occurrence->occurrencetime);
        $this->assertGreaterThanOrEqual($newzoom->cumulativegradingstart, $occurrence->occurrencetime);

        $newlegacy = $DB->get_record('zoom', ['course' => $newcourseid, 'name' => 'Legacy'], '*', MUST_EXIST);
        $this->assertNull($newlegacy->cumulativegradingstart);
    }

    /**
     * Backup and restore without user data start from no occurrences and one occurrence's points.
     */
    public function test_backup_restore_without_users(): void {
        global $DB;

        $student = $this->student();
        $zoom = $this->create_meeting([[1, $this->now + 5 * MINSECS, 1800]], 'entry', 100);
        $this->join($zoom, $student->id);

        $newcourseid = $this->backup_and_restore(false);

        $newzoom = $DB->get_record('zoom', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertEquals(0, $DB->count_records('zoom_grade_occurrences', ['zoomid' => $newzoom->id]));
        $item = grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'zoom', 'iteminstance' => $newzoom->id, 'itemnumber' => 0]);
        $this->assertEquals(100.0, (float) $item->grademax);
    }
    /**
     * Save a cumulative activity through the edit form path, as modedit.php does.
     *
     * The real form is built, so its grade field locks the maximum points because grades exist, and
     * the field's value is taken from a submission that lacks the locked points, as a browser sends it.
     * The activity is then saved with update_moduleinfo(). Zoom answers every call with $response.
     *
     * @param stdClass $zoom
     * @param string $response JSON Zoom returns
     * @param string $gradingmethod grading method to save
     */
    private function save_through_edit_form(stdClass $zoom, $response, $gradingmethod) {
        global $CFG, $PAGE;

        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/zoom/mod_form.php');

        // The curl mock serves the last queued response first, so the sentinel queued first comes out last.
        $sentinel = '{"sentinel":true}';
        $queued = 20;
        \curl::mock_response($sentinel);
        for ($i = 0; $i < $queued; $i++) {
            \curl::mock_response($response);
        }

        try {
            rebuild_course_cache($this->course->id, true);
            $cm = get_coursemodule_from_instance('zoom', $zoom->id, 0, false, MUST_EXIST);
            [$cm, , , $data, $cw] = get_moduleinfo_data($cm, $this->course);

            // As require_login() in modedit.php does.
            $PAGE = new \moodle_page();
            $PAGE->set_course($this->course);
            $PAGE->set_url('/course/modedit.php', ['update' => $cm->id]);

            // The real form, with access to its grade field.
            $form = new class ($data, $cw->section, $cm, $this->course) extends \mod_zoom_mod_form {
                /**
                 * Name the module, as the class name does not give it.
                 *
                 * @param stdClass $current
                 * @param int $section
                 * @param stdClass $cm
                 * @param stdClass $course
                 */
                public function __construct($current, $section, $cm, $course) {
                    $this->_modname = 'zoom';
                    parent::__construct($current, $section, $cm, $course);
                }

                /**
                 * Get a field of the form.
                 *
                 * @param string $name
                 * @return \HTML_QuickForm_element
                 */
                public function get_field($name) {
                    return $this->_form->getElement($name);
                }
            };
            $element = $form->get_field('grade');
            $this->assertTrue($element->hasgrades, 'Grades lock the maximum points');
            $submitted = ['grade' => ['modgrade_type' => 'point']];
            $data->grade = $element->exportValue($submitted)['grade'];

            $data->grading_method = $gradingmethod;
            $data->introeditor = ['text' => '', 'format' => FORMAT_HTML, 'itemid' => file_get_unused_draft_itemid()];
            update_moduleinfo($cm, $data, $this->course);
        } finally {
            // Use up the responses left over, so they cannot answer another test's requests.
            $curl = new \curl();
            for ($i = 0; $i <= $queued; $i++) {
                if ($curl->get('https://zoom.invalid/') === $sentinel) {
                    break;
                }
            }
        }
    }

    /**
     * Saving the activity through the edit form keeps the points per occurrence, however many times.
     *
     * The form's grade field is locked once grades exist and returns the grade item maximum, which for
     * a cumulative activity is the points times the occurrences; saving that as the points compounded.
     */
    public function test_edit_form_save_keeps_points_per_occurrence(): void {
        global $DB, $USER;

        $student = $this->student();
        $absent = $this->student();
        $first = $this->now - 3 * HOURSECS;
        $second = $this->now + 5 * MINSECS;
        $zoom = $this->create_meeting([[1, $first, 1800], [2, $second, 1800]], 'entry', 100, $this->now - DAYSECS);
        $this->join($zoom, $student->id, $first);
        $this->join($zoom, $student->id, $second);
        occurrences::seed_and_close();
        $this->assertEquals([200.0, 200.0], $this->grade($zoom, $student->id));

        // A configured Zoom connection whose calls the curl mock answers.
        set_config('clientid', 'id', 'zoom');
        set_config('clientsecret', 'secret', 'zoom');
        set_config('accountid', 'account', 'zoom');
        $oauth = cache::make('mod_zoom', 'oauth');
        $oauth->set('accesstoken', 'token');
        $oauth->set('expires', time() + HOURSECS);
        $oauth->set('scopes', []);
        // The host's Zoom user, as zoom_get_user() caches it.
        $key = sha1(strtolower((string) zoom_get_api_identifier($USER)));
        cache::make('mod_zoom', 'zoomuser')->set($key, (object) ['id' => 'host', 'email' => $USER->email]);

        $iso = function ($time) {
            return gmdate('Y-m-d\TH:i:s\Z', $time);
        };
        $response = json_encode([
            'id' => (int) $zoom->meeting_id,
            'host_id' => $zoom->host_id,
            'email' => $USER->email,
            'type' => ZOOM_RECURRING_FIXED_MEETING,
            'topic' => $zoom->name,
            'start_time' => $iso($first),
            'duration' => 30,
            'timezone' => 'UTC',
            'join_url' => 'https://zoom.us/j/1',
            'users' => [],
            'schedulers' => [],
            'meeting_security' => new stdClass(),
            'recording' => ['auto_recording' => 'none'],
            'page_count' => 1,
            'total_records' => 0,
            'recurrence' => ['type' => ZOOM_RECURRINGTYPE_DAILY, 'repeat_interval' => 1, 'end_times' => 2],
            'occurrences' => [
                ['occurrence_id' => '1', 'start_time' => $iso($first), 'duration' => 30, 'status' => 'available'],
                ['occurrence_id' => '2', 'start_time' => $iso($second), 'duration' => 30, 'status' => 'available'],
            ],
            'settings' => new stdClass(),
            'tracking_fields' => [],
        ]);

        // The staging edit: switch the grading method. Then save again unchanged, which used to compound.
        foreach (['period', 'period'] as $method) {
            $this->save_through_edit_form($zoom, $response, $method);

            $this->assertEquals(100, $DB->get_field('zoom', 'grade', ['id' => $zoom->id]), 'Points per occurrence');
            $this->assertEquals([200.0, 200.0], $this->grade($zoom, $student->id));
            $this->assertEquals([200.0, 0.0], $this->grade($zoom, $absent->id));
        }

        $this->assertEquals('period', $DB->get_field('zoom', 'grading_method', ['id' => $zoom->id]));
        $this->assertCount(2, $this->rows($zoom));
    }
}
