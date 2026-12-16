<?php
// Path: _core/ServicePlanAccess.php
/**
 * Who may see the parts of a service plan that are not for the congregation.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 */

declare(strict_types=1);

namespace Portal\Core;

final class ServicePlanAccess
{
    /**
     * The internal notes on a plan's sections, and so the leader's printout.
     * The same people who see them on the edit page: there is no wider rule.
     */
    public static function maySeeNotes(): bool
    {
        return App::isAdmin() === true || App::can(Capabilities::SERVICE_PLANS_EDIT) === true;
    }

    /**
     * The confidence monitor and the operator's messages shown on it. It is
     * for whoever is leading, and a preacher or reader is often an ordinary
     * member, so somebody named as the presenter of one of the plan's
     * sections may watch it too. It carries no section notes.
     *
     * Sound, projection and stage volunteers need it and neither edit plans
     * nor present, so it also opens for Capabilities::SERVICE_CONFIDENCE
     * (#1221). That capability is asked HERE and nowhere else, and it must not
     * be added to maySeeNotes() or to any handler: it is for watching.
     */
    public static function mayWatchMonitor(\mysqli $db, int $planId, int $siteId): bool
    {
        if (self::maySeeNotes() === true || App::can(Capabilities::SERVICE_CONFIDENCE) === true) {
            return true;
        }
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }
        $stmt = $db->prepare(
            'SELECT 1 FROM `tblServicePlanItem` `i` JOIN `tblServicePlan` `p` ON `p`.`planID` = `i`.`planID` '
            . 'WHERE `i`.`planID` = ? AND `p`.`siteID` = ? AND `i`.`presenterID` = ? LIMIT 1'
        );
        $stmt->bind_param('iii', $planId, $siteId, $userId);
        $stmt->execute();
        $leading = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();

        return $leading;
    }
}
