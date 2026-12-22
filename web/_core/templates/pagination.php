<?php
/**
 * -----------------------------------------------------------------------------
 * 📄 Page list ("Previous 1 2 3 … 9 10 Next") that KEEPS the page's other filters
 * -----------------------------------------------------------------------------
 * Path: web/_core/templates/pagination.php
 *
 * The ONE page list for the list pages that used to stop silently after a fixed
 * number of rows (#1263 M14). Before it, each page's links were a bare `?page=N`,
 * so moving to page 2 of a filtered or searched list dropped the filter and
 * showed page 2 of the WHOLE list. Every link here is built from the request's
 * own query string with only the page number replaced.
 *
 * HOW A PAGE USES IT: it counts its rows with the same WHERE it lists with, works
 * out `$totalPages`, fetches with `LIMIT ? OFFSET ?`, then sets
 *
 *   $paginationPage       int     the page being shown (1 or more)
 *   $paginationTotalPages int     how many pages there are
 *   $paginationLabel      string  the screen-reader name of the list ("Tasks")
 *   $paginationParam      string  OPTIONAL, the query name; default "page". A page
 *                                 with two lists gives each its own.
 *   $paginationFragment   string  OPTIONAL, "#something" to land back on the list.
 *
 * and requires this file. Nothing is printed for a single page.
 *
 * WHAT IT KEEPS: strings and lists of strings from `$_GET`. Anything else is
 * dropped, and so is the page's own name. Values are written by
 * `http_build_query()`, so a filter containing `&` or `"` cannot break a link or
 * add a second parameter; the whole address is then escaped for the attribute.
 *
 * ONE "…" per run of hidden pages (#852): the old per-page loops printed one at
 * a fixed position, and two sat side by side near either end of a long list.
 * `$inGap` is true while the last thing printed was a "…".
 * tools/audit-checks/check_pagination_one_ellipsis.py reads THIS file.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd
 * @copyright All Rights Reserved
 */

declare(strict_types=1);

$pgPage  = max(1, (int) ($paginationPage ?? 1));
$pgTotal = max(1, (int) ($paginationTotalPages ?? 1));
$pgParam = (string) ($paginationParam ?? 'page');
$pgFrag  = (string) ($paginationFragment ?? '');
$pgLabel = (string) ($paginationLabel ?? 'List');

if ($pgTotal > 1) {
    // 🔗 The request's own filters, minus this list's page number.
    $pgKeep = [];
    foreach ($_GET as $pgName => $pgValue) {
        if ((string) $pgName === $pgParam) {
            continue;
        }
        if (is_string($pgValue) === true) {
            $pgKeep[(string) $pgName] = $pgValue;
        } elseif (is_array($pgValue) === true) {
            $pgList = [];
            foreach ($pgValue as $pgItem) {
                if (is_string($pgItem) === true) {
                    $pgList[] = $pgItem;
                }
            }
            if ($pgList !== []) {
                $pgKeep[(string) $pgName] = $pgList;
            }
        }
    }
    $pgLink = static function (int $to) use ($pgKeep, $pgParam, $pgFrag): string {
        $query = $pgKeep;
        $query[$pgParam] = (string) $to;

        return htmlspecialchars('?' . http_build_query($query) . $pgFrag, ENT_QUOTES, 'UTF-8');
    };
    ?>
    <!-- 📊 Pagination -->
    <nav aria-label="<?php echo htmlspecialchars($pgLabel . ' pages', ENT_QUOTES, 'UTF-8'); ?>">
        <ul class="pagination justify-content-center flex-wrap">
            <li class="page-item <?php echo ($pgPage <= 1 ? 'disabled' : ''); ?>">
                <a class="page-link" href="<?php echo $pgLink(max(1, $pgPage - 1)); ?>">Previous</a>
            </li>
            <?php $inGap = false; ?>
            <?php for ($p = 1; $p <= $pgTotal; $p++): ?>
                <?php if ($p <= 3 || $p >= $pgTotal - 2 || abs($p - $pgPage) <= 1): $inGap = false; ?>
                    <li class="page-item <?php echo ($p === $pgPage ? 'active' : ''); ?>">
                        <a class="page-link" href="<?php echo $pgLink($p); ?>"<?php echo ($p === $pgPage ? ' aria-current="page"' : ''); ?>><?php echo $p; ?></a>
                    </li>
                <?php elseif ($inGap === false): $inGap = true; ?>
                    <li class="page-item disabled"><span class="page-link">&hellip;</span></li>
                <?php endif; ?>
            <?php endfor; ?>
            <li class="page-item <?php echo ($pgPage >= $pgTotal ? 'disabled' : ''); ?>">
                <a class="page-link" href="<?php echo $pgLink(min($pgTotal, $pgPage + 1)); ?>">Next</a>
            </li>
        </ul>
    </nav>
    <?php
}
unset($paginationParam, $paginationFragment);
