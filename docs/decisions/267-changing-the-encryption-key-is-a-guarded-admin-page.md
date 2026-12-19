# D-267 · Changing the encryption key is a guarded administrator page

**Date:** 2026-12-19  
**Status:** in force

**Question:** how should the portal change `enc.key` and re-seal what it protects (#582 item 3)?

**Answer:** the owner chose, in answer to questions put to them: A global administrator page does it. Before it starts: a typed phrase checked on the server, a fresh sign-in just before, and an automatic database backup (the change is refused if the backup fails). The portal makes the new random key itself and shows only a fingerprint. The old key goes to a protected retired-keys file so older backups stay readable and can be deleted later on purpose. The remembered home-position cache is emptied (its fingerprints change). The change is refused while rows a restore could not put back are waiting. There is no swap-back button: the way back is the safety backup plus the retired key.

**Rules out:** a pasted key; keeping no old key; re-sealing inside the held-rows table; a swap-back button.

**Where:** `KeyRotation`, `SecretSettings` key ring, `admin/maintenance/encryption-key`; design in `.claude-work/design-key-rotation.md`; issue #582.
