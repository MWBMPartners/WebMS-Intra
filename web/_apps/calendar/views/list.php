<?php
// Path: public_html/calendar/views/list.php
/**
 * -----------------------------------------------------------------------------
 * Calendar — List View Partial 📋
 * -----------------------------------------------------------------------------
 * Card-grid presentation of upcoming (or past) events with optional category /
 * type filtering. Rendered as a partial under the new calendar view router
 * (index.php) which provides:
 *   $events, $totalRows, $totalPages, $page,
 *   $filterCategory, $filterType, $showPast
 *
 * @package   Portal\Calendar
 * @license   All Rights Reserved
 * @version   0.11.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

?>
<?php if (count($events) === 0): ?>
    <div class="alert alert-info">
        <i class="fa-solid fa-circle-info me-1"></i>
        <?php echo $showPast === true ? 'No events found matching your filters.' : 'No upcoming events. Check back soon!'; ?>
    </div>
<?php else: ?>
    <div class="row g-4">
        <?php foreach ($events as $event): ?>
            <?php
            // 🕰️ #777 part two. `startDateTime` is a reading on the EVENT's
            //    own clock (`tblEvents.timezone`). This used to be
            //    `new DateTime()` of it compared with `new DateTime()` --
            //    both on PHP's default zone, the organisation's -- so an
            //    event kept on another clock was greyed out as past (or not)
            //    hours early or late, and on the morning the clocks go forward
            //    a start inside the missing hour was printed an hour late.
            //    Now: the reading is printed as it is, and "today" and "past"
            //    ask what the EVENT's clock reads now, comparing readings as
            //    text (`Y-m-d H:i:s` sorts in time order).
            $startText = (string) $event['startDateTime'];
            $startDt   = \Portal\Core\I18n::wallClockReading($startText);
            $eventNow  = \Portal\Core\I18n::wallClockNow(\Portal\Core\Site::zoneFor((string) ($event['timezone'] ?? '')));
            $isToday   = substr($startText, 0, 10) === substr($eventNow, 0, 10);
            $isPast    = strcmp($startText, $eventNow) < 0;
            ?>
            <?php
            // 🔢 Both Featured checks on this card used to be `$event['isFeatured'] === '1'`.
            //    calendar/index.php reads the events through a prepared statement, which
            //    returns this flag as the whole number 1, never the text '1', so featured
            //    events were never highlighted. Accepts exactly 1 or '1' (a cast would
            //    also accept true, '01' and 1.5).
            $eventIsFeatured = ($event['isFeatured'] === 1 || $event['isFeatured'] === '1');
            ?>
            <div class="col-12 col-md-6 col-lg-4">
                <div class="card h-100 <?php echo $eventIsFeatured === true ? 'border-warning' : ''; ?> <?php echo $isPast === true ? 'opacity-75' : ''; ?>">
                    <?php if ($event['heroImage'] !== null && $event['heroImage'] !== ''): ?>
                        <img src="/assets/uploads/calendar/<?php echo htmlspecialchars($event['heroImage'], ENT_QUOTES, 'UTF-8'); ?>"
                             class="card-img-top" alt="" style="height:180px;object-fit:cover;">
                    <?php endif; ?>
                    <div class="card-body">
                        <?php if ($eventIsFeatured === true): ?>
                            <span class="badge bg-warning text-dark mb-2"><i class="fa-solid fa-star me-1"></i>Featured</span>
                        <?php endif; ?>

                        <?php $statusWord = $eventStatusWord($event); ?>
                        <?php if ($statusWord !== ''): ?>
                            <span class="badge <?php echo $statusWord === 'Cancelled' ? 'bg-danger' : 'bg-warning text-dark'; ?> mb-2"><?php echo htmlspecialchars($statusWord, ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php endif; ?>
                        <h5 class="card-title">
                            <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('calendar/event'), ENT_QUOTES, 'UTF-8'); ?>?slug=<?php echo htmlspecialchars($event['eventSlug'], ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none">
                                <?php if ($statusWord !== ''): ?><s><?php echo htmlspecialchars($event['eventName'], ENT_QUOTES, 'UTF-8'); ?></s><?php else: ?><?php echo htmlspecialchars($event['eventName'], ENT_QUOTES, 'UTF-8'); ?><?php endif; ?>
                            </a>
                        </h5>

                        <p class="card-text mb-1">
                            <i class="fa-regular fa-calendar me-1 text-primary"></i>
                            <?php /* The whole span: a weekend away used to show its first day only. */ ?>
                            <strong><?php echo htmlspecialchars(\Portal\Core\I18n::eventSpanWords($startText, $event['endDateTime'] !== null ? (string) $event['endDateTime'] : null, (int) $event['isAllDay'] === 1), ENT_QUOTES, 'UTF-8'); ?></strong>
                            <?php if ($isToday === true): ?>
                                <span class="badge bg-success ms-1">Today</span>
                            <?php endif; ?>
                        </p>

                        <?php if ($event['locationName'] !== null && $event['locationName'] !== ''): ?>
                            <p class="card-text mb-1 small text-muted">
                                <i class="fa-solid fa-location-dot me-1"></i>
                                <?php echo htmlspecialchars($event['locationName'], ENT_QUOTES, 'UTF-8'); ?>
                            </p>
                        <?php endif; ?>

                        <div class="mt-2">
                            <?php if ($event['categoryName'] !== null): ?>
                                <span class="badge bg-primary me-1"><?php echo htmlspecialchars($event['categoryName'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                            <?php if ($event['typeName'] !== null): ?>
                                <span class="badge bg-secondary me-1"><?php echo htmlspecialchars($event['typeName'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                            <?php if ($event['seriesName'] !== null): ?>
                                <span class="badge bg-info me-1"><?php echo htmlspecialchars($event['seriesName'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- 📖 Pagination -->
    <?php if (($totalPages ?? 1) > 1): ?>
        <nav aria-label="Calendar pagination" class="mt-4">
            <ul class="pagination justify-content-center">
                <?php
                $baseUrl = \Portal\Core\Site::url('calendar') . '?' . http_build_query(array_filter([
                    'view'     => 'list',
                    'category' => $filterCategory,
                    'type'     => $filterType,
                    'past'     => $showPast ? '1' : '',
                ]));
                $sep = '&';
                ?>
                <li class="page-item <?php echo ($page <= 1) ? 'disabled' : ''; ?>">
                    <a class="page-link" href="<?php echo htmlspecialchars($baseUrl . $sep . 'page=' . ($page - 1), ENT_QUOTES, 'UTF-8'); ?>">&laquo;</a>
                </li>
                <?php
                // ONE "…" per run of hidden pages (#852): this printed one at a fixed
                // position (4 and N-3), and the two sat side by side when every page
                // between them was hidden too (near either end of a long list),
                // giving « 1 2 3 … … 6 7 8 ». tools/audit-checks/check_pagination_one_ellipsis.py
                // fails if that shape comes back.
                $inGap = false;
                ?>
                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                    <?php if ($i <= 3 || $i >= $totalPages - 2 || abs($i - $page) <= 1): $inGap = false; ?>
                        <li class="page-item <?php echo ($i === $page) ? 'active' : ''; ?>">
                            <a class="page-link" href="<?php echo htmlspecialchars($baseUrl . $sep . 'page=' . $i, ENT_QUOTES, 'UTF-8'); ?>"><?php echo $i; ?></a>
                        </li>
                    <?php elseif ($inGap === false): $inGap = true; ?>
                        <li class="page-item disabled"><span class="page-link">&hellip;</span></li>
                    <?php endif; ?>
                <?php endfor; ?>
                <li class="page-item <?php echo ($page >= $totalPages) ? 'disabled' : ''; ?>">
                    <a class="page-link" href="<?php echo htmlspecialchars($baseUrl . $sep . 'page=' . ($page + 1), ENT_QUOTES, 'UTF-8'); ?>">&raquo;</a>
                </li>
            </ul>
        </nav>
    <?php endif; ?>
<?php endif; ?>
