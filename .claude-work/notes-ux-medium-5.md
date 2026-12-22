# Notes — batch 5, "Lists and tasks" (#1263 M13 tasks, M14, M15)

Arm: ordinary (no personal data newly exposed; reads, plus one refused-save keep for tasks).  No migration.

## Release note (for RELEASE-NOTES.md, under "## Unreleased")
- Long lists no longer stop quietly. Announcements, prayer requests, praise, projects, recordings, service plans, payments and tasks now have page links, and the links keep your search and filters. Tasks can be filtered by status, priority, whose they are and a word in the title or description, and sorted by due date, priority or newest. If a task cannot be saved (no title, a reminder that is not a real date, an expired page), the words you typed are still there when you are sent back.

## What was built
- `web/_core/templates/pagination.php`: the ONE page list (keeps other GET values, `http_build_query`, one "…" per hidden run, own parameter name for a second list on a page).
- Counted-then-`LIMIT ? OFFSET ?` with the same WHERE, stable tie-break in each ORDER BY, page clamped to the last page, `is_string`/`ctype_digit` reading of `page`: announcements (15), prayer requests (my list 20 on `mypage`, feed 25 on `page`), praise 24, projects 24, recordings 50, service plans 25, payments 25, tasks 25. Event lists: none of these is an event list; the `#1024` order is untouched.
- Recordings: `q` now read through `ListSearch` (escaped `%`/`_`/`\`), `kind`/`topic` read as strings only.
- Tasks: GET filter form (status, priority, whose = given to me / made by me / everyone's for an administrator, search, order); `?all=1` still works for administrators; a member asking `scope=all` is treated as the default (still only their own).
- M13 tasks: `tasks/save.php` keeps the boxes with `FormKeep::keepNow('task', …)` on the three refusals (no title, unreal reminder, bad form token — the token refusal now goes back to `?edit=<id>`), `forgetNow` on success; `tasks/index.php` takes them once, only for the same `taskID`.
- **Decision, outside my plan file list:** `web/_core/FormKeep.php` FORMS gained `'task'` (members only, no visitor). D-277 limits saved DRAFTS (browser, `data-portal-draft`) to three forms and the task form has none; this is only the 15-minute server-session keep after a refusal that the plan's M13 asks for. `tools/form-keep-selftest.php` A18 updated to the three keys (`prayer`, `task`, `suggest-event`).
- `tools/audit-checks/check_pagination_one_ellipsis.py` now reads the template (must exist, must track `$inGap`) and requires each of the eight pages to read it.
- Test: `tools/lists-paging-selftest.php` (48 checks, port 9673, needs a `selftest_*` database).

## Workflow line to add (I may not edit workflows)
`portal-selftests.yml`: `php -d memory_limit=512M tools/lists-paging-selftest.php` beside the form-keep step; and a row in `tools/run-all-selftests.sh`: `lists-paging|tools/lists-paging-selftest.php|selftest_listspaging|`.

## Plants (each turned the named checks red, reverted byte-identically)
Template drops the kept values (A01, A03, C03, C21, D03, D09); tasks "given to me / made by me" filter switched off (C16); task search unescaped (C15); task save not keeping on an empty title (C31, C32).

## Limits, plainly
- Payments, service plans and tasks pages were driven as an administrator or member; the Dom\HTMLDocument sections of other tests could not run on PHP 8.3 here.
- Moving to another page after a task has been edited or completed in between can shift rows; paging is by position.
- Edit links on the tasks list do not carry the filters, so Cancel returns to the unfiltered list.
- The page's own flash printing is left for batch 8.
