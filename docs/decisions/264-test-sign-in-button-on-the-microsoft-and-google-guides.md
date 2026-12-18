# D-264 · A "Test sign-in" button on the Microsoft 365 and Google guides

**Date:** 2026-12-18  
**Status:** in force

**Question:** should an administrator be able to check a Microsoft 365 or Google set-up really works, from the guide page, before anybody relies on it?

**Answer:** the owner chose to bring it in (it had been built on a side branch). The button sits at the end of each step-by-step guide. It sends the administrator through the real provider sign-in and the sign-in callback ends the test once the provider's answer is checked: it signs nobody in, creates or links no account, and changes no role. A test is single use, lasts ten minutes, lives only in the administrator's own session, and is honoured only for the same signed-in administrator. For Microsoft it also says what the sign-in group list would decide for them. A failure comes back to the guide in the same plain words a failed sign-in uses.

**Rules out:** a separate "set up sign-in" page (the guides already carry the steps); showing or keeping group numbers; a test that ever signs in or writes to an account.

**Where:** `SsoSetupTest`, the two callbacks and `Auth::oauthError()` in `Auth.php`, `admin/integrations/sso-guide/test`, `templates/sso-test-panel.php`, migration 488; test `tools/sso-test-sign-in-selftest.php`.
