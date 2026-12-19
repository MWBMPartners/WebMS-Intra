-- =============================================================================
-- 491_encryption_key_page.sql
--
-- Changing the portal's encryption key (#582 item 3).
--
--   A. Two addresses for the page (admin/maintenance/encryption-key and its
--      /save), global administrators only (the page checks that itself).
--   B. Column comments on tblZoomAccount's two token columns, which are
--      sealed with the key but said so nowhere. The audit check
--      check_sealed_columns_listed.py reads these comments to be sure every
--      sealed column is in KeyRotation::SEALED_COLUMNS, so a column that
--      is sealed must say so. Definitions are unchanged, only the comment.
--
-- Safe to run more than once. No MariaDB-only DDL.
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/maintenance/encryption-key',      'admin/maintenance/encryption-key.php',      1),
    ('admin/maintenance/encryption-key/save', 'admin/maintenance/encryption-key-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

ALTER TABLE `tblZoomAccount`
    MODIFY COLUMN `refreshTokenEnc` TEXT NOT NULL COMMENT 'Sealed with the installation''s key (encrypt_setting()); re-sealed when the key is changed (KeyRotation)',
    MODIFY COLUMN `accessTokenEnc`  TEXT DEFAULT NULL COMMENT 'Sealed with the installation''s key (encrypt_setting()); re-sealed when the key is changed (KeyRotation)';

INSERT INTO `tblMigrations` (`filename`) VALUES ('491_encryption_key_page.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
