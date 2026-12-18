<?php
// Path: _apps/admin/_history-tabs.php
/**
 * -----------------------------------------------------------------------------
 * The two tabs of the History page (#1238)
 * -----------------------------------------------------------------------------
 * "History" is one page to the reader and two addresses underneath:
 * `admin/activity` (who did what) and `admin/audit` (changes made). Each page
 * keeps its own administrator check and its own organisation scoping; this file
 * draws the heading's tabs and nothing else. It reads no data.
 *
 * The page that requires it sets `$historyTab` to 'activity' or 'changes'.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\Site;

$historyTabs = [
    'activity' => ['path' => 'admin/activity', 'label' => 'Who did what',  'icon' => 'fa-solid fa-person-walking'],
    'changes'  => ['path' => 'admin/audit',    'label' => 'Changes made', 'icon' => 'fa-solid fa-pen-to-square'],
];
?>
<ul class="nav nav-tabs mb-4" data-history-tabs>
    <?php foreach ($historyTabs as $historyKey => $historyItem): ?>
        <?php $historyIsHere = $historyKey === ($historyTab ?? ''); ?>
        <li class="nav-item">
            <a class="nav-link<?php echo $historyIsHere === true ? ' active' : ''; ?>"<?php echo $historyIsHere === true ? ' aria-current="page"' : ''; ?>
               href="<?php echo htmlspecialchars(Site::url($historyItem['path']), ENT_QUOTES, 'UTF-8'); ?>">
                <i class="<?php echo $historyItem['icon']; ?> me-1" aria-hidden="true"></i><?php echo htmlspecialchars($historyItem['label'], ENT_QUOTES, 'UTF-8'); ?>
            </a>
        </li>
    <?php endforeach; ?>
</ul>
