# D-231 · The local transcription route runs only whisper.cpp's `whisper-cli`

**Date:** 2026-12-06
**Status:** in force

**Question:** Which program may the "local" transcription route run on the server, and who may change that? (#1172: the saved path `/usr/local/bin/whisper` never worked, and any path an administrator typed was run as it stood.)

**Answer:** applied from the owner's principles, not asked. Only whisper.cpp's program, named exactly `whisper-cli`, is run. The portal follows the typed path to the real file and judges that file's name, so a shortcut named `whisper-cli` that points somewhere else is refused. A second setting names the model file (`ggml-<name>.bin`). Both are judged in one place (`Transcription::localSetup()`), when an administrator saves, when the page and the queue ask whether the route is ready, and again just before the program starts. Only a global administrator changes them, on Admin, Transcription; the general Settings page refuses both. The program's output goes in a private working folder that is removed afterwards, including when the run fails. The reason for the name rule: the bytes of a recording are chosen by an organisation administrator, so a setting that could name `/usr/bin/php` would run an upload as a script.

**Rules out:** accepting any name that begins "whisper"; supporting the openai-whisper command line (different arguments, downloads models, exits 0 on failure); running the typed path rather than the real one; building a shell command string; leaving temporary output in the system's temporary folder; letting the general Settings page change the program.

**Where:** issue #1172; `web/_core/Transcription.php`, `web/_apps/admin/transcription/save.php`, migration 307.

**Supersedes:** nothing.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
