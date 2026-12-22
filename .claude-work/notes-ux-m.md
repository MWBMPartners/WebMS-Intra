# Notes for #1263, member apps (M1-M12, M20), from the member-apps builder

RELEASE-NOTES.md (under "## Unreleased"):
- Prayer requests: a request sent to a leader for review now shows a thank-you on the list. Saving a request while signed in no longer fails with an error (a database column was being given the wrong kind of value).
- Prayer requests: error messages on the form are fixed wording chosen by the portal, never text taken from the address.
- The prayer-request list says "the anonymous request page" with a Copy link button instead of a raw path.
- Member directory: e-mail addresses and telephone numbers are links; a list cut at 200 members says so.
- My giving: statements for this year and last year; lists cut short say how many are shown.
- My pledges lists only pledges to the organisation you have open.
- Money boxes bring up the number keypad on phones. Required boxes carry one marker (red star, read out as "required") with a one-line key. Icon-only buttons are named for screen readers. Clearer empty states on Tasks and Photos. Sentence-case labels on the task form.

DEV_NOTES.md: save.php for prayer requests bound `status` as an integer ('iissssi' . 'i'); under strict mysqli ("Data truncated for column 'status'") every signed-in submission was a 500. Pinned by tools/member-ux-selftest.php (M1 fails on the old code). The test needs a second organisation row and is the only guard for M20.

FEATURES.md: nothing new.
