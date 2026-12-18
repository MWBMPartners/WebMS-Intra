# Notes: administrator help guides

- Ten new pages in web/_apps/help/ (admin-people-and-roles, admin-settings, admin-apps, admin-branding, admin-sign-in,
  admin-integrations, admin-api-and-alerts, admin-safety, admin-privacy, admin-running-the-portal), routes in migration
  440 and full_schema.sql (isProtected=1). Linked from help/index.php under "For administrators", which is drawn only for
  administrators. Each page also shows non-administrators a short "for administrators" message.
- admin.php: #settings shortened to a pointer (secret-settings paragraph and anchor kept), #site-branding points to Logos,
  a "new guides" card added. Rest not rewritten.
- The pages were generated from a script kept outside the repository; the PHP is the source of truth now.
- Not verified from code: exact button labels (Rotate, Revoke, Send again, import button), who may SAVE sign-in groups,
  directory sync and chat alerts (only isAdmin gates seen), whether the Zoom list shows refresh times, activity export
  button text, upgrade page behaviour for members, the Microsoft account-type tip, the erasure confirm flow, the full
  standard-role list (taken from Roles::STANDARD).
- Access: help guides are login-protected; older admin.php, calendar-imports and disaster-recovery were already open to any
  signed-in member and were left alone.
- UX ideas: a "Help for this page" link on every admin page pointing at its guide; a search box on the Help home; show
  "Locked for you" reasons inline with who to ask; a first-run checklist on the Admin page.
