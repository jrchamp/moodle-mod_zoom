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
 * Contains class mod_zoom\privacy\provider
 *
 * @package    mod_zoom
 * @copyright  2018 UC Regents
 * @author     Kubilay Agi
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_zoom\privacy;

use context;
use context_module;
use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\provider as metadata_provider;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\core_userlist_provider;
use core_privacy\local\request\helper;
use core_privacy\local\request\plugin\provider as request_plugin_provider;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use moodle_exception;
use stdClass;

/**
 * Ad hoc task that performs the actions for approved data privacy requests.
 */
class provider implements core_userlist_provider, metadata_provider, request_plugin_provider {
    /**
     * Returns meta data about this system.
     *
     * @param   collection $coll The collection to add metadata to.
     * @return  collection  The array of metadata
     */
    public static function get_metadata(collection $coll): collection {
        // Add all user data fields to the collection.

        $coll->add_database_table('zoom_meeting_participants', [
            'userid' => 'privacy:metadata:zoom_meeting_participants:userid',
            'zoomuserid' => 'privacy:metadata:zoom_meeting_participants:zoomuserid',
            'uuid' => 'privacy:metadata:zoom_meeting_participants:uuid',
            'name' => 'privacy:metadata:zoom_meeting_participants:name',
            'user_email' => 'privacy:metadata:zoom_meeting_participants:user_email',
            'join_time' => 'privacy:metadata:zoom_meeting_participants:join_time',
            'leave_time' => 'privacy:metadata:zoom_meeting_participants:leave_time',
            'duration' => 'privacy:metadata:zoom_meeting_participants:duration',
        ], 'privacy:metadata:zoom_meeting_participants');

        $coll->add_database_table(
            'zoom_meeting_details',
            ['topic' => 'privacy:metadata:zoom_meeting_details:topic'],
            'privacy:metadata:zoom_meeting_details'
        );

        $coll->add_database_table(
            'zoom_meeting_recordings_view',
            ['userid' => 'privacy:metadata:zoom_meeting_view:userid'],
            'privacy:metadata:zoom_meeting_view'
        );

        $coll->add_database_table(
            'zoom_breakout_participants',
            ['userid' => 'privacy:metadata:zoom_breakout_participants:userid'],
            'privacy:metadata:zoom_breakout_participants'
        );

        $coll->add_database_table(
            'zoom',
            ['alternative_hosts' => 'privacy:metadata:zoom:alternative_hosts'],
            'privacy:metadata:zoom_table'
        );

        // Personal data is transmitted to the external Zoom service.
        $coll->add_external_location_link('zoom', [
            'email' => 'privacy:metadata:zoom:email',
            'firstname' => 'privacy:metadata:zoom:firstname',
            'lastname' => 'privacy:metadata:zoom:lastname',
            'name' => 'privacy:metadata:zoom:name',
        ], 'privacy:metadata:zoom');

        return $coll;
    }

    /**
     * Get the list of contexts that contain user information for the specified user.
     *
     * @param   int $userid The user to search.
     * @return  contextlist   $contextlist  The list of contexts used in this plugin.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;

        // Query the database for context IDs give a specific user ID and return these to the user.

        $contextlist = new contextlist();

        $params = [
            'modname' => 'zoom',
            'contextlevel' => CONTEXT_MODULE,
            'userid' => $userid,
        ];

        // Meeting participants.
        $sql = 'SELECT c.id
                  FROM {context} c
                  JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {zoom} z ON z.id = cm.instance
                  JOIN {zoom_meeting_details} zmd ON zmd.zoomid = z.id
                  JOIN {zoom_meeting_participants} zmp ON zmp.detailsid = zmd.id
                 WHERE zmp.userid = :userid';
        $contextlist->add_from_sql($sql, $params);

        // Recording views.
        $sql = 'SELECT c.id
                  FROM {context} c
                  JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {zoom} z ON z.id = cm.instance
                  JOIN {zoom_meeting_recordings} zmr ON zmr.zoomid = z.id
                  JOIN {zoom_meeting_recordings_view} zmrv ON zmrv.recordingsid = zmr.id
                 WHERE zmrv.userid = :userid';
        $contextlist->add_from_sql($sql, $params);

        // Breakout room participants.
        $sql = 'SELECT c.id
                  FROM {context} c
                  JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {zoom} z ON z.id = cm.instance
                  JOIN {zoom_meeting_breakout_rooms} zmbr ON zmbr.zoomid = z.id
                  JOIN {zoom_breakout_participants} zbp ON zbp.breakoutroomid = zmbr.id
                 WHERE zbp.userid = :userid';
        $contextlist->add_from_sql($sql, $params);

        // Alternative hosts.
        if ($user = $DB->get_record('user', ['id' => $userid], 'id, email')) {
            if (!empty($user->email)) {
                $sql = 'SELECT c.id
                          FROM {context} c
                          JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
                          JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                          JOIN {zoom} z ON z.id = cm.instance
                         WHERE ' . $DB->sql_like('z.alternative_hosts', ':alternativehost', false);
                $params = [
                    'modname' => 'zoom',
                    'contextlevel' => CONTEXT_MODULE,
                    'alternativehost' => '%' . $DB->sql_like_escape(strtolower($user->email)) . '%',
                ];
                $contextlist->add_from_sql($sql, $params);
            }
        }

        return $contextlist;
    }

    /**
     * Get the list of users who have data within a context.
     *
     * @param   userlist    $userlist   The userlist containing the list of users who have data in this context/plugin combination.
     */
    public static function get_users_in_context(userlist $userlist) {
        global $DB;

        $context = $userlist->get_context();

        if (!($context instanceof context_module)) {
            return;
        }

        $params = [
            'instanceid' => $context->instanceid,
            'modulename' => 'zoom',
        ];

        $sql = "SELECT zmp.userid
                  FROM {zoom_meeting_participants} zmp
                  JOIN {zoom_meeting_details} zmd ON zmd.id = zmp.detailsid
                  JOIN {zoom} z ON zmd.zoomid = z.id
                  JOIN {modules} m ON m.name = :modulename
                  JOIN {course_modules} cm ON z.id = cm.instance AND m.id = cm.module
                 WHERE cm.id = :instanceid";

        $userlist->add_from_sql('userid', $sql, $params);

        $sql = "SELECT zmrv.userid
                  FROM {zoom_meeting_recordings_view} zmrv
                  JOIN {zoom_meeting_recordings} zmr ON zmr.id = zmrv.recordingsid
                  JOIN {zoom} z ON zmr.zoomid = z.id
                  JOIN {modules} m ON m.name = :modulename
                  JOIN {course_modules} cm ON z.id = cm.instance AND m.id = cm.module
                 WHERE cm.id = :instanceid";

        $userlist->add_from_sql('userid', $sql, $params);

        $sql = "SELECT zbp.userid
                  FROM {zoom_breakout_participants} zbp
                  JOIN {zoom_meeting_breakout_rooms} zmbr ON zbp.breakoutroomid = zmbr.id
                  JOIN {zoom} z ON zmbr.zoomid = z.id
                  JOIN {modules} m ON m.name = :modulename
                  JOIN {course_modules} cm ON z.id = cm.instance AND m.id = cm.module
                 WHERE cm.id = :instanceid";

        $userlist->add_from_sql('userid', $sql, $params);

        $sql = "SELECT z.alternative_hosts
                  FROM {zoom} z
                  JOIN {modules} m ON m.name = :modulename
                  JOIN {course_modules} cm ON z.id = cm.instance AND m.id = cm.module
                 WHERE cm.id = :instanceid";
        $alternativehosts = $DB->get_field_sql($sql, $params);
        if (!empty($alternativehosts)) {
            $emails = self::get_alternative_host_emails($alternativehosts);
            if (!empty($emails)) {
                [$insql, $inparams] = $DB->get_in_or_equal($emails, SQL_PARAMS_NAMED);
                $users = $DB->get_records_select('user', "LOWER(email) $insql", $inparams, '', 'id');
                $userlist->add_users(array_keys($users));
            }
        }
    }

    /**
     * Export all user data for the specified user, in the specified contexts, using the supplied exporter instance.
     *
     * @param   approved_contextlist    $contextlist    The approved contexts to export information for.
     * @link http://tandl.churchward.ca/2018/06/implementing-moodles-privacy-api-in.html
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        if (empty($contextlist->count())) {
            return;
        }

        $user = $contextlist->get_user();

        [$contextsql, $contextparams] = $DB->get_in_or_equal($contextlist->get_contextids(), SQL_PARAMS_NAMED);

        $sql = "SELECT zmp.id,
                       zmd.topic,
                       zmp.name,
                       zmp.user_email,
                       zmp.join_time,
                       zmp.leave_time,
                       zmp.duration,
                       cm.id AS cmid
                  FROM {context} c
                  JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {zoom} z ON z.id = cm.instance
                  JOIN {zoom_meeting_details} zmd ON zmd.zoomid = z.id
                  JOIN {zoom_meeting_participants} zmp ON zmp.detailsid = zmd.id
                 WHERE c.id $contextsql
                       AND zmp.userid = :userid
              ORDER BY cm.id ASC
        ";

        $params = [
            'modname' => 'zoom',
            'contextlevel' => CONTEXT_MODULE,
            'userid' => $user->id,
        ] + $contextparams;

        $participantinstances = $DB->get_recordset_sql($sql, $params);
        foreach ($participantinstances as $participantinstance) {
            $context = context_module::instance($participantinstance->cmid);
            $contextdata = helper::get_context_data($context, $user);

            $instancedata = [
                'topic' => $participantinstance->topic,
                'participant_name' => $participantinstance->name,
                'user_email' => $participantinstance->user_email,
                'join_time' => transform::datetime($participantinstance->join_time),
                'leave_time' => transform::datetime($participantinstance->leave_time),
                'duration' => $participantinstance->duration,
            ];

            $contextdata = (object) array_merge((array) $contextdata, $instancedata);
            writer::with_context($context)->export_data([], $contextdata);
        }

        $participantinstances->close();

        $sql = "SELECT zmrv.id,
                       zmr.name,
                       zmrv.userid,
                       zmrv.viewed,
                       zmrv.timemodified,
                       cm.id AS cmid
                  FROM {context} c
                  JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {zoom} z ON z.id = cm.instance
                  JOIN {zoom_meeting_recordings} zmr ON zmr.zoomid = z.id
                  JOIN {zoom_meeting_recordings_view} zmrv ON zmrv.recordingsid = zmr.id
                 WHERE c.id $contextsql
                       AND zmrv.userid = :userid
              ORDER BY cm.id ASC
        ";

        $params = [
            'modname' => 'zoom',
            'contextlevel' => CONTEXT_MODULE,
            'userid' => $user->id,
        ] + $contextparams;

        $recordingviewinstances = $DB->get_recordset_sql($sql, $params);
        foreach ($recordingviewinstances as $recordingviewinstance) {
            $context = context_module::instance($recordingviewinstance->cmid);
            $contextdata = helper::get_context_data($context, $user);

            $instancedata = [
                'recording_name' => $recordingviewinstance->name,
                'userid' => $recordingviewinstance->userid,
                'viewed' => $recordingviewinstance->viewed,
                'timemodified' => transform::datetime($recordingviewinstance->timemodified),
            ];

            $contextdata = (object) array_merge((array) $contextdata, $instancedata);
            writer::with_context($context)->export_data([], $contextdata);
        }

        $recordingviewinstances->close();

        $sql = "SELECT zbp.userid,
                       zmbr.name AS breakoutroomname,
                       cm.id AS cmid
                  FROM {context} c
                  JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {zoom} z ON z.id = cm.instance
                  JOIN {zoom_meeting_breakout_rooms} zmbr ON zmbr.zoomid = z.id
                  JOIN {zoom_breakout_participants} zbp ON zbp.breakoutroomid = zmbr.id
                 WHERE c.id $contextsql
                       AND zbp.userid = :userid
              ORDER BY cm.id ASC
        ";

        $params = [
            'modname' => 'zoom',
            'contextlevel' => CONTEXT_MODULE,
            'userid' => $user->id,
        ] + $contextparams;

        $breakoutinstances = $DB->get_recordset_sql($sql, $params);
        $breakoutrooms = [];
        foreach ($breakoutinstances as $breakoutinstance) {
            $breakoutrooms[$breakoutinstance->cmid][] = $breakoutinstance->breakoutroomname;
        }
        $breakoutinstances->close();

        foreach ($breakoutrooms as $cmid => $roomnames) {
            $context = context_module::instance($cmid);
            $contextdata = helper::get_context_data($context, $user);
            $instancedata = [
                'breakout_rooms' => $roomnames,
            ];
            $contextdata = (object) array_merge((array) $contextdata, $instancedata);
            writer::with_context($context)->export_data([get_string('breakoutrooms', 'mod_zoom')], $contextdata);
        }

        // Alternative hosts.
        if (!empty($user->email)) {
            $sql = "SELECT z.id,
                           z.name,
                           z.alternative_hosts,
                           cm.id AS cmid
                      FROM {context} c
                      JOIN {course_modules} cm ON cm.id = c.instanceid AND c.contextlevel = :contextlevel
                      JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                      JOIN {zoom} z ON z.id = cm.instance
                     WHERE c.id $contextsql
                       AND " . $DB->sql_like('z.alternative_hosts', ':alternativehost', false);

            $params = [
                'modname' => 'zoom',
                'contextlevel' => CONTEXT_MODULE,
                'alternativehost' => '%' . $DB->sql_like_escape(strtolower($user->email)) . '%',
            ] + $contextparams;

            $alternativehostinstances = $DB->get_recordset_sql($sql, $params);
            foreach ($alternativehostinstances as $alternativehostinstance) {
                $hosts = self::get_alternative_host_emails($alternativehostinstance->alternative_hosts);
                if (!in_array(strtolower($user->email), $hosts, true)) {
                    continue;
                }

                $context = context_module::instance($alternativehostinstance->cmid);
                $contextdata = helper::get_context_data($context, $user);
                $instancedata = [
                    'activity_name' => $alternativehostinstance->name,
                    'alternative_host_email' => $user->email,
                ];
                $contextdata = (object) array_merge((array) $contextdata, $instancedata);
                writer::with_context($context)->export_data([get_string('alternative_hosts', 'mod_zoom')], $contextdata);
            }
            $alternativehostinstances->close();
        }
    }

    /**
     * Delete all personal data for all users in the specified context.
     *
     * @param context $context Context to delete data from.
     */
    public static function delete_data_for_all_users_in_context(context $context) {
        global $DB;

        if (!($context instanceof context_module)) {
            return;
        }

        // We delete each participant entry manually because deletes do not cascade.
        if ($cm = get_coursemodule_from_id('zoom', $context->instanceid)) {
            if ($zoom = $DB->get_record('zoom', ['id' => $cm->instance])) {
                if ((string) $zoom->alternative_hosts !== '') {
                    self::update_alternative_hosts_on_zoom($zoom, '');
                    $DB->set_field('zoom', 'alternative_hosts', '', ['id' => $cm->instance]);
                }
            }

            $meetingdetails = $DB->get_records('zoom_meeting_details', ['zoomid' => $cm->instance]);
            foreach ($meetingdetails as $meetingdetail) {
                $DB->delete_records('zoom_meeting_participants', ['detailsid' => $meetingdetail->id]);
            }

            $DB->delete_records('zoom_meeting_details', ['zoomid' => $cm->instance]);

            $meetingrecordings = $DB->get_records('zoom_meeting_recordings', ['zoomid' => $cm->instance]);
            foreach ($meetingrecordings as $recording) {
                $DB->delete_records('zoom_meeting_recordings_view', ['recordingsid' => $recording->id]);
            }

            $DB->delete_records('zoom_meeting_recordings', ['zoomid' => $cm->instance]);

            $breakoutrooms = $DB->get_records('zoom_meeting_breakout_rooms', ['zoomid' => $cm->instance]);
            foreach ($breakoutrooms as $room) {
                $DB->delete_records('zoom_breakout_participants', ['breakoutroomid' => $room->id]);
            }

            $DB->delete_records('zoom_meeting_breakout_rooms', ['zoomid' => $cm->instance]);
        }
    }

    /**
     * Delete all user data for the specified user, in the specified contexts.
     *
     * @param   approved_contextlist    $contextlist    The approved contexts and user information to delete information for.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;

        if (empty($contextlist->count())) {
            return;
        }

        $user = $contextlist->get_user();

        foreach ($contextlist->get_contexts() as $context) {
            if (!($context instanceof context_module)) {
                continue;
            }

            if ($cm = get_coursemodule_from_id('zoom', $context->instanceid)) {
                if ($zoom = $DB->get_record('zoom', ['id' => $cm->instance])) {
                    $originalalternativehosts = (string) $zoom->alternative_hosts;
                    $alternativehosts = self::remove_alternative_host_email($originalalternativehosts, $user->email);
                    if ($alternativehosts !== $originalalternativehosts) {
                        self::update_alternative_hosts_on_zoom($zoom, $alternativehosts);
                        $DB->set_field('zoom', 'alternative_hosts', $alternativehosts, ['id' => $cm->instance]);
                    }
                }

                $meetingdetails = $DB->get_records('zoom_meeting_details', ['zoomid' => $cm->instance]);
                foreach ($meetingdetails as $meetingdetail) {
                    $DB->delete_records('zoom_meeting_participants', ['detailsid' => $meetingdetail->id, 'userid' => $user->id]);
                }

                $meetingrecordings = $DB->get_records('zoom_meeting_recordings', ['zoomid' => $cm->instance]);
                foreach ($meetingrecordings as $recording) {
                    $DB->delete_records('zoom_meeting_recordings_view', ['recordingsid' => $recording->id, 'userid' => $user->id]);
                }

                $breakoutrooms = $DB->get_records('zoom_meeting_breakout_rooms', ['zoomid' => $cm->instance]);
                foreach ($breakoutrooms as $room) {
                    $DB->delete_records('zoom_breakout_participants', ['breakoutroomid' => $room->id, 'userid' => $user->id]);
                }
            }
        }
    }

    /**
     * Delete multiple users within a single context.
     *
     * @param   approved_userlist       $userlist The approved context and user information to delete information for.
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        $context = $userlist->get_context();

        if (!($context instanceof context_module)) {
            return;
        }

        // Prepare SQL to gather all completed IDs.
        $userids = $userlist->get_userids();
        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params = array_merge($inparams, ['contextid' => $context->id, 'modlevel' => CONTEXT_MODULE]);

        // Remove these users from the alternative hosts list.
        if ($cm = get_coursemodule_from_id('zoom', $context->instanceid)) {
            if ($zoom = $DB->get_record('zoom', ['id' => $cm->instance])) {
                $originalalternativehosts = (string) $zoom->alternative_hosts;
                $alternativehosts = $originalalternativehosts;
                $users = $DB->get_records_list('user', 'id', $userids, '', 'id, email');
                foreach ($users as $user) {
                    $alternativehosts = self::remove_alternative_host_email($alternativehosts, $user->email);
                }
                if ($alternativehosts !== $originalalternativehosts) {
                    self::update_alternative_hosts_on_zoom($zoom, $alternativehosts);
                    $DB->set_field('zoom', 'alternative_hosts', $alternativehosts, ['id' => $cm->instance]);
                }
            }
        }

        $sql = "SELECT zmd.id
                  FROM {zoom_meeting_details} zmd
                  JOIN {zoom} z ON zmd.zoomid = z.id
                  JOIN {modules} m ON m.name = 'zoom'
                  JOIN {course_modules} cm ON z.id = cm.instance AND m.id = cm.module
                  JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :modlevel
                 WHERE ctx.id = :contextid";

        $DB->delete_records_select('zoom_meeting_participants', "userid $insql AND detailsid IN ($sql)", $params);

        $sql = "SELECT zmr.id
                  FROM {zoom_meeting_recordings} zmr
                  JOIN {zoom} z ON zmr.zoomid = z.id
                  JOIN {modules} m ON m.name = 'zoom'
                  JOIN {course_modules} cm ON z.id = cm.instance AND m.id = cm.module
                  JOIN {context} ctx ON cm.id = ctx.instanceid AND ctx.contextlevel = :modlevel
                 WHERE ctx.id = :contextid";

        $DB->delete_records_select('zoom_meeting_recordings_view', "userid $insql AND recordingsid IN ($sql)", $params);

        $sql = "SELECT zmbr.id
                  FROM {zoom_meeting_breakout_rooms} zmbr
                  JOIN {zoom} z ON zmbr.zoomid = z.id
                  JOIN {modules} m ON m.name = 'zoom'
                  JOIN {course_modules} cm ON z.id = cm.instance AND m.id = cm.module
                  JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :modlevel
                 WHERE ctx.id = :contextid";

        $DB->delete_records_select('zoom_breakout_participants', "userid $insql AND breakoutroomid IN ($sql)", $params);
    }

    /**
     * Update the alternative hosts on Zoom when the local list changes.
     *
     * @param stdClass $zoom The Zoom activity record.
     * @param string $alternativehosts The new alternative hosts list.
     */
    private static function update_alternative_hosts_on_zoom(stdClass $zoom, string $alternativehosts): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/zoom/locallib.php');

        if (empty($zoom->meeting_id) || (int) $zoom->exists_on_zoom !== ZOOM_MEETING_EXISTS) {
            return;
        }

        // If this fails, the local erasure still proceeds. A later update_meetings
        // sync may restore the value from Zoom.
        try {
            zoom_webservice()->update_meeting_alternative_hosts($zoom, $alternativehosts);
        } catch (moodle_exception $e) {
            debugging('Unable to update alternative hosts on Zoom: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Remove an email address from a comma-separated alternative hosts list.
     *
     * @param string $alternativehosts The stored alternative hosts list.
     * @param string $email The email address to remove.
     * @return string The updated alternative hosts list.
     */
    private static function remove_alternative_host_email(string $alternativehosts, string $email): string {
        $email = strtolower(trim($email));
        $hosts = self::get_alternative_host_emails($alternativehosts);
        $hosts = array_filter($hosts, function ($host) use ($email) {
            return $host !== $email;
        });

        return implode(',', $hosts);
    }

    /**
     * Get the email addresses from a stored alternative hosts list.
     *
     * @param string $alternativehosts The stored alternative hosts list.
     * @return string[] The email addresses in the list.
     */
    private static function get_alternative_host_emails(string $alternativehosts): array {
        global $CFG;

        require_once($CFG->dirroot . '/mod/zoom/locallib.php');

        return zoom_get_alternative_host_array_from_string($alternativehosts);
    }
}
