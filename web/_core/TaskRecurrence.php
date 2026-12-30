<?php
// Path: _core/TaskRecurrence.php
/**
 * -----------------------------------------------------------------------------
 * Tasks — completing one, and making the next of a repeating one (#1061, D-307)
 * -----------------------------------------------------------------------------
 * The ONE place a task is completed. The page (`tasks/complete.php`) and the
 * API (`tasks/api/complete.php`) both come here, so they cannot disagree.
 *
 * WHAT WAS WRONG BEFORE
 *   - Neither took a lock or asked the status again, so pressing Complete
 *     twice (or two people pressing it) made TWO next tasks.
 *   - The API also completed DELETED tasks.
 *   - A monthly task due on 31 January moved to 3 March, then to the 3rd for
 *     ever (#1061).
 *
 * THE DATE RULE (D-307). A monthly or yearly series remembers its day of the
 * month (`tblTasks.recurrenceDay`; empty means "the due date's own day"), lands
 * on it or on the month's last day when the month is shorter, and hands the
 * same number to the next task: 31 January, 28 February, 31 March. Due dates
 * and reminders are readings on a calendar, never moments, so nothing here
 * goes through the organisation's clock.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1061
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class TaskRecurrence
{
    public const DONE      = 'done';
    public const NOT_FOUND = 'not_found';
    public const FORBIDDEN = 'forbidden';
    public const ALREADY   = 'already';
    public const ERROR     = 'error';

    /** The unit each repeat type moves by. */
    private const UNITS = ['daily' => 'days', 'weekly' => 'weeks', 'monthly' => 'months', 'yearly' => 'years'];

    /**
     * ✅ Complete a task and, if it repeats, make the next one.
     *
     * The task row is read `FOR UPDATE` inside a transaction, so a second
     * request for the same task waits, then finds it completed and makes
     * nothing. (A lock only counts after `begin_transaction()`.)
     *
     * @param int      $mustBeAssignee Null to skip the check (an administrator,
     *                                 or an API key); otherwise the person who
     *                                 must be the task's assignee.
     * @param int|null $actorId        Who is completing it. Null for an API
     *                                 key: the next task then keeps the old
     *                                 task's creator.
     *
     * @return array{result: string, title: string, nextTaskID: int|null, tooFarAhead: bool}
     */
    public static function complete(\mysqli $db, int $taskId, int $siteId, ?int $mustBeAssignee, ?int $actorId): array
    {
        $answer = ['result' => self::ERROR, 'title' => '', 'nextTaskID' => null, 'tooFarAhead' => false];
        $nextDue = null;

        try {
            $db->begin_transaction();
            $stmt = $db->prepare(
                'SELECT * FROM `tblTasks` WHERE `taskID` = ? AND `siteID` = ? AND `isDeleted` = 0 FOR UPDATE'
            );
            $stmt->bind_param('ii', $taskId, $siteId);
            $stmt->execute();
            $task = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            $refusal = null;
            if ($task === null) {
                $refusal = self::NOT_FOUND;
            } elseif ($mustBeAssignee !== null && (int) $task['assignedToID'] !== $mustBeAssignee) {
                $refusal = self::FORBIDDEN;
            } elseif ((string) $task['status'] === 'completed') {
                $refusal = self::ALREADY;
            }
            if ($refusal !== null) {
                $db->rollback();
                $answer['result'] = $refusal;

                return $answer;
            }
            $answer['title'] = (string) $task['title'];

            $stmt = $db->prepare(
                'UPDATE `tblTasks` SET `status` = \'completed\', `completedAt` = NOW() WHERE `taskID` = ? AND `siteID` = ?'
            );
            $stmt->bind_param('ii', $taskId, $siteId);
            $stmt->execute();
            $stmt->close();

            $next = self::nextOccurrence($task);
            $answer['tooFarAhead'] = $next['tooFarAhead'];
            if ($next['make'] === true) {
                $nextDue    = $next['dueDate'];
                $createdBy  = $actorId ?? ($task['createdByID'] !== null ? (int) $task['createdByID'] : null);
                $assignee   = $task['assignedToID'] !== null ? (int) $task['assignedToID'] : null;
                $interval   = max(1, (int) $task['recurrenceInterval']);
                $title      = (string) $task['title'];
                $desc       = $task['description'];
                $priority   = (string) $task['priority'];
                $type       = (string) $task['recurrenceType'];
                $endDate    = $task['recurrenceEndDate'];
                $reminder   = $next['reminderDate'];
                $day        = $next['recurrenceDay'];
                $stmt = $db->prepare(
                    'INSERT INTO `tblTasks` (`siteID`, `title`, `description`, `assignedToID`, `createdByID`, `priority`, '
                    . '`dueDate`, `isRecurring`, `recurrenceType`, `recurrenceInterval`, `recurrenceEndDate`, '
                    . '`recurrenceDay`, `parentTaskID`, `reminderDate`) '
                    . 'VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->bind_param(
                    'issiisssisiis',
                    $siteId, $title, $desc, $assignee, $createdBy, $priority,
                    $nextDue, $type, $interval, $endDate, $day, $taskId, $reminder
                );
                $stmt->execute();
                $answer['nextTaskID'] = (int) $stmt->insert_id;
                $stmt->close();
            }
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
                // The connection is gone; the server drops the transaction.
            }
            // A fault's own words can quote the task's text, so only its number.
            Logger::errorPlatform('MySQL', 'Error', 'TASK_COMPLETE', 'A task could not be completed (database error ' . (int) $e->getCode() . ')', '');
            $answer['nextTaskID'] = null;

            return $answer;
        }

        $answer['result'] = self::DONE;
        if ($answer['nextTaskID'] !== null) {
            Logger::activity(
                'TaskRecurrenceSpawned',
                'Spawned next occurrence #' . $answer['nextTaskID'] . ' of task #' . $taskId
                    . ($nextDue !== null ? ' due ' . $nextDue : ''),
                $actorId
            );
        }

        return $answer;
    }

    /**
     * 📅 The day of the month to remember for a date (`Y-m-d`), or null when it
     *    is not a real date. Used when a due date is typed or changed.
     */
    public static function dayOfMonth(?string $date): ?int
    {
        $reading = $date === null ? null : I18n::wallClockReading($date . ' 00:00:00');

        return $reading === null ? null : (int) $reading->format('j');
    }

    /**
     * 🔄 What the next task holds, worked out from the completed one.
     *
     * A series with a due date moves the due date, and the reminder keeps the
     * same number of calendar days before it, at the same time on the clock. A
     * series with a reminder and no due date moves the reminder itself by the
     * same rule. A task with neither makes nothing.
     *
     * @param array<string, mixed> $task The locked row.
     *
     * @return array{make: bool, tooFarAhead: bool, dueDate: string|null, reminderDate: string|null, recurrenceDay: int|null}
     */
    public static function nextOccurrence(array $task): array
    {
        $none = ['make' => false, 'tooFarAhead' => false, 'dueDate' => null, 'reminderDate' => null, 'recurrenceDay' => null];
        $unit = self::UNITS[(string) ($task['recurrenceType'] ?? '')] ?? null;
        $due  = $task['dueDate'] !== null ? (string) $task['dueDate'] : null;
        $reminder = $task['reminderDate'] !== null ? (string) $task['reminderDate'] : null;
        $anchor = $due !== null ? $due . ' 00:00:00' : $reminder;
        if ((int) $task['isRecurring'] !== 1 || $unit === null || $anchor === null) {
            return $none;
        }
        $interval = max(1, (int) $task['recurrenceInterval']);
        $reading  = I18n::wallClockReading($anchor);
        if ($reading === null) {
            return $none;
        }
        // Only months and years have a day of the month to remember.
        $day = null;
        if ($unit === 'months' || $unit === 'years') {
            $day = (int) ($task['recurrenceDay'] ?? 0);
            $day = $day >= 1 && $day <= 31 ? $day : (int) $reading->format('j');
        }

        $moved = I18n::wallClockMovedOn($anchor, $unit, $interval, $day);
        if ($moved === null) {
            return ['tooFarAhead' => true] + $none;
        }
        $movedDate = substr($moved, 0, 10);
        $end = $task['recurrenceEndDate'] !== null ? (string) $task['recurrenceEndDate'] : null;
        if ($end !== null && $movedDate > $end) {
            return $none;
        }

        if ($due === null) {
            return ['make' => true, 'tooFarAhead' => false, 'dueDate' => null, 'reminderDate' => $moved, 'recurrenceDay' => $day];
        }

        $nextReminder = I18n::wallClockSameDaysFrom($reminder, $due, $movedDate);

        return ['make' => true, 'tooFarAhead' => false, 'dueDate' => $movedDate, 'reminderDate' => $nextReminder, 'recurrenceDay' => $day];
    }
}
