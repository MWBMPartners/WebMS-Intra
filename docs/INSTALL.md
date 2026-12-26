# Installing and upgrading the portal

This guide is for somebody who has a hosting company's control panel and its file manager, and nothing else. No
command line is needed. It comes inside every package as `INSTALL.md`.

- **Installing for the first time:** read "Before you start", then steps 1 to 11.
- **Upgrading a portal that is already installed:** go to "Upgrading to a newer package", further down. Do not run
  the installer again.

## Where the files go

The zip holds one folder that the public may reach, `public_html`, and several that nobody may reach from the
web. They all go **side by side in one folder for the site**:

    portal.example.org/            a folder for this site. NOT served to anybody
    |
    |-- public_html/               PUBLIC.  Point the domain HERE, and nowhere else
    |
    |-- _apps/                     PRIVATE  )
    |-- _core/                     PRIVATE  )
    |-- _install/                  PRIVATE  )  beside public_html, never inside it.
    |-- _lang/                     PRIVATE  )  The portal reads these itself.
    |-- _libraries/                PRIVATE  )  A browser must never be able to.
    |-- _sql/                      PRIVATE  )
    |-- _vendor/                   PRIVATE  )
    |
    |-- _auth_keys/                PRIVATE. Not in the zip: the installer makes it (your
    |                                       database login and key file). So are _uploads
    |                                       and _backups.
    |
    `-- VERSION.txt, CHANGELOG.md, RELEASE-NOTES.md, INSTALL.md     for you to read

So: **extract the zip into the folder that holds the domain's `public_html`**, and the zip's `public_html` becomes
the domain's public folder. Do not extract the zip *into* `public_html`. Step 1 says how.

Addresses in this guide that contain `portal.example.org` are examples. Use your own.

**The installer's own numbers are not this guide's.** The installer shows a row of seven numbers at the top of its
pages and calls them stages. They cover steps 3 to 10 of this guide: steps 1 and 2 come before the installer has
anything to show, and step 11 after it has finished. Each heading below says which stage it is.

## Before you start

You need the package, a file named like `webms-intra-1.5.0.zip`, from the "Releases" page of the project (or from
whoever supplies your portal). The same file is used for a new installation and for an upgrade. A release marked
"Pre-release", with `alpha`, `beta` or `rc` in its name, is a test copy: do not use one for a portal people rely on.
A new installation of a test copy asks everybody to sign in as staff. Beside the package on the download page is a small file
with the same name and `.sha256` on the end. It holds the package's checksum: a long line of letters and digits
worked out from the whole zip, which comes out differently if anything at all in the zip has changed. Comparing it
is optional. It shows that your download is complete and is the file that was published. To work out the checksum
of your own download (SHA-256 is the name of the method):

- on Windows, open "Command Prompt" and type `certutil -hashfile`, a space, the zip's name, a space, and `SHA256`;
- on a Mac, open "Terminal" and type `shasum -a 256`, a space, and the zip's name.

Compare the result with the line in the `.sha256` file. If they differ, download the zip again and do not use the
first one.

You also need, from your hosting company's control panel:

- **A website address** for the portal, for example `https://portal.example.org`. Use an address of its own: the
  portal has to be at the top of its address, not in a folder such as `example.org/portal`.
- **PHP 8.4 or newer** for that website. **Pick 8.5 if the panel offers it.** PHP 8.4 stops getting ordinary
  fixes on 31 December 2026 — after that it gets security fixes only, until the end of 2028 — so 8.5 is the one
  to be on. The portal runs on either and will tell you which you have on its Server Information page.
- **A MySQL or MariaDB database**, a database user with full rights to it, and that user's password. The panel has
  a page for this, usually called "MySQL Databases". Create a new, empty database for the portal alone.
  **Which version to pick, if the panel lets you choose:** MySQL 8.4 or 9.7, or MariaDB 11.4 or 12.3. Those four
  are the tested versions that are also still getting security fixes for years yet. (The portal's tests also run on
  MySQL 8.0, which is why that is five rather than four — but 8.0 stopped getting security fixes in April 2026, so
  it is not one to choose.)
  The portal will still install on an older one and will say so plainly rather than stopping you — but MySQL 8.0
  and MariaDB 10.6 stopped getting security fixes in 2026, so avoid them if the choice is yours. Write down what the
  panel shows: the database's host name, its name, the user's name and the password. If the panel also shows a
  **port** (a number, usually 3306), write that down too.
- **The panel's file manager.** Switch on "show hidden files" in its settings before you upload anything: several
  of the portal's files have names that begin with a full stop, and many file managers hide them.

## 1. Put the files in place

The folder for the site is the one that will hold `public_html` and the private folders, as in the picture at the
top. This guide calls it `portal`. On many hosts it is named after the address, for example
`/home/yourname/portal.example.org/`.

1. In the file manager, open the folder for the site, or make a new one for the portal. It must not be inside a
   folder that any website is served from: whatever is inside a website's folder can be asked for through that
   website.
2. **Look whether it already has a folder called `public_html` with anything in it.** If it does, stop: extracting
   mixes the portal's files into what is there and replaces files of the same name, such as `index.php` and
   `.htaccess`. Move what is there somewhere safe first, hidden files included, or use a new folder. Never do a
   first installation on top of a website you want to keep.
3. Upload the zip into the folder for the site and choose **Extract** (some panels say "Unzip" or "Extract here").
   Extract it into the folder it is in.
4. Delete the zip from the hosting account. It is no longer needed there.

You then have:

    portal/
        _apps/  _core/  _install/  _lang/  _libraries/  _sql/  _vendor/     private: never reachable from the web
        public_html/                                                         public: the web folder
        VERSION.txt   CHANGELOG.md   RELEASE-NOTES.md   INSTALL.md

Some file managers put what they extract into one more folder, named after the zip. That is harmless, but
remember it: **the folder that holds `_core` and `public_html` is the one this guide calls `portal`**, whatever it
is really called and wherever it is.

**Point the website's address at the web folder, `portal/public_html`, and at nothing else.** Hosting panels call
this setting the "web directory", the "document root" or the "site folder". **Check it; do not assume it.** Some
hosts serve a new address from the folder named after the address itself, without any `public_html` on the end
(DreamHost does this by default). On those, change the web directory from `/home/yourname/portal.example.org` to
`/home/yourname/portal.example.org/public_html`.

**Never point an address at the folder that holds `_core`** (here, `portal`). Everything private would then be in
reach of a browser. Step 2 says how to tell that this has happened.

Check that one file arrived, because it is the one a file manager most often hides or drops:
`portal/public_html/.htaccess`. Without it no page of the portal works except the first.

A package does not bring a file named `.channel`. That file holds one word saying which copy of the portal this
is (`live` for the real one), and it belongs to the installation: the installer writes it when it finishes
(step 10), and unpacking a newer package never replaces it.

### If your hosting will not let you do what step 1 asks

**The file manager refuses the upload.** The zip is about 14 MB, and some file managers stop at less. Use FTP
(or SFTP) instead: a way of copying files to the hosting account with a program on your own computer. The hosting
panel has a page, usually called "FTP accounts", with the details to type in; FileZilla and WinSCP are two free
programs for it.

- Upload the zip into `portal` by FTP, then Extract it with the file manager as above.
- If the panel has no Extract at all: unpack the zip on your own computer and upload what is inside it into
  `portal` by FTP. That is about 1,800 files and takes a while. Tell the FTP program to show hidden files first
  (in FileZilla: the "Server" menu, "Force showing hidden files"), and check afterwards that
  `portal/public_html/.htaccess` arrived.

**The panel fixes the folder of your main address** to a `public_html` in your account's home folder, and you
cannot choose another. The simplest answer is to give the portal an address of its own, such as
`portal.example.org`: panels let you choose the folder for an added address (a "subdomain"). If the portal has to
be at the main address:

1. Look inside `public_html`, with hidden files showing. **It must hold nothing you need**: move anything of yours
   out of it first. If other websites of yours are served from folders inside it, do not use this way; use an
   address of its own.
2. Unpack the package into the folder that **holds** `public_html` (your account's home folder). The zip's
   `public_html` lands in the one that is already there, and the private folders land beside it.

From then on, where this guide says `portal`, read your home folder.

**The panel only allows web folders inside `public_html`.** Ask the hosting company first: many will point an
added address at a folder outside `public_html` if asked. If they will not, the portal's private folders have to
sit inside a folder the web can reach, kept private only by a small rules file in each of them. Some web servers
obey those files and some do not, so **test before you install**:

1. Unpack the package into a new folder inside your account's `public_html`, for example `public_html/portal`, and
   point the portal's address at the portal's own web folder inside that: `public_html/portal/public_html`.
2. In a browser, open your **main** website's address followed by `/portal/_core/version.php`.
3. It must answer **Forbidden** (error 403). If you see a blank page, or anything else, this web server does not
   obey the rules files. Delete `public_html/portal` and do not install the portal on this hosting: once
   installed, its database backups and everything people upload could be fetched by anybody.
4. If it answers Forbidden, carry on from step 2 of this guide. When the installation is finished, test once more:
   your main address followed by `/portal/_auth_keys/enc.key` must answer Forbidden too.

This is second best. The files `VERSION.txt`, `CHANGELOG.md`, `RELEASE-NOTES.md` and `INSTALL.md` can be read through
the main address in this layout; they hold nothing private, but they say which version you run.

## 2. Open the address

Open the portal's **plain address** in a browser, with nothing after it: `https://portal.example.org`. The
installer starts by itself and asks for a code (step 3).

**If you see anything else, the website is pointing at the wrong folder.** Go back to step 1 and change the web
directory to `portal/public_html`. The signs are:

- **a list of folders** (`_apps`, `_core`, `public_html` …), or **"Forbidden"**, or **"Not found"**. This is the
  usual sign. It comes from the web server, not from the portal, so it says nothing about what to do;
- a page headed **"The website is pointing at the wrong folder"**: you opened the folder `_install` itself;
- a page headed **"The installer will not run at this address"**: the address has `public_html` in it. Do not add
  the web folder's name to the address to get round a folder list. An installation made that way would leave the
  database login and the key file where anybody could ask for them.

Hosting panels can take a few minutes to act on a changed web directory. Then open the plain address again.

## 3. Show that this is your hosting (the installer's stage 1, "Your code")

The installer asks for an **installation code**. Anybody on the internet can open the installer's first page, so
it will do nothing until you type a code that only you can read. It has just written that code into a file on
your hosting account:

1. In the file manager, open the folder you unpacked the package into (`portal`).
2. Open the folder `_auth_keys`. The installer has just made it; press Refresh if you do not see it.
3. Open the file `install-code.php` with View or Edit. Do not change it.
4. The code is on the line that begins **YOUR CODE IS**: sixteen letters in four groups, for example
   `ABCD-EFGH-JKMN-PQRS`.
5. Type it into the installer. Capitals or small letters, with or without the dashes. There are no digits in it.

If the installer answers **"That is not the code in the file"**, open the file again and compare. After ten wrong
codes in a row, typed by anybody, the installer writes a **new** code into the same file, and the old one stops
working.

**If the code keeps changing** although you typed it correctly, somebody else is sending wrong codes. Read the
code, then set the file `install-code.php` to read-only in the file manager (usually under "Permissions": untick
"Write"). The code then stays as it is, and the installer still deletes the file when the installation is
finished.

If the installer says it **could not write its code file**: in the file manager, create a folder named
`_auth_keys` inside `portal` if there is none, and allow the website to write to it, then press "Try again". In
the file manager that is the folder's "Permissions": the owner may read, write and open the folder; everybody
else may read and open it but not write. Panels that show permissions as a number call that 755. Your host's
help pages say if it needs anything else.

**If you leave the installer open for a long time** (about twenty minutes on most hosting) it forgets where it was
and asks for the code again. Type the code again, and go through the pages again: the kind of organisation
(step 5) and the **database details** (step 6) have to be given again. What was already built in the database is
kept: at step 6 choose "Carry on with what is there".

## 4. Checks (stage 2)

The installer lists what it needs and whether it is there. When every line is in order, press "Continue". A line
that needs attention says what to do: put it right in the hosting panel, then press "Check again".

The last line says **which copy of the portal this is**. For a real installation it should say "This is the live
portal".

**If the line says this is a beta or alpha copy, stop and ask for the live package.** A test copy lets only
administrators in: every member you invite would be turned away with "Forbidden", and most of the scheduled jobs
in step 11 would never run.

- The line also says how that was worked out. At this step there is no file named `.channel` yet, so it says it
  goes by the name of the web folder (`public_html`), or says ASSUMED if your web folder has another name. Either
  is as it should be. It goes on to say what the package is (the live portal, or a beta or alpha test copy) and
  that the installer will write that word into the file `.channel` when the installation finishes. There is
  nothing for you to create.
- If it says nothing about a package and tells **you** to create the file `.channel`, the files you uploaded did
  not come from a package (there is no `VERSION.txt` beside `_core`). The installation will work; create the file
  as the line says.
- If it says there is a file named `.channel` **but it was not used**, the file's first line is not a word the
  portal knows. Open the file and put one word on its first line, alone: `live` for the real portal; `beta`,
  `alpha` or `dev` for a test copy.

## 5. Kind of organisation (still stage 2)

Choose what kind of organisation the portal is for. This decides the name it goes by (for a place of worship, for
example, it is called ChurchMS). Every feature is there whichever you choose.

## 6. The database (stage 3)

Type what you wrote down and press "Test the connection". The page has five boxes: the host, the user name, the
port, the password and the database's name. **Leave the port at 3306 unless your hosting panel gives another
number.**

The button tests the connection and looks at what the database holds. If there is no database of that name and
the user is allowed to create one, it creates it, empty. On most shared hosting the user is not allowed to, which
is why "Before you start" has you create the database in the panel. No table is built yet, and nothing in a
database that is already there is changed.

- **"The database refused that user name and password"**: check both against the panel.
- **"No database server answered at that address"**: check the host name and the port. Many hosts use
  `localhost`; others give the database a host name of its own.
- **"The database … could not be used"**: there is no database of that name, or this user may not open it. Create
  it in the hosting panel, give the user full rights to it, and try again.
- **"This database is not empty"**: the database already holds tables. The page names the database and tells you
  **how many accounts it holds**. Read that number before you choose.
  - If an earlier try at installing was interrupted (it holds no accounts, or only the administrator you had just
    made), choose **"Carry on with what is there"**. Nothing is removed. If the database already holds a global
    administrator with a password (the one you had just made, say), the page asks for that administrator's e-mail
    address and password first.
  - Choose **"Wipe it and start again from nothing"** only if you are certain nothing in that database is needed.
    It deletes every table of the portal and every uploaded file, and cannot be undone. So that it cannot be
    pressed by accident, the page makes you type a short text it shows you. If the page shows more accounts than
    you expect, this may be a working portal: stop, and check the database's name.
  - "No finished installation is recorded in it" does not mean the database is unused. A portal installed before
    mid 2026 looks the same.
  - Your choice is for **this database only**. If you go back and type database details again, the installer
    asks again.
- **"This database holds a finished portal"**: a portal was installed into this database before. The page shows
  its version, how many tables, accounts and global administrators it has, and whether any database upgrades are
  waiting. "Carry on" is not offered.
  - **To keep it, do not wipe it.** Choose **"Connect these files to this portal and keep everything in it"** and
    type the e-mail address and password of one of its global administrators (the account must be switched on and
    have a password). Nothing in the database is changed: the installer asks for the installation code once more and
    writes the database login and, if there is none, the key file into `_auth_keys`. A wrong password counts as a
    wrong try at the installation code.
  - If the portal keeps saved passwords and keys (for e-mail, say), they can only be read with its old key file. Copy
    `enc.key` from the old copy's `_auth_keys` folder into this copy's `_auth_keys` folder before you finish. If that
    file is lost, tick the box the last page shows: the portal starts with a new key, and each saved password and key
    has to be typed in again in Settings.
  - If the last page warns that the key file cannot open the stored passwords and keys, put back the key file from
    the old installation.
  - If database upgrades are waiting, sign in as a global administrator straight afterwards and open Admin, then the
    Upgrade page. That page takes a safety copy of the database before it changes anything.
  - If none of its global administrators has a password that works, you have two ways on: copy the folder
    `_auth_keys` from the old copy of the portal into this copy (that connects it without this installer), or follow
    "No administrator can get in" in the disaster-recovery runbook (`docs/disaster-recovery-runbook.md`), which gives
    an administrator a new password from the hosting panel. Or wipe it.
  - To start again instead, choose **"Wipe it and start again from nothing"**. No sign-in is asked for.
- **"… upgraded further than these files"**: the finished portal in the database has had database upgrades that the
  files you uploaded do not have. These files cannot run it. Upload the package it was last upgraded with, or a
  newer one, and try again. Or wipe it.
- **"… not this portal's"**: the database holds tables whose names begin with `tbl` and that this portal does not
  make. The page names them; they may belong to another program. You can give the portal a new, empty database
  (usually the right answer) or wipe this one, **which deletes those tables too**. If the database holds a view
  named that way, or a table of another program that is linked to one of the portal's tables, the installer
  refuses it altogether and says which: use a new, empty database.

**Wiping deletes** every table in that database whose name begins with `tbl`, with everything in them, and every file
in this copy's `_uploads` folder. **Kept:** tables whose names do not begin with `tbl`, and backups in the `_backups`
folder. It cannot be undone. If you might need anything in it, make a backup in your hosting panel first. If the
database changes between your choosing to wipe it and pressing "Build the tables", nothing is deleted and the
installer asks again.

## 7. Build the tables (stage 4)

The page names the database it is about to build into, and says which database product and version the server
runs and whether the portal supports it. **If you chose "Wipe it and start again", an amber box says "This will
WIPE the database …" and names it.** If that is not the database you mean, press Back: nothing has been removed
yet.

Press "Build the tables" and wait for the next page. It usually takes a few seconds and can take a minute or
two. Do not press it twice.

If the installer answers that the button "was on a page drawn for a different database", you had it open in two
tabs, or used the browser's Back button. Nothing was built or removed. Carry on from the page it shows.

## 8. The first administrator (stage 5)

The name of your organisation (as people know it, for example the name of your church), then your name, your e-mail
address and a password, typed twice. The organisation's name is shown on the sign-in page and through the portal, and
can be changed later in **Admin, then Organisations**. If you chose "Carry on with what is there" and that database
already has a name for your organisation, the name is kept and the page does not ask for it; reconnecting to a
database that already holds a finished portal keeps its name and does not ask either.

The account is the one that can change everything in the portal and add everybody else. You sign in with the e-mail
address, so it can be 50 characters at most. The password needs at least 12 characters, with a capital letter, a small
letter, a digit and one other character.

## 9. Web addresses (stage 6)

- **The address of this portal.** The installer fills in the address you are using. Check it, and make sure it
  begins with `https://` if your website has a security certificate. Every link in an e-mail the portal sends
  begins with this address.
- **Support e-mail address.** Where people should write when they need help. You may leave it empty.
- **The publisher's website.** The page that describes the portal's programming interface (API), which developers
  use, names its publisher with a "Website" link. Type the address that link should open, or leave the box empty
  for no link. A global administrator can change it later in Admin, Settings (the setting `product.publisherUrl`).
- **Country.** The country this installation is in. Nothing is assumed: the installer suggests one from your own
  computer's time zone (for example, a computer set to London suggests the United Kingdom), and nothing is looked up
  or sent anywhere to do that. Check it. Each organisation on the installation starts from this country and can
  choose its own later, in Admin, Settings, Organisation. You may leave it unchosen; then no country is known, and a
  new venue needs one typed in.
- **Currency.** The money every amount is recorded, shown and paid in. Choosing a country suggests its currency.
  Each organisation can choose its own later, in Admin, Settings, Organisation, until it has money recorded. Left
  unchosen, amounts are shown as plain numbers and no payment can be taken. Only currencies counted in hundredths
  (such as pounds and pence) can be chosen.
- **Time zone of your organisation.** Suggested from the country when the country has only one time zone, or from
  your computer's when it is in that country. On a new database it is set for your organisation; a database you
  chose to carry on with keeps the time zone it already has. Change it later in Admin, Organisations.

## 10. Finish (stage 7)

The page lists what is about to be set up. Read it, in particular the name of the database. Then type the
installation code once more (the same code, from the same file) and press "Finish the installation".

If the finish stops with a message (for example, a folder it may not write to), nothing is locked yet. Put right
what the message names and press Finish again. You can also go Back and correct an address first: the corrected
one is stored.

The last page is shown **once**. It tells you:

- the address the portal will use in e-mails. If the database already held an address before you started, that one
  is kept, and the page says so;
- the country and the time zone. A country or time zone the database already held is kept, and the page says so;
- which copy of the portal this is, and what the installer did about the file `.channel`: it writes the
  package's word into it (`live` for a released package) unless a `.channel` file was already there, which it
  leaves exactly as it is;
- to **back up the key file with the database** (see below);
- which of the private folders hold the file that refuses every request. If one of them held a rules file of
  somebody's own, the installer left it alone and the page names the folder;
- that the installation code has been deleted. On a few hosts the file cannot be deleted; the page then says so,
  and you delete `_auth_keys/install-code.php` yourself. Its code opens nothing by then;
- what to do next. That list is short; step 11 below is the full one.

## 11. Straight afterwards

Most of the pages below can be reached from the Admin menu or from cards on the Admin page. For each one this
guide also gives its address, in case you want to type it: the address is your portal's own address with a few
words after it, so `/admin/settings/organisation` means, for example,
`https://portal.example.org/admin/settings/organisation`.

Pages that have **no menu link** and are reached only by the card on the Admin page, signed in as an administrator:
Backups (`/admin/maintenance/backup`, global administrators only), Health (`/admin/maintenance/health`), Check this
portal (`/admin/check`), the Upgrade page (`/admin/upgrade`, global administrators only) and Offboarding
(`/offboarding`, once switched on). "Erasure requests" (`/admin/erasure-requests`) is in the Admin menu as well as a
card. A page not named here and not in the menu, such as the e-mail page, is reached from its card on the Admin page
or by typing its address.

1. **Copy the whole `_auth_keys` folder somewhere safe and private** (in the file manager: select the folder and
   choose Download, or Compress and then download the result), and keep it with every backup of the database. It
   holds `enc.key`, which every password and key saved in the portal's Settings is encrypted with. A database
   restored without it loses every one of them. **If you later upload a logo for your organisation, it is a file in
   `_uploads/brand/`. The portal's own backups (Admin, Maintenance, Backup) now carry it and put it back on a
   restore, but a database export made in your hosting panel does not:** copy that folder too when you move the
   portal to another server that way.
2. **Sign in** with the administrator's e-mail address and password. The installer's last page has a button to
   the sign-in page; so does the portal's plain address.
3. **Check your organisation's name, country, currency and time zone.** The installer set the name you typed at
   step 8, and the country, currency and time zone you chose at step 9. A database you carried on with or
   reconnected to keeps the name it had, which may still be "Portal".
   - Open **Admin, then Organisations**. Press "Edit" on the one organisation listed. Change "Organisation name" and
     the copyright name below it (printed at the foot of every page), check the "Time zone", and save. If you left
     the time zone unchosen at step 9, choose it here: until then the portal's clock runs on UTC (the world's
     standard time, which has no summer time). This is the name on every page once somebody has signed in. This
     page is the only place the time zone is set after the installation.
   - The name is kept in a second place as well. The installer sets both; if you change the name later, change both.
     Open **Admin, then Settings**. The page
     is one long list of named settings. Find `site.name`, press the pencil button on its line, type your
     organisation's name and press "Save Changes". This is the name on the sign-in page.
4. **Check the portal's own address and the support address** at `/admin/settings/organisation`, under "Web
   addresses". They are the two you typed at step 9.
5. **Tell the portal how to send e-mail** at `/admin/integrations/email`, and send yourself a test from that page.
   The dashboard's set-up list has a line that leads to the same page. Until this is done the portal cannot send
   a password-reset link.
6. **Add the scheduled jobs.** A few of the portal's tasks have to be started from outside, every few minutes:
   sending e-mail that could not be sent at once, the nightly clear-out of personal details past their keeping
   period, the daily backup. Hosting panels call the page for this "Cron jobs" or "Scheduled tasks".

   The portal does the fiddly part for you:

   - First check that the portal's own address is right (step 4): the lines it gives you are built from it.
   - Open **Admin, then Scheduled jobs** (`/admin/scheduled-jobs`; a global administrator only, which the
     administrator made by the installer is). Each job is listed with what stops if it does not run, whether its
     token is set and when it last ran. A **token** is a long random password that only the scheduler knows; a job
     refuses every call until its token is made.
   - Have your hosting panel open in another tab, and press **Make all missing tokens**. The next page shows one
     ready-to-paste line per job, for example:

         */5 * * * * curl -fsS "https://portal.example.org/cron/mail-queue?token=0f3a…" > /dev/null

   - **Copy the lines then and there. The portal shows a token once and never again.** Add each line as its own
     scheduled job in the hosting panel. If the panel asks for the timing and the command separately, the timing is
     the first five parts and the command is everything from `curl` onwards. If it asks for an address rather than a
     command, give it the address between the quotation marks.
   - Come back to Scheduled jobs a quarter of an hour later: "Last run" should say the mail queue has run.

   If a line is lost, or a token may have been seen by somebody else, open "Replace this token" on that job's row,
   tick "I will update my scheduler" and press "Replace token". The old token stops working at once, and five jobs
   share one token (`maintenance.cronToken`), so replace their lines together.

   The token is part of the address, so it can appear in the web server's access log, which only your hosting
   account can read. Some older release notes show the token sent as an "Authorization: Bearer" header instead. The
   mail queue job also reads that header, but not every host passes it on, so use the lines as given.

   **The `/cron/mail-queue` job also sends text messages that were held because the person was inside their
   Sabbath quiet hours. Without it, a held text is never sent** — its record is corrected to "not sent" instead.

   **Every job, how often to call it, and when it counts as stopped.** Once a job has run, Admin, Check this
   portal reports it as not having run when it has been quiet for longer than the last column, so call each one
   at least as often as the second column says. Each address takes its token as shown: the value of the setting
   named, which Admin, Scheduled jobs makes for you. A job whose token is empty refuses every call.

   Two of these jobs may be left out while the app they serve is not in use: `/cron/discipleship-sweep`
   (Discipleship Pathways) and `/cron/giving-statements` (Giving). **While that app is switched off for every
   active organisation (Admin, Apps) and none of the job's work is waiting, the job has nothing to do: you may
   leave its token empty and not schedule it, and Check this portal neither reports it nor counts it.** For
   Giving, "work waiting" means statements a treasurer has already started e-mailing: the job sends those even
   after Giving is switched off, so until they have gone it is needed and is reported like any other job. While
   the app is switched on for any active organisation, an empty token is reported as a problem.

   Other jobs serve one app too — venue, equipment and approval reminders, the webhooks this portal sends, and
   the live-stream push — but Check this portal asks about those whether or not their app is switched on: an
   empty token is reported as a problem, and a job with a token that is never called is listed as one it knows
   nothing about yet.

   | Address | Call it | Token | Reported as stopped after |
   | --- | --- | --- | --- |
   | `/cron/mail-queue` | every 5 minutes | `?token=`, `maintenance.cronToken` | 15 minutes |
   | `/cron/push-golive` | every 5 minutes | `?key=`, `push.cron_token` | 30 minutes |
   | `/cron/webhook-retry` | every 5 to 15 minutes | `?key=`, `webhooks.cron_token` | 45 minutes |
   | `/cron/user-reminders` | every 15 minutes | `?key=`, `user_reminders.cron_token` | 45 minutes |
   | `/cron/event-reminders` | every 15 minutes | `?key=`, `reminders.cron_token` | 2 hours |
   | `/cron/asset-reminders` | every 15 to 60 minutes | `?key=`, `assets.cron_token` | 3 hours |
   | `/cron/venue-reminders` | every 30 to 60 minutes | `?key=`, `venues.cron_token` | 3 hours |
   | `/cron/workflow-timeouts` | every hour | `?key=`, `workflows.cron_token` | 3 hours |
   | `/cron/health` | every hour | `?token=`, `maintenance.cronToken` | 3 hours |
   | `/cron/import-feeds` | every 15 minutes | `?key=`, `feeds.cron_token` | 6 hours |
   | `/cron/retention-sweep` | once a night | `?token=`, `maintenance.cronToken` | 36 hours |
   | `/cron/backup-run` | once a day | `?token=`, `maintenance.cronToken` | 36 hours |
   | `/cron/backup-check` | once a day | `?token=`, `maintenance.cronToken` | 36 hours |
   | `/cron/discipleship-sweep` | once a day, while Discipleship Pathways is switched on | `?key=`, `discipleship.cron_token` | 36 hours |
   | `/cron/directory-sync` | once a night | `?key=`, `directorysync.cron_token` | 36 hours |
| `/cron/giving-statements` | at least once a week, while Giving is switched on or statements are waiting to be sent | `?key=`, `giving.cron_token` | 8 days |
7. **Name your organisation as the data controller.** The Privacy page tells members and visitors who is
   responsible for their personal details and how to reach them. In Admin, Settings, set `privacy.controllerName`
   (your organisation's legal name) and `privacy.contactEmail` (where people write about their data). Until both
   are set, the Privacy page cannot fully name them, and shows administrators a notice saying so (the notice goes away as
   soon as either one is filled in, so set both).
7a. **Name your organisation on giving statements.** A giving statement is the donor's receipt, and it is headed with
   your organisation's name: the one typed at step 8, until you change it in Admin, Organisations. Check that it is not still "Portal",
   and a registered charity should also type its name and number in Admin, Settings (`giving.charityName`,
   `giving.charityNumber`). Do this before the first statement is sent.
8. **Add the people** who will use the portal: Admin, then User Management. When somebody leaves, press
   **Offboard** on their line there. That button appears only once the Offboarding app is switched on (Admin, then
   Apps; it ships switched off). On a portal with one organisation, "Remove" on an organisation's user list is not
   offered, because removing a person from the only organisation does not stop them signing in: Offboarding, or
   switching the account off, is how a person leaves.

The installer has locked itself. It cannot be run again by anybody who only has the portal's address.

### Public holidays: the web addresses your server must be able to reach

Only if an administrator switches public holidays on (Admin, Calendar, Public holidays). Your hosting must then
allow the portal to ask these hosts, over https, from the server (not from anybody's browser):

- `www.gov.uk` — the UK government's bank holidays list, for the built-in UK source.
- `openholidaysapi.org` — a general list, used only for a country with no official source that an administrator
  chose to use it for.
- Any official calendar (`.ics`) address or data service an administrator types in: that host too.

Nothing about a person is sent: only the request for the published list (for the general list it names the country
and years). The portal's own Privacy page names these hosts and says the same. The Ordnance Survey look-ups that suggest a nation are described in the next section. The daily check runs from the existing "import outside calendars" scheduled job; no new scheduled job
or key is needed.

### UK government services: the web addresses your server must be able to reach

Only if an administrator switches a service on at Admin, Integrations, UK government services. Your hosting must then
allow the portal to ask these hosts, over https, from the server (not from anybody's browser):

- `www.gov.uk` — the bank holidays list, GOV.UK search, and the details of one public GOV.UK page.
- `api.os.uk` — Ordnance Survey's place-name service (free) and address service (paid, about 3p a request when this was
  written: check Ordnance Survey's own page). Both need a key from Ordnance Survey, entered at Admin, Integrations, Geocoding.

Nothing about a member is sent. `www.gov.uk` receives the request for the published list, the words an administrator
typed in the search box, or the path of a public page; `api.os.uk` receives the organisation's postcode and the key,
only when an administrator presses a button. Every service is off until an organisation's administrator switches it on,
and whoever runs the installation can withhold any of them. No installation has yet made a live call to
these services (real GOV.UK answers were saved and checked on 25 December 2026; no successful Ordnance Survey
answer has been seen). The guide for administrators is Help, UK Government Services.

### The church list and the Catholic calendar: web addresses your server must be able to reach

Only if an administrator switches one on. Both are asked over https, from the server:

- `orgmast.adventist.info` — the Adventist church's published list of its organisations (Admin, Integrations,
  Church list; Adventist churches).
- `litcal.johnromanodorazio.com` — the Liturgical Calendar API (Admin, Calendar, Catholic liturgical calendar).

Nothing about a person is sent. We found no terms of use for either service, and no installation has yet asked either
of them for real: both were built from answers saved on 26 December 2026. Both run from the existing "import outside
calendars" scheduled job; no new job or key is needed.

## What the installer leaves on the hosting account

| In `portal/` | What it is |
| --- | --- |
| `_auth_keys/auth_creds.php` | The database login. |
| `_auth_keys/enc.key` | The key file. Back it up with the database. |
| `_auth_keys/.installed` | The lock that stops the installer running again. |
| `_uploads/` | Everything people upload. |
| `_backups/` | The snapshots the portal takes of its database, by itself before an upgrade and whenever an administrator asks. |
| `.htaccess` in each of those three folders | Tells the web server to refuse every request for anything inside. A second lock, and only on a web server that obeys such files (see below). What really keeps these folders private is step 1. |
| `.channel` | One word saying which copy of the portal this is. Written by the installer from the package's own word, unless the file was already there. |

None of these is in a package, so unpacking a newer package never replaces them.

**Which web server you have.** The `.htaccess` files are obeyed by the web servers called Apache and LiteSpeed,
and ignored by the one called nginx. To see which yours is: sign in, open Admin, then Server Information, and
read the line "Web server". Your hosting company's help pages say it too.

## Upgrading to a newer package

An upgrade is: read the new version's notes, make a backup, unpack the new package over the old one, and open
the portal's Upgrade page once. Your database, your key file, your uploads, your backups and the file that says
which copy this is (`.channel`) stay as they are: no package holds any of them.

**Whether the portal closes during an upgrade depends on what the new version brings.**

- If it brings a **database upgrade**, everybody except a global administrator sees a holding page that says the
  portal is being upgraded. That begins when the new files are in place and ends when the Upgrade page's button
  has been pressed.
- If it brings **none**, the portal does not close and people can go on using it. The new version is still not
  recorded until you press **"Finish the upgrade"** on the Upgrade page, and until you do, the portal asks its
  database one small question on every request. So open the Upgrade page all the same.

A package that brings a database upgrade always carries a higher version number than the one you run, and that
is how the portal knows to close itself. **Test copies (pre-releases) are the exception:** they keep the same version
number from one to the next, so after unpacking one, always open the Upgrade page yourself. If step 10 below shows the same version as before while database
upgrades are listed as waiting, run them before anybody uses the portal: open Admin, then the "Open the Upgrade page" card, and press the
"Run … Pending Migration" button. The portal takes a safety copy of the database first.

The notes do not always say which it will be, so plan for the first: choose a quiet time, and do the steps from
"Unpack" to "Open the Upgrade page" in one sitting.

These steps are for a portal whose web folder is called `public_html`, as a package makes it. **If yours has
another name** (`httpdocs`, say, or `admin_html` from a package made before 16 December 2026), read "If your portal's web folder
has another name" below before you unpack: there is one more thing to do.

### Before you unpack anything

1. **Read the new version's notes first.** The short, plain notes are on the release's page and in the new zip, in
   `RELEASE-NOTES.md`. The full record is in `CHANGELOG.md` beside it: open the zip on your own computer and open
   that file with any text editor, such as Notepad. It is long, and the newest changes are at the top. Look for the entries whose headings mention **upgrading**. Some things have to be done
   **before** the new files are uploaded, and those entries are where they are written. For a portal installed
   before October 2026, read these five entries in full. Each is given here by words from its heading, so that
   the text editor's "Find" takes you to it:
   - **what somebody upgrading must know** (about secret settings). Its part 1, "What STARTS the moment the new
     files are uploaded", lists what begins working by itself (text messages, which cost money, among them) and
     what to switch off first if you do not want it yet. Its part 2, "What can STOP", says which scheduled job can
     stop, and how to put it right. Its part 3, "Back up the key file with the database", is why the two are
     backed up together.
   - **After upgrading: three things to do, and one thing to know**. The first of the three is to set the
     portal's web address, which closes a way of sending somebody a misleading password-reset link.
   - **what an administrator must do after upgrading** (about the mail queue). One scheduled job has to be added
     in the hosting panel, and the entry gives the line to add.
   - **Upgrading — nothing has to be done** (about the installer and the private folders).
   - **What an administrator must tell people after upgrading** (about backup codes for two-factor
     authentication). Everybody who switched it on before has no backup codes and must make a set.

   After the upgrade the same notes are in the portal itself, at Admin, Release Notes.
2. **Back up the database and the `_auth_keys` folder, together.** The database: your hosting panel has a backup
   or "Export" for it (often inside a tool called phpMyAdmin: open the database, choose "Export", keep the
   format "SQL", and press the button). Export the **whole** database, every table. The folder: download it with
   the file manager, as under "Straight afterwards" above. Keep the two side by side. If you can, download the
   `_uploads` folder as well (your organisation's logo is in `_uploads/brand/`; it is not in a database backup, so
   it has to be copied when the portal moves to another server). **Keep the zip of the version you are running now**, too: the way back, at the end
   of this guide, needs it.
3. **Look at the web folder's rules file, `portal/public_html/.htaccess`.** Unpacking replaces it with the
   package's own. Some hosting panels write lines of their own into that file, most often the lines that choose
   the PHP version. Open the file with View. The portal's own part begins with a line saying "Portal Front
   Controller" and ends with the line `</IfModule>` that follows "Header always unset Server". If there are
   lines before or after that part (a panel usually marks its own with comment lines that name it), copy them
   into a text file on your own computer.

### Unpack the new package over the old one

4. In the file manager, open the folder that holds `_core` and `public_html` (the one this guide calls `portal`)
   and upload the new zip into it.
5. Select the zip and choose **Extract**, into that same folder. When the file manager asks whether to
   **replace** or **overwrite** the files that are already there, say yes to all.
6. Look at what you have. If there is now a **new folder** inside `portal`, named after the zip, the file manager
   extracted into a folder of its own and **nothing has been upgraded**. Delete that new folder and extract
   again, choosing the option that extracts into the folder you are in.
7. Delete the zip from the hosting account.

Do not delete anything else first, and never delete or empty `_auth_keys`, `_uploads` or `_backups`.

What unpacking replaces: the portal's own files (`_apps`, `_core`, `_install`, `_lang`, `_libraries`, `_sql`,
`_vendor`, `public_html`) and the files beside them (`VERSION.txt`, `CHANGELOG.md`, `RELEASE-NOTES.md`,
`INSTALL.md`). That includes the web folder's rules file, `public_html/.htaccess` (step 3). What it cannot touch, because no package
holds them: `_auth_keys`, `_uploads`, `_backups`, the file `.channel`, anything of your own that you put inside
`public_html`, and everything in the database.

8. **Only if you copied lines at step 3:** put them back. Either choose the PHP version again in the hosting
   panel, which then writes its lines again by itself, or open `portal/public_html/.htaccess` and paste them
   where they were (before the portal's part, or after it) and save. Do this straight away: without the panel's
   PHP line the website may run an older PHP, and every page then answers with an error.

**If you upload the unpacked files by FTP instead of using Extract**, the upload takes minutes, not seconds,
and for that time some folders hold the new version and others the old. Choose a quiet time: a page opened in
those minutes can show an error. The folders may be uploaded in any order. While the files are arriving the
portal records nothing about the new version; if the new version brings a database upgrade, the holding page
goes up by itself on the first request after that file has arrived in `_sql`.

### If your portal's web folder has another name

A package's web folder is called `public_html`. If the folder your website is served from is called something else
(`httpdocs`, say, or `admin_html` from an older package), a package unpacked over it upgrades everything **except**
the web folder: a new folder `public_html` appears beside yours, and the folder your website really uses is left
as it was. Straight after step 7, before you open the Upgrade page:

1. Open the new folder `public_html`. With "show hidden files" switched on, select everything in it, including
   `.htaccess`.
2. **Copy** it all into your own web folder, and say yes when asked whether to replace what is there. (Step 3 above
   applies to your web folder's `.htaccess`: this replaces it.)
3. Delete the new folder `public_html`. Nothing uses it.

Keep your web folder's name. If it is `public_html_beta` or `public_html_dev` and there is no `.channel` file, that
name is what tells the portal which copy it is.

**If your file manager will not copy a folder over one that already exists**, turn it round and make the new
`public_html` the web folder:

1. If there is no file named `.channel` beside `_core` and this is a test copy, first create it: a plain text file
   holding the one word `beta`, `alpha` or `dev`. Without it a web folder called `public_html` is taken for the live
   portal, and a test copy would be open to anybody.
2. Copy anything of your own from the old web folder into `public_html` (for example a folder named `.well-known`,
   or a file some service asked you to put there to show the website is yours).
3. In the hosting panel, change the website's web directory to `portal/public_html`.
4. When the portal works at its address, delete the old web folder.

If your web folder is not beside `_core` at all, stop and ask whoever supports your portal.

### Open the Upgrade page

9. Open the portal's address followed by `/admin/upgrade`, for example
   `https://portal.example.org/admin/upgrade`. A global administrator's Admin page has a card headed "Upgrade" with
   the button "Open the Upgrade page"; or type the address. It asks you to sign in if you
   are not signed in; signing in still works while the holding page is up. Only a global administrator can open
   it.
10. Read **"Current Version"**. It shows the version of the files you have just unpacked and how many database
    upgrades are waiting. The line **"Which copy this is"** should say what it said before the upgrade. If it
    does not, the package did not change it (no package holds a `.channel` file): the line itself says what
    decided, which is the file `.channel`, the server's `PORTAL_ENV` setting, or the name of the web folder. Put
    that right before you go on.
11. What the page offers next depends on what it found:
    - **A card headed "Pending Migrations"** (a migration is one step of a database upgrade). Press its button,
      **"Run … Pending Migration"**, once, and wait. The portal first takes a snapshot of the database into
      `_backups`, then runs each step, and then shows a card headed **"Migration Results"** with a line for
      every step, each of which should say OK, and a green box saying **"The upgrade is finished"**. The portal
      is open again from that moment.
    - **A card headed "Finish the upgrade".** The new version brought no database upgrade, so the portal was
      never closed. The new version still has to be recorded, and only this button does that: press
      **"Finish the upgrade"**. It takes no snapshot, because no database upgrade runs. It does two things: it
      stores encrypted any saved password or key that was still kept as readable text (the secret itself stays
      the same, and the card in step 12 names each one), and it records the version. A green box then says
      **"The upgrade is finished"**. Until it is pressed the portal works, but asks its database one small
      question on every request; the health page (Admin, Maintenance, Health, the line "Migrations") says so
      until it is done.
    - **"Pending migrations: None — schema is up to date", and no button.** The upgrade is already finished:
      the files and the database are at the same version. There is nothing to press.
    - **A yellow box saying the portal "could not tell whether a database upgrade is waiting".** The box says
      why, and what to do about that cause. Most often the folder `_sql` did not arrive whole: unpack the
      package again and open the page again. If the box says the database's list of upgrades (the table
      `tblMigrations`) is missing, the page has made it again and offers a button under the box: press it. If it
      says that table is there but could not be read, there is no button: in the hosting panel, check that the
      portal's database user still has full rights to its database, or put the table back from a backup. The
      portal stays closed until it can tell.

    **Do not use Admin, Migrations for an upgrade.** The Admin dashboard's "Pending Migrations" card and its
    "Run Migrations" button lead there. While an upgrade is waiting, that page runs nothing and points you to
    the Upgrade page, because only the Upgrade page takes the snapshot first and records the new version
    afterwards.
12. Read the rest of the page. A card headed **"Stored secrets"** names any saved password or key it has just
    encrypted, and anything it could not. If a box says **"A missing safety file has been put back"**, one of the
    three private folders had lost the file that refuses every request, and the page has written it again. A
    rules file of your own in one of those folders is left as it is.

### Afterwards

13. Open the portal's address followed by `/health`. It should say `"status":"ok"` and the new version.
14. Do what the notes you read at step 1 asked for after the upgrade.
15. If a page looks wrong, reload it once while holding Shift: the browser may still be showing the old version's
    styles.

### If the upgrade goes wrong

Unpacking changes nothing in `_auth_keys`, `_uploads` or `_backups`, so there is a way back to the version you
had, with the database as it was when you backed it up. Take care with step 2 of it: it deletes folders, and it
must be these eight and no others.

1. **Copy out anything of your own that is inside `public_html`**, because the next step deletes that folder
   whole. If other websites of yours are served from folders inside it, stop and ask whoever supports your portal
   before you delete anything. Look for a folder named `.well-known` (hosting panels and security certificates put files there), for
   any file a service asked you to put there to show the website is yours, and for lines your hosting panel
   added to `public_html/.htaccess` (step 3 of the upgrade). Download them to your own computer.
2. In the file manager, inside `portal`, delete these eight folders, which every package brings whole: `_apps`,
   `_core`, `_install`, `_lang`, `_libraries`, `_sql`, `_vendor` and `public_html`. **Do not delete `_auth_keys`,
   `_uploads` or `_backups`**, nor the file `.channel`. They are yours, no package holds them, and nothing can
   bring them back.
3. Upload the **previous** package into `portal` and extract it there, as in steps 4 to 8 of the upgrade. Put
   back into `public_html` what you copied out at step 1.
4. Put back the database backup you made at step 2 of the upgrade. **Empty the database first, then import.**
   In phpMyAdmin: open the database, tick "Check all" under the list of tables, choose "Drop" in the list
   beside it, untick "Enable foreign key checks" on the page that asks you to confirm, and confirm. Then choose
   "Import" and give it your backup file. Why empty it first: an import into a database that still holds its
   tables either stops at once with the error `#1050 - Table 'tbl…' already exists` (nothing has been changed;
   empty the database and import again), or, if your backup was made with "Add DROP TABLE" switched on, puts
   your tables back and leaves behind the tables the newer version had added.
5. Open `/admin/upgrade`. It should show the previous version and no upgrade waiting.

The folders are deleted first because unpacking never **removes** a file. Left in place, the newer version's
database upgrade files would stay beside the older version's, and its Upgrade page would offer to run them. For
the same reason an ordinary upgrade leaves behind any file that the newer version no longer has. Two kinds of
left-behind file still matter: one in the web folder can be fetched by somebody who knows its old address, and
a numbered file in `_sql` is still read by the Upgrade page, which lists every numbered file it finds there.

Then tell whoever supports your portal what the Upgrade page said, word for word.

## Notes on upgrading over an older copy

- Older packages had a folder `admin/integrations/monitoring` and a file `robots.txt` in the web folder. Unpacking over them leaves both behind. The portal ignores them, so you do not need to do anything; you may delete them once the upgrade is done.
- If newer database upgrades are waiting, the portal closes by itself until a global administrator runs them on the Upgrade page, even when the version number has not changed.
- If you put **older** files over a database a newer package has already upgraded, nothing is run or recorded and the Upgrade page says so. Upload the newer package (or a later one) again. The portal is left open, but parts of it may not work meanwhile.
