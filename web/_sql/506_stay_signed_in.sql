-- Path: _sql/506_stay_signed_in.sql
-- Migration 506: stay signed in for a rolling number of days (D-286, D-289).
--   1. tblRememberedSignIn: one row per remembered browser. Only a hash of the secret is stored, no network address,
--      and the account's signInVersion is carried so anything that ends sessions ends these too.
--   2. The setting auth.staySignedIn.days, shipped 0 = OFF. 0 to 30; the installation's figure caps an organisation's.
--   (The route for "sign out everywhere else" is added with its page, in a later migration: a route pointing at a
--   file that does not exist yet fails check_route_targets.)
-- Safe to run twice: CREATE TABLE IF NOT EXISTS (a table, not a column or index), and every insert is
-- ON DUPLICATE KEY UPDATE. An installation that has chosen a number keeps it: only defaultValue is touched.

CREATE TABLE IF NOT EXISTS `tblRememberedSignIn` (
    `rememberedID`    INT          NOT NULL AUTO_INCREMENT,
    `userID`          INT          NOT NULL COMMENT 'Whose browser this is.',
    `selector`        CHAR(32)     NOT NULL COMMENT 'Finds the row: 32 hex characters, the first half of the cookie. It proves nothing by itself. Unique, and never empty, so the key really binds (#487).',
    `secretHash`      CHAR(64)     NOT NULL COMMENT 'SHA-256 of the CURRENT secret (the second half of the cookie). The secret itself is never stored, logged or shown.',
    `previousHash`    CHAR(64)     DEFAULT NULL COMMENT 'SHA-256 of the secret last PRESENTED before the current one was issued (see RememberedSignIn::verdict()). NULL until the first rotation.',
    `rotatedAtUtc`    DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC: when the current secret replaced the previous one. NULL until the first rotation.',
    `confirmedAtUtc`  DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC: when the browser first sent the CURRENT secret back. NULL = we do not know that the new cookie arrived.',
    `signInVersion`   BIGINT       NOT NULL COMMENT 'tblUsers.signInVersion as the sign-in saw it. A different number on the account ends this row at the next use, so everything that ends sessions ends every remembered browser too (D-286).',
    `twoStepPassed`   TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = that sign-in passed a two-factor code or was excused by a trusted device. A row with 0 is refused once the account needs two-factor.',
    `via`             VARCHAR(10)  NOT NULL COMMENT 'How the person signed in: password, microsoft, google or passkey.',
    `browserLabel`    VARCHAR(60)  DEFAULT NULL COMMENT 'A short label such as "Firefox on Windows" from a fixed list, never the raw browser text. Shown to the member on their account page. Personal data: emptied on erasure.',
    `createdAtUtc`    DATETIME     NOT NULL COMMENT 'A MOMENT IN UTC, from UTC_TIMESTAMP(): when the tick was acted on.',
    `lastUsedAtUtc`   DATETIME     NOT NULL COMMENT 'A MOMENT IN UTC, from UTC_TIMESTAMP(): the last visit that restored or extended this row. The period runs from here, so there is no separate expiry column.',
    PRIMARY KEY (`rememberedID`),
    UNIQUE KEY `uq_remembered_selector` (`selector`),
    KEY `idx_remembered_user` (`userID`, `lastUsedAtUtc`),
    CONSTRAINT `fk_remembered_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Browsers whose owner chose to stay signed in (D-286, D-289). Hash only, no network address. Written only through Portal\\Core\\RememberedSignIn.';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'auth.staySignedIn.days', '0', '0', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('506_stay_signed_in.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
