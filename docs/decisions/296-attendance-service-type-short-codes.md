# D-296 · Attendance: a class shows its parent's short code, and every service type may have a short code

**Date:** 2026-12-22  
**Status:** in force

**Question:** in the Attendance list a class under a parent (for example Youth / Young Adult under Sabbath School) shows only its own name. How should the parent appear, and should service types have short codes?

**Answer:**
- A class shows the **parent's short code, a colon, then its own name**: `SS: Youth / Young Adult`. A type with grand-parents shows each ancestor's code in turn (`SS: Children: Primary`). The full path is always in the badge's hover text and its accessible name.
- **Every service type** (grand-parent, parent and child) can have a **short code** set by an administrator. **If none is entered, one is worked out from the name's initials** (for example Sabbath School becomes SS). A worked-out code is never stored, so renaming the type changes it, and an entered code always wins. Sabbath School ships with `SS` entered.
- An organisation that sets no codes loses nothing: the worked-out codes apply.

**Rules out:** showing only the class name; a code that cannot be changed; storing a worked-out code as if an administrator had chosen it.

**Where:** `tblAttendanceServiceTypes` (a short-code column, migration at build time), the Attendance list and Manage Types pages. Applied before the denominations build (D-294, D-295), which builds on it.
