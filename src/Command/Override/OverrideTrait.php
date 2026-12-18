<?php
/**
 * moosh2 — Moodle Shell
 *
 * @copyright  2012 onwards Tomasz Muras
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace Moosh2\Command\Override;

use Moosh2\Command\TimeParserTrait;

/**
 * Shared helpers for the override:* commands.
 *
 * An "activity" is an object with the properties: cm, record (a row of the assign or quiz table),
 * context and fields, which maps names used by moosh to names of the database fields.
 */
trait OverrideTrait
{
    use TimeParserTrait;

    private const FIELDS = [
        'assign' => [
            'open' => 'allowsubmissionsfromdate',
            'due' => 'duedate',
            'close' => 'cutoffdate',
            'timelimit' => 'timelimit',
        ],
        'quiz' => [
            'open' => 'timeopen',
            'due' => 'duedate',
            'close' => 'timeclose',
            'timelimit' => 'timelimit',
            'attempts' => 'attempts',
            'password' => 'password',
        ],
    ];

    /**
     * @throws \RuntimeException When it is not an assignment or a quiz.
     */
    private function loadActivity(string $cmid): \stdClass
    {
        global $CFG, $DB;

        $cm = ctype_digit($cmid) ? get_coursemodule_from_id('', (int) $cmid) : false;
        if (!$cm) {
            throw new \RuntimeException("Activity with course module ID '$cmid' not found.");
        }
        if (!isset(self::FIELDS[$cm->modname])) {
            throw new \RuntimeException("Activity $cmid is of type {$cm->modname}, only assign and quiz have overrides.");
        }

        require_once $CFG->dirroot . "/mod/{$cm->modname}/lib.php";
        require_once $CFG->dirroot . "/mod/{$cm->modname}/locallib.php";
        require_once $CFG->dirroot . '/group/lib.php';

        $record = $DB->get_record($cm->modname, ['id' => $cm->instance], '*', MUST_EXIST);
        $record->cmid = $cm->id;

        return (object) [
            'cm' => $cm,
            'record' => $record,
            'context' => \context_module::instance($cm->id),
            // A quiz has the due date since Moodle 5.3.
            'fields' => array_filter(
                self::FIELDS[$cm->modname],
                fn(string $field): bool => property_exists($record, $field),
            ),
        ];
    }

    /**
     * @return array<int, \stdClass> Override records, keyed by ID.
     */
    private function getOverrides(\stdClass $activity): array
    {
        global $DB;

        $key = $activity->cm->modname === 'quiz' ? 'quiz' : 'assignid';

        return $DB->get_records("{$activity->cm->modname}_overrides", [$key => $activity->record->id], 'id');
    }

    /**
     * Find a user or a group that can have an override in the activity.
     *
     * @return array{userid?: int, groupid?: int}
     * @throws \RuntimeException
     */
    private function resolveTarget(\stdClass $activity, ?string $username, ?string $userid, ?string $groupid): array
    {
        if (count(array_filter([$username, $userid, $groupid], fn(?string $value): bool => $value !== null)) !== 1) {
            throw new \RuntimeException('Exactly one of username, userid or groupid is required.');
        }

        if ($groupid !== null) {
            $group = ctype_digit($groupid) ? groups_get_group((int) $groupid) : false;
            if (!$group || (int) $group->courseid !== (int) $activity->cm->course) {
                throw new \RuntimeException("Group with ID '$groupid' not found in the course of the activity.");
            }
            return ['groupid' => (int) $group->id];
        }

        $user = $this->lookupUser($username, $userid);
        if (!is_enrolled($activity->context, $user)) {
            throw new \RuntimeException("User '{$user->username}' is not enrolled in the course of the activity.");
        }

        return ['userid' => (int) $user->id];
    }

    /**
     * Prepare a complete override out of the given settings and the existing override, if there is any.
     *
     * @param array{userid?: int, groupid?: int} $target
     * @param array<string, ?string> $settings Keyed by: open, due, close, extend, timelimit, attempts, password, reason.
     * @return array<string, mixed> Data for saveOverride().
     * @throws \RuntimeException When the settings are invalid.
     */
    private function prepareOverride(\stdClass $activity, array $target, array $settings): array
    {
        $settings = array_filter($settings, fn(?string $value): bool => $value !== null);
        $modname = $activity->cm->modname;
        $changes = [];

        foreach ($settings as $name => $value) {
            if ($name === 'extend' || $name === 'reason') {
                continue;
            }
            $field = $activity->fields[$name]
                ?? throw new \RuntimeException("The setting '$name' is not supported for $modname in this Moodle version.");
            if (in_array($name, ['open', 'due', 'close'], true)) {
                $changes[$field] = $this->parseTime($value, $name);
            } else if ($name === 'password') {
                $changes[$field] = $value;
            } else if (ctype_digit($value)) {
                $changes[$field] = (int) $value;
            } else {
                throw new \RuntimeException("Invalid $name '$value', it has to be a non-negative number.");
            }
        }

        if (isset($settings['extend'])) {
            if (isset($settings['due']) || isset($settings['close'])) {
                throw new \RuntimeException('Use either extend, or due and close.');
            }
            foreach (['due', 'close'] as $name) {
                $field = $activity->fields[$name] ?? null;
                $date = $field ? (int) $activity->record->$field : 0;
                if ($date === 0) {
                    continue;
                }
                $extended = strtotime($settings['extend'], $date);
                if ($extended === false || $extended <= $date) {
                    throw new \RuntimeException("Invalid interval '{$settings['extend']}', use for example \"+3 days\".");
                }
                $changes[$field] = $extended;
            }
            if ($changes === []) {
                throw new \RuntimeException('The activity has no due or closing date that could be extended.');
            }
        }

        // Moodle clears the settings that are missing in an update.
        $existing = null;
        foreach ($this->getOverrides($activity) as $override) {
            if (($target['userid'] ?? null) == $override->userid && ($target['groupid'] ?? null) == $override->groupid) {
                $existing = $override;
            }
        }
        $data = $target;
        foreach ($activity->fields as $field) {
            $value = array_key_exists($field, $changes) ? $changes[$field] : ($existing->$field ?? null);
            $data[$field] = is_numeric($value) && $field !== 'password' ? (int) $value : $value;
        }
        if ($existing) {
            $data['id'] = (int) $existing->id;
        }
        if (isset($settings['reason'])) {
            $data['reason'] = $settings['reason'];
            $data['reasonformat'] = FORMAT_PLAIN;
        } else if ($existing && isset($existing->reason)) {
            $data['reason'] = $existing->reason;
            $data['reasonformat'] = $existing->reasonformat;
        }

        $this->validateOverride($activity, $data);

        return $data;
    }

    /**
     * Check the settings as they will be in effect, like the Moodle form does.
     */
    private function validateOverride(\stdClass $activity, array $data): void
    {
        $effective = [];
        $differs = false;
        foreach ($activity->fields as $name => $field) {
            $effective[$name] = $data[$field] ?? $activity->record->$field;
            $differs = $differs || $effective[$name] != $activity->record->$field;
        }
        if (!$differs) {
            throw new \RuntimeException('The override would not change anything, its settings are the same as in the activity.');
        }

        $open = (int) $effective['open'];
        $due = (int) ($effective['due'] ?? 0);
        $close = (int) $effective['close'];
        if ($open && $due && $due <= $open) {
            throw new \RuntimeException('The due date (' . $this->formatTime($due) . ') has to be after the opening date (' . $this->formatTime($open) . ').');
        }
        if ($open && $close && $close <= $open) {
            throw new \RuntimeException('The closing date (' . $this->formatTime($close) . ') has to be after the opening date (' . $this->formatTime($open) . ').');
        }
        if ($due && $close && $close < $due) {
            throw new \RuntimeException('The closing date (' . $this->formatTime($close) . ') can not be before the due date (' . $this->formatTime($due) . ').');
        }

        $manager = $this->getOverrideManager($activity);
        $errors = $manager ? $manager->validate_data($data + ($activity->cm->modname === 'quiz' ? ['quiz' => $activity->record->id] : [])) : [];
        if ($errors !== []) {
            throw new \RuntimeException(implode(' ', array_map(strval(...), $errors)));
        }
    }

    /**
     * @param array<string, mixed> $data Returned by prepareOverride().
     * @return int Override ID.
     */
    private function saveOverride(\stdClass $activity, array $data): int
    {
        $manager = $this->getOverrideManager($activity);
        if (!$manager) {
            return $this->saveAssignOverride($activity, $data);
        }
        if ($activity->cm->modname === 'quiz') {
            return $manager->save_override($data);
        }

        return $manager->save_overrides([$data])[0];
    }

    /**
     * @param int[] $ids
     */
    private function deleteOverrides(\stdClass $activity, array $ids): void
    {
        $manager = $this->getOverrideManager($activity);
        if ($manager) {
            $manager->delete_overrides_by_id($ids);
            return;
        }

        $assign = new \assign($activity->context, null, null);
        foreach ($ids as $id) {
            $assign->delete_override($id);
        }
        reorder_group_overrides($activity->record->id);
    }

    /**
     * @return object|null Null for an assignment in Moodle 5.2, which does not have the manager.
     */
    private function getOverrideManager(\stdClass $activity): ?object
    {
        if ($activity->cm->modname === 'quiz') {
            return new \mod_quiz\local\override_manager($activity->record, $activity->context);
        }
        if (class_exists(\mod_assign\override_manager::class)) {
            return new \mod_assign\override_manager($activity->record, $activity->context);
        }

        return null;
    }

    /**
     * Save an assignment override in Moodle 5.2, the same way as mod/assign/overrideedit.php does.
     */
    private function saveAssignOverride(\stdClass $activity, array $data): int
    {
        global $DB;

        $assignId = (int) $activity->record->id;
        $record = (object) ($data + ['userid' => null, 'groupid' => null]);
        $record->assignid = $assignId;
        foreach ($activity->fields as $field) {
            if ($record->$field !== null && $record->$field == $activity->record->$field) {
                $record->$field = null;
            }
        }

        $isNew = empty($record->id);
        if ($isNew) {
            if ($record->groupid) {
                $record->sortorder = 1 + $DB->count_records_select('assign_overrides', 'assignid = ? AND groupid IS NOT NULL', [$assignId]);
            }
            $record->id = $DB->insert_record('assign_overrides', $record);
            if ($record->groupid) {
                reorder_group_overrides($assignId);
            }
        } else {
            $DB->update_record('assign_overrides', $record);
        }
        $record = $DB->get_record('assign_overrides', ['id' => $record->id], '*', MUST_EXIST);

        \cache::make('mod_assign', 'overrides')->delete(
            $record->groupid ? "{$assignId}_g_{$record->groupid}" : "{$assignId}_u_{$record->userid}",
        );

        $params = ['context' => $activity->context, 'objectid' => $record->id, 'other' => ['assignid' => $assignId]];
        if ($record->groupid) {
            $params['other']['groupid'] = $record->groupid;
        } else {
            $params['relateduserid'] = $record->userid;
        }
        $class = '\\mod_assign\\event\\' . ($record->groupid ? 'group' : 'user') . '_override_' . ($isNew ? 'created' : 'updated');
        $class::create($params)->trigger();

        assign_update_events(new \assign($activity->context, null, null), $record);

        return (int) $record->id;
    }

    /**
     * Describe settings of an override. Settings inherited from the activity are skipped.
     */
    private function describeOverride(\stdClass $activity, array $data): string
    {
        $result = [];
        foreach ($activity->fields as $name => $field) {
            if (!isset($data[$field]) || $data[$field] == $activity->record->$field) {
                continue;
            }
            $result[] = "$name=" . $this->formatSetting($name, $data[$field]);
        }

        return implode(', ', $result);
    }

    private function formatSetting(string $name, int|string|null $value): string
    {
        return match (true) {
            $value === null => '',
            $name === 'password' => '********',
            in_array($name, ['open', 'due', 'close'], true) => $this->formatTime($value, 'none'),
            default => (string) $value,
        };
    }
}
