# Release notes

<!--
What changed, in plain English, for the people who use and run the portal
(D-225). CHANGELOG.md beside this file is the technical record; this one is
what appears on each GitHub release and is carried inside every package.

HOW TO WRITE IT
  - Add a line under "## Unreleased" with every change under web/. One line

- Attendance reports: the "As on screen" PDF now matches the page (grouping, split, comparison and the parts you switched off), comparing two periods now lists a service type that only the earlier period had (on the page, in the PDF and in the spreadsheet), ready-made PDF headings no longer say "month" over a longer range, and formats that need classes are offered only where you have classes.

- Settings, Advanced: a setting that no longer holds the value it shipped with now shows a "Changed" mark and the value it shipped with, and a global administrator can put it back with one press ("Go back"). An organisation's own changed value can be removed the same way. Secrets are never shown or compared.
- Long lists no longer stop quietly. Announcements, prayer requests, praise, projects, recordings, service plans, payments and tasks now have page links, and the links keep your search and filters. Tasks can be filtered by status, priority, whose they are and a word in the title or description, and sorted by due date, priority or newest. If a task cannot be saved (no title, a reminder that is not a real date, an expired page), the words you typed are still there when you are sent back.
- The prayer request form for visitors now shows only fixed wording for its error messages. Welsh added for the new welcome, help-search and error-page words (to be checked by a Welsh speaker).
- Admin: backup dates show on your organisation's clock; icon-only buttons are named for screen readers; irreversible actions use the red confirmation; the Migrations page says it takes no backup first; the Apps page links to each app and uses plain category names; the Integrations page shows a grey "Not set up" for cards nobody has started; the Organisations list has search and paging; page titles use sentence case.
- An unsent prayer, announcement or event typed in one organisation is no longer offered back in another organisation's form.
- Noticeboard: the portal can now hold several boards per organisation, each with its own managers and audience (the pages to use them follow). Existing notices stay on the organisation's main board.
- Rota calendar links now follow the Rota switch of the organisation they belong to, and are named after that organisation.
- If the prayer request form, or the event suggestion form, sends you back with a message, what you typed is now still there. Signed-in members also get a saved draft on the announcement editor, the prayer request form and Manage Events: it is kept (locked) in your browser, offered back after an accidental close, and erased when you sign out. Forms that hold unsaved changes now ask before you leave the page.
- Anybody whose device asks for less movement now gets no smooth scrolling or animation, including in the guided tour.
- Dashboard tiles say in one plain line what each app is for; new members (first 30 days) get a welcome card they can hide in their browser; a member with no apps is told so and who to ask.
- The "page not found" and "access denied" pages now offer Go back, the Help centre and "Finding things".
- The sign-in page has "Trouble signing in?"; the Help centre can be searched; the account menu names whose menu it is and links Notification preferences; the account page has an "On this page" list.
- Pop-up messages announce good news politely and only problems urgently.
- Duty Roster: choose how many weeks to show, and get your own duties in Google, Apple or Outlook Calendar through a private link you can replace or stop. "My data" now has a printable copy that matches the downloadable one.
- Room booking: the booking form shows that day's existing bookings (times only by default; an administrator can choose to also show the title or the person, and an installation can cap that). Documents and small groups have a search box. Photos have previous and next buttons, can be uploaded several at a time, and members see their own photos waiting for approval.
- History (Admin): filter by day range, words and person; the CSV download follows the filters, holds at most 5,000 rows and says so. The error log has a date range, "Mark ticked as resolved", and one organisation's administrator can no longer mark another organisation's error resolved. Users: role and sign-in-method filters and links to a person's activity. Integrations lists every integration page; the admin home page has a "Jump to" box; Roles has a filter and shows what each role opens.
- The "forgot password" page now says why it came back blank: the robot check failed, or the form had expired. The wording never says whether an address has an account.
- The forgot-password and reset-password pages now show your organisation's logo, are translated (English and Welsh), and follow the system's dark mode like the sign-in page.
- The sign-in page now has the language menu, and changing language keeps the rest of the address (for example where you were heading after signing in). Passkey progress messages are translated and announced by screen readers.
- A "show password" button on the sign-in, reset-password, change-password and add-password boxes.
- Account page: a proper page heading and section headings. Dashboard: a hidden "Your apps" heading for screen readers, and the setup checklist says "Done:" or "To do:" for each step in words, not only by icon.
- Notification preferences: each switch now says whether you are told "By e-mail" or "On this device".
- Footer on every page: Help, Privacy and (when the organisation has set a support address) Contact. The version number is now shown to administrators only.
- "Skip to main content", the Display menu words, "Switch organisation" and the dashboard greeting are now translated.
- Noticeboard: uploading a picture over a video or Canva notice now replaces it (it was silently ignored). The editing form of a YouTube or Vimeo notice says "Video link" and shows the video's own address. The privacy pages say the video picture also loads on the public website's poster list.
- Prayer requests: a request sent to a leader for review now shows a thank-you on the list. Saving a request while signed in no longer fails with an error (a database column was being given the wrong kind of value).
- Prayer requests: error messages on the form are fixed wording chosen by the portal, never text taken from the address.
- The prayer-request list says "the anonymous request page" with a Copy link button instead of a raw path.
- Member directory: e-mail addresses and telephone numbers are links; a list cut at 200 members says so.
- My giving: statements for this year and last year; lists cut short say how many are shown.
- My pledges lists only pledges to the organisation you have open.
- Money boxes bring up the number keypad on phones. Required boxes carry one marker (red star, read out as "required") with a one-line key. Icon-only buttons are named for screen readers. Clearer empty states on Tasks and Photos. Sentence-case labels on the task form.
    per change, starting "- "; a long one carries on with an indented line.
  - Say what somebody using or running the portal will notice. No file names,
    table names or code.
  - A change nobody could notice may instead carry the line
    "Release-note: none" in its commit message.
  - When a release is prepared, the Version Bump workflow turns
    "## Unreleased" into "## <number> — <date>" and starts a new one. The live
    release (from main) is not published without that section.

tools/audit-checks/check_release_notes.py checks the shape.
-->

## Unreleased

- Lists and tables: you can now drag a column heading's divider (or use the arrow keys) to make a column wider or narrower. Your widths are kept until you close the browser tab.

- This update is version 1.7.0.

- **Before upgrading a test copy:** on beta and alpha copies, scheduled jobs now run. A test copy holding real people's details, with its scheduled jobs already set up, will start sending real reminders and statements. Switch the jobs off first if you do not want that.
- Restoring a backup never sends announcement e-mails again by itself.

- The portal now keeps a history of settings changes: who changed what, when, and what it was before. Secret values are never recorded.
- Care cases, DBS checks and children's check-in now show who recorded each entry.
- Two people accepting an invitation at the same moment no longer get a wrong message about their username, and e-mail addresses are kept out of more error records.

- Members can add their own profile photo, choose who sees it, and remove it at any time.
- You can e-mail an announcement to your members when it goes live, and members can switch those e-mails off. Deleting or unpublishing it stops any still waiting to go.
- A whole repeating series can be put on the public website, or taken off, in one go.
- Fixed: some see-through pictures turned black, or phone photos sideways, when made smaller.

- Erasing somebody's personal details no longer runs out of time on slower hosting, and saved translations of deleted text are cleared away every night.
- A task repeating at the end of the month stays at the end of the month, and completing one twice no longer makes two.
- The result of approving an imported date now appears where you are looking, and the shared support e-mail address can be changed on a page again.

- An authenticator code can now be used only once, people who sign in with Microsoft or Google can switch two-step verification off themselves, and scheduled jobs run on beta and alpha copies.
- Somebody switched back on after leaving no longer gets old administrator powers over the whole portal back by themselves. Give them back by hand if wanted.
- When somebody's account is switched off, their home address is hidden from their small group until the account is switched on again.

- You can add a receipt to an expense claim after sending it, until somebody decides on it, and you now get an e-mail confirming your claim arrived.
- Unless an event's place is marked as not being anybody's home, visitors no longer see its exact map pin or what3words on the event page (signed-in members still do), and the pin is left out of calendar files and search-engine data. Events never marked "a public place" lose the exact pin in calendar programs; to put it back, edit the event and choose "This is a public place".
- Two people can no longer borrow the same piece of equipment at the same moment, and a kit can no longer be put inside its own part.

- This update is version 1.6.3. It includes everything in 1.6.1 and 1.6.2.
- Choosing "Carry on" in the installer over an older database now works, and no longer adds every account to the first
  organisation. Back up first. If "Carry on" already failed once with an earlier zip, it may still stop: nothing is
  lost, but ask for help.
- The installer now stops, before changing anything, if a database upgrade file did not upload properly.
- Someone whose membership is switched back on no longer gets their old administrator rights with it.
- The security headers now follow what is set in Settings. By default browsers are told to insist on a secure
  connection for one year rather than two.
- New installations send e-mail under the organisation's name.
- A giving statement that cannot be made says why, and the health page reports a missing PDF library.
- Several smaller fixes to invitations, attendance, asset locations, event pictures, imports and wording.
- Error reports no longer carry what somebody typed into a search box, such as a name. Records made before this
  update are not changed.
- Finishing an update copes better with a part-uploaded package and with a logo file it cannot read, and its messages
  are clearer.
- Updating the portal is now as simple as installing it. Upload the new files over the old ones and the portal
  notices when they have all arrived, saves a safety copy of the database, updates itself and opens again, usually
  within a minute or two. If anything stops it, an administrator sees why and gets one button. It can be switched
  off on the Upgrade page.
- After an update, people's browsers fetch the new design and scripts straight away, without anybody having to
  clear their cache.
- This update is version 1.6.0.
- Admin, Organisations: a save from a second tab or an old page now says "Nothing was saved" and keeps what you typed in the box, ready to press Save again.
- Two-step verification: switching it off now also forgets your remembered devices.
- Photos: approving a photo now checks the album is your organisation's, and says so if the file cannot be moved.
- Outside calendars: changing a calendar's time zone while it is being refreshed no longer lets the old times be saved.
- Photos: hidden details (such as where a photo was taken) are now removed when it is uploaded, large pictures are made smaller, and a photo that cannot be cleaned is refused. Large phone photos (JPEG) are accepted even on a small server: their hidden details are removed without making them smaller. A very large PNG or WebP is refused, with the advice to save it as a JPEG. Photos uploaded earlier are not changed on disk; everyone except the person who uploaded them is sent a cleaned copy, or nothing. Uploaded photos can now be displayed (they could not before).
- Outside calendars: if a calendar's address is changed while it is being refreshed, the old address's events are no longer written.
- When a password is changed or set (by the person or by an administrator), when everybody is signed out, and after a database restore, devices that had been trusted for two-step sign-in are asked for the code again.
- Adventist churches can switch on the church's own list of its organisations and show members where their church sits (union, division and so on). Off until an administrator chooses it; nothing about members is sent. The published list held no local churches when we looked.
- Catholic calendar of feast days for churches, for the United States, Canada, Italy, the Netherlands and the Vatican (none for the United Kingdom or Ireland). Off until chosen. It comes from a volunteer-run service with no published terms of use.
- Installer: choosing to carry on with an existing database no longer stops with "Unknown column 'ageGroup'" on a database from before attendance classes.
- Attendance list: an address asking for a service type that does not exist, was deleted or belongs to another organisation now shows an empty list instead of an error page.
- Public holidays credits now also show on your public website (the events list, the framed page and the countdown), on an event's public page and in calendar files, even where only the title and date are shown.
- Public holidays credits: the data licences require the source to be named, so holidays from the UK government's list and from OpenHolidays now carry a credit line, in the event description and once at the foot of each page, newsletter and printed year planner that lists them by name (the events list other programs can read carries it too). Holidays already in the Calendar gain the description line at their next check.
- **This update, in short.** It adds stay signed in, public holidays, UK government services, a choice of denomination, and Sabbath School classes with attendance reports. Everything new is switched off, or changes nothing, until an administrator chooses it.
- Stay signed in: Admin, Settings, Member limits has a new setting, "Days a member may stay signed in on one browser". It ships at 0 (off), so nothing changes until an administrator of the whole installation allows some days (up to 30); an organisation can then choose fewer days or switch it off for itself. The sign-in page then offers a "Stay signed in" tick box (only where it is allowed): a ticked browser comes back without a password for that many days from its last use, ends when you sign out, change your password or press "Sign out everywhere else", and never skips the sign-in-again check for the important changes. Do not tick it on a shared computer. Your Account page has a new "Browsers that stay signed in" card with a "Sign out everywhere else" button.
- Sign in again for important changes: to add or remove a passkey, set up two-factor sign-in or make new backup codes, unlink a sign-in account or link a new Microsoft or Google one, change your e-mail address, ask for your account to be deleted or erased, or restore, import, download or delete a backup, put kept rows back, change the backup schedule or the off-site backup settings (on the backup pages and on the general Settings page), you are now asked to sign in again first (within the last five minutes), even if your browser stayed signed in.
- Public holidays: an administrator can switch on public holidays for the organisation (Admin, Calendar, Public holidays). The portal suggests the place from the organisation's country and postcode, the administrator confirms it, and the holidays are then kept up to date automatically. The UK's bank holidays come from the government's published list (England and Wales, Scotland or Northern Ireland); other countries can use a general list, an official calendar address or a data service the administrator describes. The page says how far each source reaches, shows the choice already saved when you come back to it, and a Suggest my nation button turns the organisation's postcode into a suggested nation (nothing is chosen or saved until the administrator confirms). Holidays copied into the Calendar show a "Public holiday" label and say where the date came from, and they do not offer an RSVP. This has been tested against hand-made sample answers and real saved answers from the government's list and the general list; no installation has yet fetched one itself.
- UK government services: a new page under Integrations (Admin, Integrations, UK government services) for the bank holidays list, GOV.UK search and pages, and Ordnance Survey postcode look-ups. Every service is off until an administrator of the organisation switches it on, whoever runs the installation can withhold any of them, and none is sent a member's details (the Ordnance Survey ones are sent only the organisation's postcode, when somebody presses a button). The free Ordnance Survey service is asked first; the paid one only if the free one finds nothing, uses only the organisation's own key and is limited to a set number of look-ups a day. Choosing the UK list for Public holidays switches the Bank Holidays service on for the organisation and says so; switching it off or withholding it pauses the list and keeps the dates already listed. Admin, Integrations, Geocoding can keep an optional Ordnance Survey key (each organisation its own, or the installation's), stored sealed and never shown again, used only by these look-ups. No installation has yet made a live call to these services.
- Documents: an administrator can add a page from the GOV.UK website (Documents, Add a GOV.UK page, once the GOV.UK search and page-details services are switched on). It is kept as a link, with the page's title and the date GOV.UK says it last changed; "Check for changes" beside it asks GOV.UK again and says if the page has changed, moved, been withdrawn or gone. Checks are limited to a set number a day for each organisation, nothing is checked by itself, and nothing about anybody is sent.
- UK government services: checked against real GOV.UK answers. Large GOV.UK pages are no longer refused, a page GOV.UK has moved is now recognised, and "Suggest my nation" now says Ordnance Survey gave no nation (not that it does not know the postcode).
- Denominations: a new page, Admin, Settings, Denomination, lets a church say whether it is Seventh-day Adventist, Roman Catholic or another church, then tick what it would like set up (day of worship, usual attendance and event types, the Sabbath School classes). Choosing alone changes nothing, only what is missing is ever added, and changing the choice later removes nothing. A church that chose Seventh-day Adventist is offered the missing Sabbath School classes on the Attendance Manage Types page and a New group template link, and a worship day it has set shapes the New service plan form. An organisation that has chosen nothing sees no difference.
- Attendance, Manage Types: service types show as a tree nested as deep as you need, and you can rename, re-order, move and switch off a type or class at any level, set its short code, age group, whether counts are split by who, and (for a type with classes) whether it is recorded as one session or a session per class. Attendance already recorded is never changed. Every service type can have a short code (worked out from the name's initials if you enter none; Sabbath School ships with SS), and a class under a parent shows the parent's code in the list, for example "SS: Youth / Young Adult".
- Attendance, Record: a service recorded as one session with a count for each class shows a box for every class (and three boxes - children, teachers or leaders, parents or helpers - for a class counted by who), adds them up as you type, and keeps every class count when a record is edited. The attendance API can send and read classes and refuses to wipe a record's class counts by accident. When the service type is "Other" the Notes box is required and appears as the Event in the list when no event is linked. A single headcount with no breakdown is labelled "Total" instead of "Adults".
- Attendance list: the Service Type filter shows every type and class as an indented tree. Choosing a type shows its own sessions and those of every class under it; choosing a class shows only that class.
- Attendance reports: the Reports page draws charts you can hover over and switch between (bar, line, area, stacked, pie, doughnut), lets you choose any dates, group by month, week or service type, break down by class or age group, and compare two periods. Service types are listed as a tree with subtotals. Buttons give a spreadsheet of the totals and a PDF report with its charts; the PDF has a format picker, administrators can design layouts under "Report formats", and Notes typed when sessions were recorded are never included. The charts load from a copy of Chart.js kept with the portal (also used by the report builder), so no outside website is asked for it.
- Help: new guides for UK Government Services, Denominations and Attendance Reports; the Attendance, Calendar, Settings, Outside calendars and Connecting Other Services guides now describe what is new.
- Noticeboard: a notice's picture or video is now shown only to people the notice's board is shown to, checked every time it is fetched, and is never kept by browsers or caches. A manager can also switch on a share link for one notice's picture or video (anybody holding the link can see it, and switching it off or removing the notice stops it at once). Any web address copied straight from a members-only board stops working for people outside its audience; the foyer screen and the public website are not affected.
- The noticeboard no longer translates a notice's or organisation's own words when they happen to match a word the board uses (for example a notice called "Close").
- A board manager looking at a suggested video that holds a filming place sees a "View this place on a map" link beside its hidden details. Nothing is loaded from the map company (OpenStreetMap) when the page is drawn; it hears from the manager's browser only if they click, and then only the latitude and longitude. The link is left out where maps are not allowed for that manager (installation, organisation or their own choice). The privacy pages name this use.
- Noticeboard: the whole board can be used from the keyboard. Cards are one stop for Tab and the arrow keys move between them; Enter or Space opens a notice; the opened notice, the sign-in, the editor and the "Discard this notice?" question take focus in, keep Tab inside while open, close with Escape and give focus back to what opened them. Chips and colour choices say whether they are chosen, and removals, results and the number of notices a search finds are read out by screen readers.
- Noticeboard: the board's own words (buttons, labels, messages) now follow the reader's language, with a first Welsh translation. The Welsh has not yet been read by a Welsh speaker. Words a manager types, dates and the server's own error messages stay as they are.
- Noticeboard: a calendar file or PDF taken from a notice is now counted once, not twice; repeating the same look within a minute from one sign-in is not counted again; looks at a test copy of the portal are not added to the live totals.
- Noticeboard: a manager must now also tick before approving a member's video when the portal could not fully read it (it may hold a filming location), and the portal now reads the 3GPP place atom as well.
- Noticeboard: every dated notice has an "Add to calendar" button that gives the portal's own calendar file; opened notices show a details strip (when, where, calendar, and Edit/Remove for managers); there is a search box and "Today" / "This week" chips with day badges.
- Noticeboard: removing a notice now offers "Removed. Undo", and the manage page has a "Recently removed" list with "Put back" (30 days). A notice put back is never on the public website until ticked again.
- Noticeboard: the portal keeps daily totals of how often each notice is looked at (opened, public page, QR scan, event link, calendar file or PDF). No one is recorded; managers see rough figures; totals older than 13 months are deleted. Described on the privacy page.
- Managers deciding on a member's suggested notice that carries an uploaded video now see a "Hidden details in this video" box: where it was filmed (as latitude and longitude; a map link is described in the line above), when, the phone's make and model, and its length. When a place is found, a warning says approving makes it public, and the manager must tick "I understand the filming location will be public" before the portal will approve it.
- Noticeboard: a member's suggested notice can carry a picture, a video file or a YouTube/Vimeo link. Suggestions no longer show on the "public website" page to people who may not manage that board, and removed suggestions appear in the member's data copy.
- Noticeboard: a manager can no longer publish a member's suggestion except through its Approve button; the board's activity log lines name a notice by number only.
- The noticeboard shows the board's own name as its subtitle when it is not the organisation's name.
- Videos on the noticeboard no longer start by themselves on the wall: a card shows the first picture with a play mark, and the video plays when the notice is opened (not when "reduce motion" is on).
- Noticeboard managers can save a notice as a draft (only managers see it), see a live preview of the card while editing, and add a "Describe the picture" text and longer "Details" to a notice.
- Closing the noticeboard form with unsaved changes now asks "Discard this notice?" in the page; leaving the page also warns.
- The noticeboard form says which pictures and videos it accepts and how big they may be, shows a preview, and takes dropped or pasted pictures.
- The noticeboard's editor lists every notice, including ended ones and drafts, with a mark.
- Links that open another page from the noticeboard open in a new tab with no link back to the portal, and the event page button says it opens in a new tab.
- On phones the noticeboard page scrolls normally and its columns never get wider than the screen.
- The board title colour chosen for a board is used again (a stray comment in the page had made it black).
- Adding, changing, drafting or removing a notice is written to the activity log (number and title only).
- After saving, the noticeboard shows the plain-words notes the portal made (for example "http changed to https").
- Notices now show times the way your organisation's time setting says (24-hour by default), on the noticeboard, public website and foyer screen.
- Public website and foyer screen list notices soonest date first (after deciding which are live).
- A notice can be added to a calendar (.ics) or downloaded as a one-page PDF from its public page; notice pages print on one A4 page.
- Foyer screen: set seconds per slide (6-30), videos play to their end, optional corner QR code for notices already public, no fade for people who ask for less motion.
- A notice link starting http:// is changed to https:// when saved.
- The website script accepts data-category to show one category.
- Noticeboard: members can suggest a notice (if the organisation allows it); managers of that board approve it or send it back with a note. A picture sent with a suggestion stays private until approved.
- Noticeboard: members can opt in to a pop-up message for each new notice and a weekly e-mail round-up, per board. Administrators choose the timing (three options) under Manage, Suggestions and alerts.
- Every page now shows the message left by a save or a refusal in one standard box, once, announced to screen readers (as a status for good news, as an alert for a refusal), instead of each page drawing its own.
- Noticeboards: an event can now be sent to a noticeboard ("Send to noticeboard" on the event and in Manage Events). The notice follows the event (changed details, "Cancelled", ending with the event) and cannot be edited on the board. Who may send is a setting (an event manager who also manages the board, anyone who can edit the event, or administrators only), and the installation's administrator can limit which of those an organisation may choose. A board can also carry events of chosen categories by itself.
- Noticeboard, Manage: "Save these" on a notice row now changes only what you changed, so a page left open can no longer undo a colleague's change (a notice they made a draft, or its dates).
- Noticeboard: the Up and Down buttons now count only the notices listed under "Pinned"; a pinned notice that has ended or is a fallback offers just "Unpin".
- Noticeboard pictures: very large JPEG photos have their hidden details removed without being made smaller; very large PNG or WebP pictures are stored as sent (with the reason) instead of risking the server running out of memory; when someone who uploaded a picture is erased, their private original (which may hold where the photo was taken) is deleted and the cleaned poster stays; an original that cannot be deleted is no longer forgotten.
- Colour-blind mode: warning text on light pages is now clearly different from error text.
- Noticeboards: each board can now be put on its own website or foyer screen (a "Put this board on a website or screen" button gives the lines to paste and the board's own foyer link), a board can have its own colours (checked for readability), and administrators can make a combined board that shows the notices other boards have chosen to share.
- The keyboard focus ring is now one clear 3px ring everywhere (buttons and tick boxes had none, or a faint one); the top bar keeps its own.
- Accessibility fixes found by the new checker: the language button's name now ends with the language it shows ("Change language: English"); the "Powered by" words, green buttons, grey help text and warning-coloured text are darker so they are easier to read; on phones the top bar's name and menu button and the breadcrumb links are 44px tall.
- Pictures uploaded to a noticeboard now have their hidden details (where the photo was taken, the phone) removed and are shrunk to 2000 pixels on the long side. The picture exactly as sent is kept privately and never shown. A GIF or video is stored as sent, and so is any picture this server cannot clean (the editor is told why).
- The Dashboard shows "Coming up on the noticeboard": the next three dated notices from boards the member may open.
- Noticeboard managers get a "Manage noticeboards" area: pin and reorder notices, set show-from and show-until days, mark notices as shared out, fallback or draft, remove a notice (after a confirm page), edit a board's categories, and (for administrators) make, rename, archive and restore boards and choose their managers.
- The public website's picture list and "notices on the website today" count now use the same "still live" day rule as the website itself.
- Noticeboard: a notice can now repeat (daily, weekly, fortnightly, monthly or yearly), run over several days with some days left out, have an end time or be all-day, and a repeating notice shows once. A full schedule page is linked from the notice editor.
- Noticeboard: a notice whose day has passed now drops off the board and the public website by itself; it stays in the manage list marked as ended.
- Noticeboard: an administrator can mark a notice as a fallback poster, shown only while a board has nothing else live, so a board is never left empty.
- Noticeboard: a notice can now be a link to a YouTube or Vimeo video: the card shows the video's picture and the video plays when the notice is opened (the picture comes from the video company, which the privacy pages now name).
- Noticeboard: closing an opened notice no longer flashes the screen as it shrinks back to the board.
- Noticeboard: sharing a public notice now gives a public link (and QR code) that anyone can open, with a proper preview when pasted into a chat or e-mail. A notice that is not on the public website still shares the signed-in link, and the board now says that only signed-in members can open it.
- Linked files: a global administrator can now choose how far people may reach (their own files and named libraries, pasted web addresses only, or a wider read permission with a clear warning); an organisation may choose the same or narrower, never wider.
- Backups: your organisations' uploaded logos are now inside every backup and come back when it is restored (older backups have none, and restoring one leaves your logos alone).
- A global administrator can now change the portal's encryption key from Admin, Maintenance, Encryption key. It takes a database backup first, asks for a fresh sign-in and a typed phrase, keeps the old key in a protected file and re-seals every stored secret. Keep a fresh copy of both key files afterwards.
- A global administrator can now sign everybody out in one step, and can make everybody who signs in with a password choose a new one first (Admin, Maintenance); people who use a passkey, Microsoft or Google are not affected.
- Backups: putting a whole backup back, or deleting one, now needs the backup's name typed in; a safety copy is taken first and the restore stops if it cannot be made; the only finished backup cannot be deleted.
- Emergency shutdown: the copy of uploaded files is listed on the Backup page, can be deleted there, and removes itself after 7 days.
- Signing in: if one sign-in text is one person's e-mail address and another account's sign-in name, it no longer signs in the wrong person; nobody is signed in by that text and each can use the name that is only theirs.
- After an update, browsers no longer keep the old stylesheet and script: each package names its offline store after its own version.

- The "Sign out" on the invitation page is now a real button that signs you out, and a person can connect their own Zoom account only when the organisation has chosen that setting.

- Security hardening: logo files that claim a non-UTF-8 encoding are refused; the emergency shutdown switch can no longer be changed on the general Settings page or overridden by one organisation; Google share links that go through Google's redirector are refused; roles from Google groups are looked up only when Google says the address is verified and names a Workspace domain.

- New page, Admin, Integrations, Shared libraries: name the SharePoint libraries and Google shared drives your organisation links files from. This first stage only keeps the list; nothing is connected to Microsoft or Google yet.
- New "Test sign-in" button at the end of the Microsoft 365 and Google set-up guides: it takes you through the real sign-in and tells you in plain words whether it worked. It signs nobody in and changes nothing.
- New page, Admin, Integrations, Who may sign in with Microsoft: list the Microsoft groups whose members may sign in. Anybody else in
  your directory, such as shared mailboxes, is refused. Off until you switch it on; it cannot lock you out of password or passkey sign-in.

- Publishing, cancelling or postponing dates in bulk from a repeating series now sends one chat alert for the whole change.

- Sign-in groups: a Microsoft and a Google preview of the same role no longer overwrite each other, a slow Google can no longer hold a sign-in up for long, and a directory sync run by hand only counts once it has read successfully.

- The sign-in groups page, both sign-in guides, the directory sync page and the administrator help now list exactly which Microsoft 365 / Entra ID / Active Directory and Google Workspace fields the portal reads for roles and accounts, so a wrong record can be corrected at the source.
- Mailercloud: an administrator can now connect a Mailercloud newsletter list (Admin, Integrations, Mailercloud). Members who ticked the newsletter choice are added to it by their e-mail address alone, and taken off again when they untick it, leave, or are erased; switching it off takes everybody off. It is off until switched on. The page also explains how to send the portal's own e-mail through Mailercloud's mail relay.

- WhatsApp: Chat alerts can now post the same short notices into a small WhatsApp group (eight people at most) through WhatsApp's official business service, for urgent team messages. WhatsApp does not allow posting into communities, channels or broadcast lists, so a new page, Public WhatsApp messages, lets an administrator write a message for the public, have a different person approve it, and then copy it into WhatsApp by hand. Who may approve is a permission an organisation can give to any role.

- A global administrator can now forbid sign-in groups (roles from Microsoft or Google groups) for every organisation on the installation. Roles already given stay as they are.

- The Users list marks a role that came from a sign-in group with a small icon.

- Directory sync can now make accounts for people your company list has and the portal does not. It is off until you tick a box, and nothing is made until a person presses "Create accounts" on a run's report, which lists the people first. It follows your setting for new accounts by Microsoft or Google sign-in, never touches an account that already exists, and the new members have no role and no administrator rights.

- Directory sync is now more careful before it switches anybody off. A person the company list no longer shows is switched off only after the sync has seen them gone for a waiting time you choose (24 hours to begin with), and a run that would switch off a lot of people at once stops and shows you the list, with a "Run anyway" button, instead of acting. The nightly run never presses that button by itself.

- Chat alerts for a published, cancelled, postponed or moved event now also fire when the change is made through the events API, not only on the Manage Events form.

- Admin pages now show a "Help for this page" link, for administrators, to the guide that covers that part of Admin.

- The Gift Aid declaration form now suggests addresses as you type, like the other address forms.

- Roles can now come from Google Workspace groups, as they already could from Microsoft groups. A Google administrator makes a read-only "service account" once; the page Admin, Integrations, Google directory explains each step, and the key is stored sealed and never shown again.
- The directory sync can now read your people list from Google Workspace as well as Microsoft, with the same preview first and the same safety brakes.
- The directory sync now also runs by itself each night once your hosting company's scheduler calls it (a new job on Admin, Scheduled jobs; each organisation can switch the nightly run off). The night run refuses, and says why, wherever a hand run would be refused.
- Saving a moving (animated SVG) logo with no still picture now works and shows a note advising a still picture for people who prefer less motion.

- Chat alerts can now announce an anonymous prayer request, through its own notice that is off until an administrator switches it on for a channel. The notice never says it was anonymous and carries no words or name.

- The "Look up coordinates" button, what3words suggestions and address suggestions now also work on the venue, event and small-group meeting-place forms, where the button did nothing before. The script that does this no longer comes bundled with the map library, so those forms contact no outside map host.

- The top navigation bar now stays at the top of the screen while you scroll, so the menus are always in reach. On a phone, a long opened menu scrolls inside itself.
- Logos: a drawing that uses parts of itself in a loop (or uses too many repeated parts) is now refused when uploaded, and the sign-in page now shows the colour-blind-safe logo for people who have switched that look on.

- On the Manage Venues page, the venue name box suggests venues already on your list as you type, and says so
  at once if the name is already a venue, with a link to edit that one instead of adding a second. Saving a venue whose name is already on the list now needs a tick saying it is a different place with the same name.

- On the event form, the Venue Name box now suggests the venues your organisation already holds, and choosing one picks it in the venue list and fills in its address if that box is empty. Anyone who manages venues also gets a tick-box to add a new place to the venue list when the address is marked as a public place; a home is never added, and a name already on the list is linked rather than added twice. Nothing is sent to an outside company.

- Connecting Zoom now sends Zoom back to the web address saved for the installation, not to whatever host name the visitor typed. If no address has been saved yet, the connect button says so and stops.

- The page for adding a pasted link in Documents now says plainly that a pasted link is not checked for who can open it, and points to linking from your own account, which does check.

- Address boxes can now suggest addresses while someone types, and choosing one fills in the town, region, postcode, country and map position. It is on by default; a global administrator can untick "Suggest addresses while people type" on the Geocoding page, because it sends the half-typed address to an outside company (Photon). The privacy pages list it, and the portal keeps nothing of what was typed.

- Directory sync now refuses an organisation's own administrators when the Microsoft details it would use are shared by the whole installation: only a global administrator can run it then, and the page says so. Sign-in groups also change nothing when Microsoft sends group names instead of group IDs, and a role an administrator gives or removes by hand is no longer taken back by the sign-in groups.
- The Help Centre has ten new plain-English guides for administrators (shown only to administrators under "For administrators"): people, roles and groups; the settings topic pages and locked settings; apps and organisations; name, colours and logos; signing in and accounts; e-mail, Teams, Zoom and document links; the API, webhooks, push and texts; health, backups, upgrades and emergency shutdown; privacy, retention and erasure; and running the portal day to day. The older Admin Guide now points to them.
- Admin, Integrations, Directory sync compares the portal's accounts with your company's Microsoft people list: it
  shows people with no account yet (with an Invite button) and, once switched on, switches off the place of anybody
  Microsoft says is switched off. It starts in preview, is run by hand, and never touches an administrator.
- The Help Centre has ten new plain-English guides for everyday users: signing in and two-step sign-in, My account, phone and offline use, finding your way around, news and live streams, people and community, serving and planning, files and media, giving and pledges, and children, visitors and care. The Help home page is now grouped under headings and only lists guides for the parts of the portal that are switched on.
- Chat alerts can now also tell a channel that an urgent text message was sent, or that a duty on the rota was added, changed or swapped (both in fixed words, with no names, no roles and no text). A notice that failed because the chat service could not be reached is now tried again several times over the next hours, by the existing webhook retry job.
- New app, Chat alerts (Admin, Integrations, Chat alerts; off until switched on): post short notices into a Microsoft Teams, Slack or Google Chat channel when an event is published, cancelled or moved, a prayer request is shared with everyone, an expense claim is waiting, a new visitor is waiting, or events are coming up. Each channel chooses its own notices (all off to start), the page explains how to make the address in each chat tool and has a "Send a test message" button. A notice is a few fixed words, sometimes a number, and a link: never a name, title, amount or the words of a prayer request.
- Microsoft 365 sign-in can now give people their roles from the groups they belong to in Microsoft (Admin, Integrations, Sign-in groups). It is off until an organisation switches it on, has a preview mode that changes nothing, and only ever takes away roles it gave itself; roles you gave by hand, and roles that only a person should hand out (such as setting up the public website), are never touched. Groups in an on-site Active Directory work once Microsoft's Entra Connect has copied them to Microsoft 365. Google groups are not supported yet.
- New step-by-step guides on Admin, Integrations for setting up sign-in with Microsoft 365 and with Google Workspace, showing the exact return address to copy.
- In Settings, a setting that names roles, people or a venue (such as "Which roles should get that list?") now suggests real ones as you type; pick with the arrow keys and Enter, or click. Roles or venues that do not exist are refused with a clear message when you save. The Advanced settings are now split into tabs (search still looks through all of them, and a tab can be linked to).
- Documents can now be a link to a file or folder in SharePoint, OneDrive or Google Drive instead of an uploaded copy. On the Add a Document page choose "Link to a file", paste the share link and save; the library shows the service's icon and opens it in a new tab. The portal only stores the link: it does not copy the file or change who can open it, so people also need access in SharePoint or Google Drive itself.
- Admin, Apps can now show an app as "Coming soon": it has a badge, no Enable button, and cannot be switched on until it is built. Google Meet is listed this way.
- Custom logos: an organisation can upload its own logo in three shapes (square emblem; wide emblem with name; a taller one for sign-in screens), each in Normal, Dark mode and Colour-blind safe versions, from the new Logos button on each organisation (Admin, Organisations). SVG is preferred and PNG with see-through areas also works; moving logos (animated SVG and animated PNG) are supported, with an optional still picture shown to people who ask their device for less motion. Every SVG is checked and rewritten when uploaded (scripts and links to other sites are removed) and a file that cannot be made safe is refused with the reason. If you upload nothing, WebMS-Intra's own logo is used. Needs the database upgrade (migration 350).
- In Settings, topics and questions you do not have access to now show a padlock and a plain "Locked for you" label instead of being hidden or looking editable.

- The API documentation is now its own app (Admin, Apps, "API documentation"), switched on as before. A new "API User" role lets you give a developer the API documentation page without making them an administrator: give them the role in Admin, Roles, or point "Read the API documentation" at a role of your own. Administrators keep access, and a program sending an API key can still fetch the description. If you switch the app off, the page and the signed-in way to the description show "page not found".

- This update is version 1.5.0.
- Events can now have a Microsoft Teams meeting. Whoever looks after an event connects their own work or school
  Microsoft account once (My Account, Microsoft Teams) and presses "Add a Microsoft Teams meeting" on the event; the
  meeting is made in their account. Members who can see the event get a "Join on Teams" link. An administrator switches
  it on in Admin, Apps; Admin, Integrations, Microsoft Teams has the step-by-step set-up in Microsoft Entra.
- The Zoom meeting button is now on the event page too ("Online meeting"), with the join link for members.
- Global administrators have an Emergency shutdown on Admin, Maintenance. It takes the whole portal offline at once,
  for a security incident or other emergency, and can first take a copy of the database and of the files. A file named
  .offline on the server does the same without signing in. Only global administrators can still sign in; no e-mail or
  text is sent, and API keys, the public website and scheduled jobs are turned away.
- Administrators can now add a file from OneDrive or Google Drive to Documents as a link. The portal keeps only the link and
  title, never a copy, and never changes who the file is shared with: if the file is not open to everyone who can see
  Documents, you are shown a warning first. Switch it on at Admin, Integrations, Linked files. Administrators can link
  files; an organisation can also give the new "Link files into Documents" permission (Document Linker role) to others.
- On Admin, Apps, switching an app on or off now shows the new state straight away. Before, the first press
  looked as if it had done nothing and you had to press again.
- The small green dot at the bottom of every page is gone. In its place a short message floats at the top of the
  screen only when you are offline or saved changes are waiting to be sent.
- The home page now shows your next three events, with buttons to say whether you're going, and the latest notice.
- Calendar and Noticeboard have their own buttons on the top bar.
- Dark mode, colour-blind colours and easy-read text are together in one "Display" menu.
- After you save a draft event, the portal tells you members can't see it yet and gives you a Publish button.
- Administrators have an "Add event" button on the calendar, and the less-used event pages are in a "More" menu.
- The calendar's filters are behind one "Filter" button, and the printable year planner opens from any view.
- Answering an event is easier on a phone: "Not going" is now "Can't go", and you can clear your answer.
- The activity log and the audit trail are now one History page with two tabs.
- The Admin home page and menu put everyday things first, with technical pages under "Technical". The
  getting-started list has a new step, "Choose the apps you use".
- On the Users page, "Invite people" is the main way to add somebody. People accepting an invitation see your
  organisation's name and logo, and no longer have to choose a username: they can sign in with their e-mail address.
- An administrator can ask somebody else to look after part of Settings. At the foot of Calendar and rotas, Our
  church, E-mails and messages, and a few apps there is a "Who can change these?" box: tick a role or add a person,
  and they get a Settings link showing only those questions, for their own organisation. Passwords and sign-in,
  privacy, payments, anything that makes content public and Advanced cannot be handed out.
- Settings has been redesigned. It now opens on a few topics (Our church, People and signing in, Calendar and rotas
  and so on), and each setting is a plain question with a switch, a list or a number box, with one Save button per
  topic and a search box. Every setting is still there under Advanced. A value that cannot work, such as a shortest
  password of "twelve", is refused with a sentence saying what to type instead.
- The public folder inside the installation zip is now called public_html, as hosting companies usually call it,
  and the installation guide starts with a picture of which folders are public and which are private.
- "Reason for cancelling or postponing" now appears only when the event is being cancelled or postponed. Some
  other boxes that only apply to one choice (repeat options, recurring task details and the like) now appear
  only for that choice.
- The sections on the Settings page open and close again when you tap their headings.
- Lists no longer cut off their last column (usually the buttons) on a computer screen, for example on Admin,
  Migrations and on Settings. Several other places where long names, e-mail addresses, rows of buttons or tables
  were cut off or made a page scroll sideways are fixed as well.
- The small logo beside your organisation's name at the top of each page is no longer squashed: the built-in logos show their square emblem there, and your own logo keeps its shape.
- In dark mode the logo can be read: the built-in logos switch to a version with light lettering by themselves. You can upload a light version of your own logo at Admin, Organisations, Edit ("Logo for dark backgrounds"); without one, your logo is shown on a light patch in dark mode.
- The copyright line at the foot of each page now shows your organisation's name. It used to say "Organisation". A different copyright name typed at Admin, Organisations is still used.
- At the top of every page you can now show your logo on its own, without your organisation's name beside it. Choose it at Admin, Organisations, Edit: "At the top of every page, show". If no logo is uploaded, or it cannot be loaded, the name is shown as before.
- "Name who is responsible for personal data" in the setup list now opens a short form of its own: the responsible
  organisation, an optional contact person (a leadership role, one of your people, or a typed name) and the e-mail
  address shown on the Privacy page. Other "change this in Settings" links open Settings at the right setting.
- Statuses, payment methods and similar words across the portal now read in plain English (for example "In progress"
  instead of "in_progress"), the activity log and audit trail name their entries in words, and messages that mention
  a setting give its name as well as its technical ID.
- The Settings page now gives every setting a plain-English name and a sentence saying what it does, with the technical ID in small type underneath. You can search by name, description or ID.
- Times are shown on your organisation's clock. On hosting whose database runs on another time zone (DreamHost runs on Californian time) the activity log and other pages showed times hours out. Times recorded before this update on such hosting still read a few hours out.
- Security hardening in the report builder: values are no longer put into the page as HTML where they could have been read as markup.
- Saving a worship presentation no longer unties it from its event when that event has since been removed
  from the calendar or came from another calendar.
- The address to copy for the projector's screen now uses the portal's own saved web address.
- Sound, projection and stage volunteers can be allowed to watch a service's confidence monitor without
  being able to change or publish service plans: on the Roles page, point "Watch the confidence monitor"
  at their role.
- Attendance, Manage Types has a new button, "Add suggested service types", which adds any of the usual
  church service types you do not have yet.
- Three First-time Visitors settings that did nothing have been removed from the Settings page.
- E-mails about an expense claim now go to each person separately, so nobody sees anybody else's e-mail address.
- Expense e-mails for the treasurer go to whichever role the organisation has given the treasury to, not always
  the Treasurer role.
- If nobody has approved or rejected an expense claim after 48 hours, the people who can decide it are reminded
  by e-mail, and again every 48 hours. The time can be changed, or set to 0 to stop the reminders, on Settings.
- The Export button for expense claims no longer puts a security code in the web address.
- The Expenses guide no longer says a claim cannot be edited after it is submitted, and explains who is e-mailed.
- New page, Admin, Scheduled jobs (global administrators): make the tokens for reminders, backups and the other
  timed jobs with one press, and get the lines to paste into your hosting panel. The dashboard's set-up checklist
  now ticks itself, including a step for the scheduled jobs.
- You can now upload your organisation's logo in Admin, Organisations (PNG, JPEG or WebP, up to 2 MB); it shows on the sign-in page and across the portal. If you have one organisation, changing its name there also changes your portal's name, so you only type it once.
- The installer asks for your organisation's name when you make the first administrator account, and its last page
  repeats the name, country, currency and time zone you chose. A portal you connect to or carry on with keeps the
  name it already has.
- If you connect the installer to a portal you already have and the key file you uploaded is another copy's, the
  installer says so before and after it finishes.
- The installer checks again that a database is still empty before it builds into it or makes an administrator in it.
- A request to erase the only administrator of the portal (or of an organisation) is refused until somebody
  else has been made an administrator, so nobody can lock everybody out of Admin that way. Members' own
  erasure requests are not affected.
- A waiting invitation has a "Send again" button. It makes a new link, and the old link stops working.
- Signing out is now a button that the portal checks, so another website cannot sign you out. A page or
  link that is out of date shows a "Sign out" button to press once more.
- Each organisation can write its own notice for the sign-in page (Admin, Settings, Organisation), and the
  usual notice is worded more warmly.
- Visitors can suggest an event only while the anti-robot check is both set up and switched on. Switching it off returns suggestions to members only.
- The printable year planner sends the same kind of browser security rules as the rest of the portal, and a very full day whose event names are in capitals no longer pushes the last months off the sheet.
- Importing events from a spreadsheet stores each date the way the preview read it (day first or month first), even if the page was changed in another tab before pressing Confirm.
- Calendar files (.ics) describe the time zone of every event in them, so an event held in another country shows at the right time.
- On phones and touch screens, buttons and menu links are at least 44 pixels tall, so they are easier to tap.
- On the noticeboard, a picture that is still uploading when you open a different notice is no longer added
  to that other notice. You are told, and can choose the picture again on the right one.
- In Manage Events, an all-day event stays in the list of coming events until the end of its last day.
- An event that is over no longer takes online registrations.
- The names of who said they were going are not shown, or read, for a cancelled event.
- Admin, Public website has a Copy button beside each piece of code to paste into your website.
- The Event suggestions page shows only the result of an approval or a rejection. A message left by another
  page is no longer printed there, and waits for the page it belongs to.
- Until an anti-robot check is set up (Admin, Captcha), only signed-in members can register for an event online. Visitors are told so. Once one is set up, registration for public events is open to visitors again.
- Online registration for an event can now be switched on, with opening and closing times, on the event
  form. The event page shows a Register button while it is open, and a closed form says why.
- Smaller calendar fixes: a finished event no longer takes RSVPs, administrators can see who answered,
  events at the same time sit side by side in the day and week views, and the printed year planner
  has more room for event names.
- Suggested events waiting for a decision are now counted on Manage Events and the Admin page, with an
  entry on the Admin menu. Manage Events lists coming events first, can be searched by name, keeps past
  events behind a switch, and links to series and coordinators.
- The calendar has a Subscribe button: members get their own calendar feed and a download of the events
  they can see, visitors get the public events.
- On a phone the calendar reads properly: the month shows a dot on each busy day with that day's events
  listed underneath, the week is a day-by-day list, the year is a month-by-month list, and the view buttons
  are one labelled menu.
- Members can print or download the year planner: the whole year on one sheet or spread over
  several, on A4, A3, A2 or A1, with a copy for a public noticeboard that leaves out members-only
  events. It is on the calendar's Year view, under "Print or PDF".
- Cancelled and postponed events now stay on the calendar, crossed through and marked, instead of disappearing. A cancelled event takes no new RSVPs.
- An event over several days shows its last day and both times on its page and in the list, and draws sensibly in the month, week and day views.
- Until an anti-robot check is set up (Admin, Captcha), only signed-in members can suggest an event. Visitors are told so. Once one is set up, the form is open to the public again.
- "My Events" now links coordinators to the event hub, which they can use, instead of to an editing page that refused them.
- The form for overriding or cancelling one date of a series has been removed: nothing ever read what it saved. Edit or cancel that date itself. (Database upgrade 309.)

- Changing a repeating event's pattern from a later date no longer removes the dates before that date.
- Importing events from a spreadsheet now asks whether dates are written day first or month first, and the preview shows
  each date in words, with the reason beside any row it cannot read. A British 03/04/2027 was being imported as 4 March.
- The noticeboard saves one notice at a time. Somebody with an old copy of the board open, or whose board did not
  finish loading, can no longer hide other people's notices or replace them with the example posters.
- If two people change the same notice, the second is told so instead of silently overwriting the first. Removing a
  notice asks first, and a form that cannot be saved keeps what was typed and says why.
- A removed notice's picture is kept for 30 days, and an uploaded picture that was never pinned for 24 hours.
- Text-only posters are readable on a large screen; the lettering used to shrink to a few pixels.
- A one-off notice stays on the board for the whole of its day, and comes off the board, the foyer screen and the
  public website the day after.
- The foyer screen writes dates in words and shows the name, date and place under a picture. Making a new foyer
  link asks first, because it stops every screen using the old one.
- The noticeboard's panels open above the portal's menu bar, its Privacy and Contact links go somewhere, and it no
  longer asks Google for fonts.
- For developers: the noticeboard API takes one notice per request. The old request that sent the whole board is refused.
- An invitation link no longer says whether the invited address already has an account here, or whether that account is switched off, unless the person opening it is signed in as that account.
- New, off until you switch it on: a setting that requires administrators to use two-step sign-in (a code from a phone app). Switch it on in Admin, Settings by setting auth.twoStep.requireAdmins to 1; an administrator without it is then taken to set it up before they can carry on. Members are not affected.
- When you invite somebody, the list of roles shows their names (Member, Staff, Volunteer) rather than internal words.
- If an announcement cannot be saved, what you typed is still there. The announcement list no longer shows formatting marks such as **.
- More people can share one Wi-Fi: it now takes 25 wrong passwords from the same place (not 5) before sign-in is paused there. The sign-in messages are in plainer words.
- The directory's privacy choices are now the two that really exist: only you and administrators, or all members. You can copy your account telephone number into the directory with one button.
- The sign-in page shows your own logo (or the logo of the product you installed), and the set-up checklist on the dashboard stays until it is finished or dismissed, with a Mark done button for the steps the portal cannot see.
- On a phone, a new member is no longer met by three pop-ups at once. The welcome tour opens on the dashboard only, after the cookie notice has been answered, and the offer to install the app waits for a later visit.
- Members are no longer shown apps they are not allowed to open (Invitations, Children's Ministry, Newsletter, Offboarding, Payments).
- After you save something, or are refused, the portal now says so at the top of the next page. Many pages used to say nothing.
- An invitation that could not be e-mailed now shows its link once, for you to copy and give to the person, instead of saying it was sent. Somebody invited at an address that already has an account can sign in and accept, and the acceptance form keeps what was typed after a refused attempt.
- The only administrator can no longer lock everybody out. You cannot switch off your own account or untick your own administrator rights, and the portal refuses any change that would leave it, or one of its organisations, with no administrator.
- The leader's copy of an order of service, with its internal notes, and the confidence monitor are no longer open to every member.
- The duty roster, My volunteering and worship presentations are easier to use: your own duties are listed with proper dates, and you pick an event from a list instead of typing its number.
- Visitors: the public welcome form stays closed until a robot check (such as Cloudflare Turnstile) is set up, and the follow-up team is e-mailed when somebody fills it in.
- Attendance: if a service has already been recorded, the portal says so before saving it a second time, and a form that could not be saved keeps what was typed.
- Duty Roster: a duty can now be edited, and Manage Rota says whether a duty was added or saved, or why it was not.
- Duty Roster: deleting a role type no longer deletes its duties. A role type that any duty uses can be retired instead, and brought back later.
- Only administrators, and people an administrator has given the new Service Plan Editor role, can create, change or publish a service plan. Before this, any signed-in member could rewrite any service plan and put it on the public web. Members can still read and print them. After upgrading, run the database upgrade so the new role appears.
- A treasurer can withdraw a Gift Aid declaration that has already ended if it was never valid, and a claim that needs a treasurer says so when nobody is able to approve it.
- Gift Aid is offered only to organisations in the United Kingdom, the statements list now says "Gift Aid eligible", and eight Expenses settings that did nothing are gone.
- When an online gift is refunded in full it no longer counts towards statements, Gift Aid claims or giving totals, and a project pledge it paid shows as unpaid again. A part refund is logged for the treasurer to check.
- Expense e-mails reach the right people: treasurers hear of new claims, administrators are told when a department has no approver, approvers hear of a rejection or a changed claim. The form an approver saw is no longer overwritten by the decision.
- Claiming expenses from a phone is easier: a Submit a new claim button at the top, a number keypad for amounts, bigger buttons, and pressing Submit twice no longer looks like the claim was lost.
- Project pledges: visitors can only pledge when a spam check is set up (otherwise they are asked to sign in), pledgers are shown as Anonymous unless they untick the box, an administrator can cancel a junk pledge, and an appeal stops taking pledges after its end date.
- Recording a gift is safer: two members with the same name can no longer be mixed up, a gift for someone who is not a member has to be marked as such, impossible dates are refused with a message, and a treasurer can correct a gift. Changes and deletions are kept in the change history.
- A new Gift Aid declaration now covers the past four years, as its wording says. Members can stop their own declaration or give a new address, and stopping one no longer removes the gifts made while it was in force from the tax claim. A treasurer can still mark a declaration as never valid.
- A claim above the amount set in Admin, Settings (500 to start with) now needs a treasurer's approval as well as its department's. Treasurers see such claims on the Approvals page and are e-mailed when one is waiting.
- An expense claim can no longer be deleted through the portal's API. The same request now withdraws it, keeping the claim, its receipts and any approvals already given.
- Security: a Google sign-in is no longer matched to a member by e-mail address when Google itself says that address is not verified.
- Security: a username chosen on an invitation can no longer be another member's e-mail address, which could make that member's own sign-in fail.
- Security: a newsletter button or picture can no longer be given a script address, and the newsletter preview page now refuses to run scripts.
- Security: text that members write in prayer requests, notes, biographies, project text and similar places can no longer be made to add hidden behaviour to a link, and a picture written next to a plain web address now stays a picture.
- An upgrade from an older release that keeps the same version number now closes the portal until its database upgrades are run, and a global administrator who signs in is taken straight to the Upgrade page. Folders left in the web folder by older releases no longer hide or replace any page.
- Putting older files over a newer database no longer lets the Upgrade page record the older version; it says plainly that the database is ahead.

- New files can be connected to a portal that is already in a database, keeping everything in it: the installer asks
  for the e-mail address and password of one of its global administrators, and changes nothing in the database.
- The installer now says what an existing database holds (a finished portal, a newer one, or another program's
  tables) and offers to wipe it with a clear warning, instead of asking for a sign-in that could not be given.
- Admin, Off-site backup, "Run now" now works when the portal's folder name contains a space.
- Transcription on your own server now runs only whisper.cpp's whisper-cli program, needs a model file to be
  named on Admin, Transcription, and leaves no temporary copy of a transcript behind. The general Settings page
  can no longer change which program runs.
- This is the first set of release notes. The lines below describe the most recent work; the full history is in
  the developer change log.
- Exchange rates: the portal fetches them daily from the European Central Bank, an administrator can type their
  own, and monthly spending limits for AI, translation and transcription are now checked in each company's own
  currency. Spending on text messages is recorded but has no
  monthly money limit; the daily limit on the number of texts still applies.
- Two accounts that belong to one person can be merged: an administrator starts it, and only the person can
  complete it.
- Leaving and consent: the portal records when somebody's membership was switched off, and old consent records
  can be cleared after a period you choose.
- Erasure requests remove more: remembered map positions of the person's own addresses and more network addresses.
- When an offboarded person is brought back, an erasure request that offboarding filed and that is still waiting
  is cancelled. Offboarding somebody signs them out.
- Administrators are told when an erasure request is waiting.
- A member's full copy of their data includes more of their own records, with plain names.
- Restoring a whole database signs everybody out.
- Invitations can grant a role; wording about tax receipts follows each organisation's own choice; a giving
  statement names the organisation that issued it.
- The follow-up list of first-time visitors is only for the people who follow them up.
- The API documentation is only for administrators and people holding an API key.
- Linking a Microsoft or Google sign-in never creates an account or switches who is signed in.
- An event held at somebody's home no longer asks an outside map company for a map.
- The privacy pages name every outside company the portal can contact.
- Many smaller corrections to forms, error messages, the installation guide and pages on phones.
- Admin, Release Notes now shows these plain-English notes and the installed version number. The developer
  change log is one click away.
