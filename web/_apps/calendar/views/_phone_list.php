<?php
// Path: _apps/calendar/views/_phone_list.php
/**
 * -----------------------------------------------------------------------------
 * Calendar — one day's events as a list, for phones 📱
 * -----------------------------------------------------------------------------
 * Under 576px a seven-column grid cannot hold an event's name, so the month,
 * week, Mon-Fri and Sat-Sun views draw a list instead. This is the one place
 * that list is written, so the views cannot describe the same event
 * differently.
 *
 * The rows come from calendar/index.php, already filtered and redacted by
 * EventVisibility. Nothing here decides who may see an event.
 *
 * @package   Portal\Calendar
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

if (function_exists('render_phone_day_list') === false) {

    /**
     * @param list<array<string, mixed>> $events The events on this day.
     * @param string                     $day    The day, `Y-m-d`.
     *
     * @return string HTML.
     */
    function render_phone_day_list(array $events, string $day): string
    {
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        if ($events === []) {
            return '<p class="text-muted small mb-0 px-1">Nothing on this day.</p>';
        }
        $setting = \Portal\Core\App::settings('display.timeFormat');
        $format  = is_string($setting) === true && trim($setting) !== '' ? $setting : 'H:i';

        // All-day first, then by start. Readings sort correctly as text.
        usort($events, static function (array $a, array $b): int {
            $allDay = (int) ($b['isAllDay'] ?? 0) <=> (int) ($a['isAllDay'] ?? 0);

            return $allDay !== 0 ? $allDay : strcmp((string) $a['startDateTime'], (string) $b['startDateTime']);
        });

        $out = '<div class="list-group portal-cal-phone-list">';
        foreach ($events as $event) {
            $start = (string) $event['startDateTime'];
            if ((int) ($event['isAllDay'] ?? 0) === 1) {
                $when = 'All day';
            } elseif (substr($start, 0, 10) !== $day) {
                $when = 'Continues';
            } else {
                $when = \Portal\Core\I18n::formatClockDateTime($start, $format);
            }
            $word = ['cancelled' => 'Cancelled', 'postponed' => 'Postponed'][(string) ($event['status'] ?? '')] ?? '';
            $name = $esc((string) $event['eventName']);
            if ($word !== '') {
                $name = '<s>' . $name . '</s> <span class="badge '
                    . ($word === 'Cancelled' ? 'bg-danger' : 'bg-warning text-dark') . '">' . $esc($word) . '</span>';
            }
            $out .= '<a class="list-group-item list-group-item-action d-flex gap-3 align-items-baseline" href="'
                . $esc(\Portal\Core\Site::url('calendar/event') . '?slug=' . rawurlencode((string) $event['eventSlug'])) . '">'
                . '<span class="portal-cal-phone-when small text-muted">' . $esc($when) . '</span>'
                . '<span class="portal-cal-phone-name">' . $name . '</span></a>';
        }

        return $out . '</div>';
    }
}
