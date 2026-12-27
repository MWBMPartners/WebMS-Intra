# UK government services: fixes after independent check round 1 (F1, F2, F3, F5, F6, F7, F8)

**F1 — the holidays feature now obeys the Bank Holidays switch.**
`HolidaySources::fetchFor()` asks `UkGovServices::bankHolidaysRefusal()` for the `uk-official` source (and refuses when no
organisation is named). `FeedImporter` treats "service off or withheld" as a PAUSE: nothing asked, nothing removed, no failure
counted, no back-off, next check a normal interval later. The holidays page shows a warning beside the dates with the reason
("The Bank Holidays service is switched off ... Admin, Integrations, UK government services"; or "withheld by whoever runs this
installation"). Preview refuses in the same words.

**Choice made (plan 3.4 and 4 say "one press, not two"; they do not say what a fresh installation ships with):** the rows ship OFF
(migration 514, unchanged) and the service rule governs, but choosing the UK list at Public holidays (switch-on or change) SWITCHES
THE SERVICE ON for that organisation in the same press and says so; if the installation withholds it, or its settings cannot be
read, the choice is refused with the reason. So nobody who has not chosen anything is changed, and an administrator never has to
press twice. Existing UK holiday calendars on a server that already ran 513 are not switched on by a migration: Public holidays
is part of the unreleased 1.6.0, so no released installation has one. A development database that has one reads "paused" until
its administrator presses Save or switches the service on.

**F2** `nationForPostcode()` now has a caller-less test through a separate PHP program (`ukNation()` in the U2 test): sections J01-J15
(both off, both withheld, no key, own key unreadable, not-valid postcode, England/Scotland/Wales/NI through Names, Places fallback
and its count, unparseable answer, key refused, 20 a day, Places off, Places withheld). Plants P13-P16.

**F3** "Try it" is refused while the service is off, withheld or unreadable (`UkGovServices::test()` uses `whyNotAllowed()`), so
the Geocoding page's "nothing is sent unless a service is switched on" is true. C06b, plant P15.

**F5** `OsKey::whyRefused()` now also refuses a full stop and a key under 8 characters (the library's own rule, `OsKeyText`), with
the plain reason. F04 checks every sample the portal accepts is one the library would send. Plants P11, P12.

**F6** `OsKey::row()` answers `false` for a failed read; `stateAt()` then says unreadable, so the installation's key is never
used in its place. F05/F06 use a mysqli whose first read fails. Plant P10. (This also fixed a return type the first run caught.)

**F7** The daily count and its record are now one locked step (`takePlacesLook()`: the organisation's `tblSites` row is locked
`FOR UPDATE`, count, insert, commit; any fault refuses). Two simultaneous presses were NOT driven (the harness has one worker).
No new table.

**F8** `ukRemoveWorld2()` re-inserts the eleven installation rows instead of only updating them, so a plant that lets the
editor delete one no longer leaves it missing.

**F4** is package U3's.

Not run: real services; MySQL; PHP 8.4/8.5; two simultaneous presses. Codex has not reviewed this.
