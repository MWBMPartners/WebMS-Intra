-- =============================================================================
-- Migration 492: "Sign everybody out" and "Make everybody choose a new
--                password" (#582 items 1 and 2)
-- =============================================================================
-- What this adds:
--
--   tblLocalAccounts.mustChangePasswordAt   a UTC moment, empty to begin with.
--                               Set (for every row with a usable password) when
--                               a global administrator presses "Make everybody
--                               choose a new password"; a person who then types
--                               their old, correct password is told to choose a
--                               new one through "Forgot your password?" instead
--                               of being signed in. Cleared by
--                               Auth::setPassword() / setUnusablePassword()
--                               (the one writer of a password) and nowhere
--                               else. It never touches passwordHash, so the
--                               empty-string "unusable" marker (#728) is
--                               untouched, and people with a passkey, Microsoft
--                               or Google only have no row to mark.
--
--   two addresses               admin/maintenance/sign-everyone-out and
--                               admin/maintenance/force-new-passwords, both for
--                               a global administrator only (checked in the
--                               page itself).
--
-- HOW IT IS WRITTEN: information_schema + PREPARE, because MySQL 8 rejects
-- MariaDB's ADD COLUMN IF NOT EXISTS (see .claude/rules/database.md). The
-- column comment has NO apostrophes and is word for word the one in
-- full_schema.sql. SAFE TO RUN TWICE: the column is added only when absent;
-- routes and the migration record are upserts.
--
-- @link https://github.com/MWBMPartners/WebMS-Intra/issues/582
-- =============================================================================

SET @hasCol := (
    SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
    WHERE `TABLE_SCHEMA` = DATABASE()
      AND `TABLE_NAME`   = 'tblLocalAccounts'
      AND `COLUMN_NAME`  = 'mustChangePasswordAt'
);
SET @sql := IF(@hasCol = 0,
    'ALTER TABLE `tblLocalAccounts` ADD COLUMN `mustChangePasswordAt` DATETIME DEFAULT NULL COMMENT ''UTC moment an administrator asked everybody to choose a new password (#582). While set, a correct old password does not sign the person in; they are told to use Forgot your password. Set only by Auth::requireNewPasswordFromEveryone(), cleared only by Auth::setPassword() and setUnusablePassword().'' AFTER `lastLogin`',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/maintenance/sign-everyone-out',   'admin/maintenance/sign-everyone-out.php',   1),
    ('admin/maintenance/force-new-passwords', 'admin/maintenance/force-new-passwords.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('492_sign_out_and_force_password_pages.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
