# Noticeboard P5-P7 fixes (second check)
- Foyer "every notice" for a COMBINED board now requires each shared notice's OWN board to be on the door
  (`NoticeboardBoards::membersBoardSql($alias, true)`). An ordinary board off the door cannot have a foyer link
  (`boardForToken()` refuses it), so only the combined path needed it. Test: noticeboard-boards-selftest.php section I.
- `page.html?show=both` with no `board=` and the default board off the door draws the events with an empty notices
  part (as before boards existed); a NAMED bad board and show=posters stay the door's one 404. Test PB16b/PB16c.
- Share page: the "N notices are on the public website today" line only when the public website is on.
- Colours form: a hidden `was[colour]` carries the value each picker was drawn with; a moved picker wins over a
  still-ticked "Keep the usual colour". Test: tools/noticeboard-p5p7-fixes-selftest.php (new; S1, S2).
