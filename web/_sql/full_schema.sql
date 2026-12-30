-- =============================================================================
-- WebMS Intra — Full Database Schema
-- =============================================================================
-- Consolidated schema for fresh installs or safe re-runs on existing databases.
--
-- Safety guarantees:
--   • CREATE TABLE IF NOT EXISTS  — skips tables that already exist
--   • INSERT ... ON DUPLICATE KEY — preserves existing settings & route values
--   • No table is ever dropped or emptied. A FEW STORED ROWS ARE CHANGED OR
--     REMOVED, each explained where it stands. This line used to read "No
--     DROP, TRUNCATE, or DELETE — existing data is never removed", which was
--     untrue. Run over an existing database, this file:
--       - removes seeded rows that should not be there: surplus copies of
--         portal-wide settings, four settings for API actions that have no
--         handler, the old `portal.version` setting, the old `email.provider`
--         and `email.from` settings, the `widget` address, and — since #493
--         P4b, migration 264 — the old countdown widget's two addresses and the
--         `widget` address again. Deliberately NO count here: it said "four"
--         and then "seven" and was wrong both times (it missed the e-mail
--         settings). Count them from the file instead:
--         grep -c '^DELETE' web/_sql/full_schema.sql
--       - marks the built-in roles as built-in and fills in a description
--         where one is empty (one UPDATE);
--       - empties an attendance session's pointer to an event that no longer
--         exists (one UPDATE, in the "from 210_upgrade_gaps.sql" block at the
--         very end).
--   • FK ordering respected       — parent tables created before children
--
-- After running, all individual migrations through the highest-numbered file
-- present in web/_sql/ are marked as executed in tblMigrations so the
-- web-based Migrator won't re-run them.
--
-- Covers EVERY migration file in web/_sql/ (DDL + settings/routes seeds +
-- tblMigrations marks) — deliberately not stated as a number. It said
-- "000-187" while it covered through 210 (#594 item 5), and by 4 November 2026
-- it said "000-223" while covering through 247: a number here goes stale
-- silently, because nothing reads a comment. Measured that day, on a real
-- MySQL 8.0.36: a fresh load writes 244 marks for the 244 files on disk, with
-- none missing.
--
-- To count it yourself rather than trust this line:
--   ls web/_sql/ | grep -cE '^[0-9]{3}_'
--   SELECT COUNT(*) FROM tblMigrations;        -- after a fresh load
--
-- When you add a new migration, port its DDL/seeds into the appropriate
-- section here AND add its filename to the seed block at the end of this file.
-- CI enforces this via tools/audit-checks/check_schema_seed_parity.py
-- (#364 / #194) — and READ its output as well as its exit code: it names a
-- missing migration mark while exiting 0, which is how migration 223 nearly
-- shipped unrecorded (#647).
-- =============================================================================
-- @package   Portal\Database
-- @author    MWBM Partners Ltd (t/a MWservices)
-- @copyright 2025-2026 MWBM Partners Ltd (t/a MWservices)
-- @license   All Rights Reserved
-- @version   1.4.0
-- =============================================================================


-- #############################################################################
-- SECTION 1: CORE PLATFORM TABLES (no foreign keys)
-- #############################################################################

-- -----------------------------------------------------------------------------
-- 📋 tblMigrations — tracks which SQL migration files have been executed
-- (from migration 000)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblMigrations` (
    `migrationID`   INT          NOT NULL AUTO_INCREMENT COMMENT 'Unique migration record identifier',
    `filename`      VARCHAR(255) NOT NULL                COMMENT 'Name of the SQL migration file executed',
    `executedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Timestamp when migration was run',
    `executedByID`  INT          DEFAULT NULL             COMMENT 'UserID of the admin who triggered this migration',
    PRIMARY KEY (`migrationID`),
    UNIQUE KEY `uq_filename` (`filename`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Tracks executed SQL migrations to prevent re-running.';


-- -----------------------------------------------------------------------------
-- 🌐 tblSites — multi-site definitions (from migration 015)
-- Each row represents a portal site/division.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblSites` (
    `siteID`        INT          NOT NULL AUTO_INCREMENT,
    `siteName`      VARCHAR(255) COLLATE utf8mb4_general_ci NOT NULL
                    COMMENT 'Human-readable site name',
    `siteKey`       VARCHAR(50)  COLLATE utf8mb4_general_ci NOT NULL
                    COMMENT 'Machine-readable slug (e.g. cambridge, leeds)',
    `hostPattern`   VARCHAR(255) COLLATE utf8mb4_general_ci DEFAULT NULL
                    COMMENT 'Hostname for subdomain detection',
    `logoPath`      VARCHAR(500) COLLATE utf8mb4_general_ci DEFAULT '/assets/images/logo.svg'
                    COMMENT 'Path to site-specific logo image',
    `logoDarkPath`   VARCHAR(500)    NULL     DEFAULT NULL COMMENT 'Optional uploaded logo for dark backgrounds. NULL = the ordinary logo is shown on a light backing in dark mode.',
    `headerLogoOnly` TINYINT(1)  NOT NULL DEFAULT 0
                    COMMENT '1 = the top of every page shows the logo without the organisation name. Only while a logo of its own is set.',
    `faviconPath`   VARCHAR(500) COLLATE utf8mb4_general_ci DEFAULT NULL
                    COMMENT 'Path or URL to per-site favicon; NULL falls back to default',
    `primaryColor`  VARCHAR(7)   COLLATE utf8mb4_general_ci DEFAULT '#5e6ad2'
                    COMMENT 'Hex colour for site branding (default: Linear-style indigo)',
    `copyrightOrg`  VARCHAR(255) COLLATE utf8mb4_general_ci DEFAULT NULL
                    COMMENT 'Copyright holder name for footer',
    -- 🕰️ The ONE place an organisation's zone is kept (#604, migration 217).
    -- It used to be kept here AND in a `site.timezone` setting, and the two
    -- could differ. Only Portal\Core\Site::timezone() reads it.
    `timezone`      VARCHAR(50)  COLLATE utf8mb4_general_ci DEFAULT 'UTC'
                    COMMENT 'The time zone of this organisation: an IANA name. The ONE place it is kept (#604), set at Admin, Organisations. Read only through Site::timezone(), which answers UTC for text that is not a zone name.',
    `isActive`      TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`siteID`),
    UNIQUE KEY `uq_site_key` (`siteKey`),
    -- No two organisations may share an address (#502, migration 212). Any
    -- number of organisations may have NO address: a unique key allows many
    -- NULLs. Migration 212 adds this key to an existing database only when no
    -- address is held twice there.
    UNIQUE KEY `uq_site_host` (`hostPattern`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Multi-site definitions. Each row represents a portal site/division.';


-- -----------------------------------------------------------------------------
-- ⚙️ tblSettings — dot-notation key/value configuration store
-- isSensitive=1 values are encrypted with libsodium at rest
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblSettings` (
    `settingID`    INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          DEFAULT NULL
                   COMMENT 'FK → tblSites. NULL = global default, specific siteID = per-site override',
    `settingKey`   VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL
                   COMMENT 'Setting name with period-separated hierarchy (e.g. auth.ms365.clientID)',
    `settingValue` MEDIUMTEXT   CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
                   COMMENT 'Current value for this setting',
    `updatedAt`    DATETIME     DEFAULT CURRENT_TIMESTAMP
                   COMMENT 'Timestamp of when setting was last updated',
    `isSensitive`  TINYINT(1)   NOT NULL DEFAULT 0
                   COMMENT 'Boolean: if 1, value is encrypted at rest',
    `defaultValue` MEDIUMTEXT   CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
                   COMMENT 'Optional default value for this setting',
    `siteScope`    INT AS (COALESCE(`siteID`, -1)) VIRTUAL
                   COMMENT 'Worked out by the database: the site number, or -1 when the setting applies to every site. Exists so uq_setting_key_scope below can cover portal-wide settings, which siteID alone cannot because MySQL never treats one empty value as equal to another. VIRTUAL not STORED: MySQL forbids a cascading foreign key on the base column of a STORED derived column, and siteID has one. See migration 187.',
    PRIMARY KEY (`settingID`),
    UNIQUE KEY `uq_setting_key_site` (`settingKey`, `siteID`),
    UNIQUE KEY `uq_setting_key_scope` (`settingKey`, `siteScope`),
    KEY `idx_settings_site` (`siteID`),
    CONSTRAINT `fk_settings_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- -----------------------------------------------------------------------------
-- 🗺️ tblRoutes — clean-URL routing (routeKey → targetFile)
-- Used by core/Router.php to map request paths to app PHP files
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblRoutes` (
    `routeID`     INT          NOT NULL AUTO_INCREMENT,
    `routeKey`    VARCHAR(100) COLLATE utf8mb4_general_ci NOT NULL
                  COMMENT 'Clean URL path (e.g. expenses/submit)',
    `targetFile`  VARCHAR(255) COLLATE utf8mb4_general_ci NOT NULL
                  COMMENT 'Relative path to PHP file inside apps/ directory',
    `isProtected` TINYINT(1)   DEFAULT 1
                  COMMENT '1 = requires authentication, 0 = public',
    `lastUpdated` DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`routeID`),
    UNIQUE KEY `uq_routeKey` (`routeKey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- -----------------------------------------------------------------------------
-- 🏷️ tblRoles — role definitions, ONE LIST PER ORGANISATION (#516)
-- -----------------------------------------------------------------------------
-- `siteID` defaults to 1 ONLY so the six older seed blocks further down this
-- file (each written before this column existed, and each inserting only
-- `roleKey`/`roleName`) land on organisation 1 — the portal's own first
-- organisation, never a customer's address. Every write in the #516 build
-- itself (`Roles::seedStandardSet()`, `admin/roles/save.php`) sets `siteID`
-- explicitly, so nothing relies on that default beyond this file's own
-- fold-in block further down (see "from 202_roles_per_organisation.sql").
-- See migration 202's header for the full story of why roles moved from a
-- portal-wide list to one list per organisation.
CREATE TABLE IF NOT EXISTS `tblRoles` (
    `roleID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL DEFAULT 1
                  COMMENT 'Which organisation this role belongs to (#516)',
    `roleKey`     VARCHAR(50)  COLLATE utf8mb4_general_ci NOT NULL
                  COMMENT 'Fixed machine-readable role identifier — what App::hasRole() and every workflow/report gate compares against. Never changes after creation.',
    `roleName`    VARCHAR(100) COLLATE utf8mb4_general_ci NOT NULL
                  COMMENT 'Human-readable role label — what a person sees. An organisation may rename this freely.',
    `description` VARCHAR(255) COLLATE utf8mb4_general_ci DEFAULT NULL
                  COMMENT 'One sentence shown under the label on the members page and Admin -> Roles',
    `isStandard`  TINYINT(1)   NOT NULL DEFAULT 0
                  COMMENT '1 = one of the fourteen roles every organisation starts with; can be renamed but never deleted',
    PRIMARY KEY (`roleID`),
    UNIQUE KEY `uq_roles_site_key` (`siteID`,`roleKey`),
    -- 🔒 idx_roles_id_site is a UNIQUE key, not an ordinary one, since
    -- 24 September 2026 (#552). MySQL 8.4 turns on a rule of its own
    -- (called restrict_fk_on_non_standard_key) that refuses to create a
    -- foreign key unless it points at the referenced table's PRIMARY KEY
    -- or a UNIQUE KEY covering exactly the columns it points at, in the
    -- same order. tblUserRoles.fk_user_role_role_site points at
    -- (roleID, siteID), so on MySQL 8.4 this index has to be unique or
    -- that link cannot be created at all (it fails with ERROR 6125).
    -- Making it unique cannot break any real data: roleID is already this
    -- table's own PRIMARY KEY, so no two rows can ever share one anyway —
    -- adding siteID after it changes nothing about which (roleID, siteID)
    -- pairs already exist, it only adds a rule the data already obeys.
    -- Before 24 September 2026 this was an ordinary (non-unique) KEY,
    -- which MySQL 8.0 accepts but 8.4 refuses. The same reasoning, word
    -- for word, is why tblGroups.idx_groups_id_site and
    -- tblDepts.idx_depts_id_site below are UNIQUE keys too — see their
    -- shorter comments, which point back here rather than repeat this.
    UNIQUE KEY `idx_roles_id_site` (`roleID`,`siteID`),
    CONSTRAINT `fk_roles_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- -----------------------------------------------------------------------------
-- 👥 tblGroups — user groups: committees and working groups OF ONE
--    ORGANISATION (#517)
-- -----------------------------------------------------------------------------
-- Before #517 this table had no organisation column, so a group made in one
-- organisation was visible, and usable as a workflow approver or an asset
-- owner, in every organisation on the portal. It is no longer portal-wide
-- "reference data": every group belongs to exactly one organisation
-- (`siteID`, required, never NULL for "all"), and is managed by that
-- organisation's administrators at /admin/groups.
--
-- `isActive` is the "retire" switch: a retired group keeps its history and
-- its members' rows, but matches NOBODY anywhere — workflow steps, asset
-- ownership and the #514 shared-calendar audience all require
-- `isActive = 1`. Home groups and classes with meeting rolls are a
-- different thing: the Small Groups app (tblSmallGroup*).
--
-- `siteID` has no default on purpose: nothing in any migration or seed
-- inserts a group, and every write in the code (Portal\Core\UserGroups and
-- the "awaiting placement" page) sets it explicitly. `idx_groups_id_site`
-- is required, not optional, and — since 24 September 2026 (#552) — must be
-- UNIQUE, not merely present: the composite foreign key
-- `fk_user_group_group_site` on tblUserGroups points at (groupID, siteID);
-- InnoDB needs those columns to lead an index at all, and MySQL 8.4 refuses
-- to create the foreign key unless that index is also a PRIMARY or UNIQUE
-- key on exactly those columns (see the comment on the index itself,
-- below, and on tblRoles.idx_roles_id_site above, for the full story).
CREATE TABLE IF NOT EXISTS `tblGroups` (
    `groupID`         INT          NOT NULL AUTO_INCREMENT,
    `siteID`          INT          NOT NULL COMMENT 'The organisation this group belongs to (#517)',
    `groupName`       VARCHAR(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
    `description`     TEXT         COLLATE utf8mb4_general_ci,
    `isActive`        TINYINT(1)   NOT NULL DEFAULT 1
                      COMMENT '1 = in use; 0 = retired (kept for history, matches nobody) (#517)',
    `dateAdded`       TIMESTAMP    NULL DEFAULT CURRENT_TIMESTAMP,
    `dateLastUpdated` TIMESTAMP    NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`groupID`),
    KEY `idx_groups_site` (`siteID`),
    -- 🔒 UNIQUE since 24 September 2026 (#552), because MySQL 8.4 refuses a
    -- foreign key that does not point at a PRIMARY or UNIQUE key on exactly
    -- its own columns (fk_user_group_group_site on tblUserGroups points
    -- here). Cannot fail on real data: groupID is already this table's
    -- PRIMARY KEY. Full reasoning is on tblRoles.idx_roles_id_site above.
    UNIQUE KEY `idx_groups_id_site` (`groupID`,`siteID`),
    CONSTRAINT `fk_groups_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- -----------------------------------------------------------------------------
-- 🏢 tblDepts — departments
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblDepts` (
    `deptID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`   INT          NOT NULL DEFAULT 1 COMMENT 'FK → tblSites.siteID',
    `deptName` VARCHAR(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
    `deptCode` VARCHAR(50)  COLLATE utf8mb4_general_ci DEFAULT NULL,
    `isActive` TINYINT(1)   DEFAULT 1,
    PRIMARY KEY (`deptID`),
    KEY `idx_depts_site` (`siteID`),
    -- #517: the composite foreign key `fk_user_dept_dept_site` on
    -- tblUserDepts points at (deptID, siteID), and InnoDB needs those
    -- columns to lead an index (without it: ERROR 1822 Missing index).
    -- 🔒 UNIQUE since 24 September 2026 (#552), because MySQL 8.4 refuses a
    -- foreign key that does not point at a PRIMARY or UNIQUE key on exactly
    -- its own columns. Cannot fail on real data: deptID is already this
    -- table's PRIMARY KEY. Full reasoning is on tblRoles.idx_roles_id_site
    -- above, near the top of this file.
    UNIQUE KEY `idx_depts_id_site` (`deptID`,`siteID`),
    CONSTRAINT `fk_depts_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- #############################################################################
-- SECTION 2: USER TABLES
-- #############################################################################

-- -----------------------------------------------------------------------------
-- 👤 tblUsers — core user accounts
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblUsers` (
    `userID`       INT          NOT NULL AUTO_INCREMENT,
    `fullName`     VARCHAR(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
    `emailAddress` VARCHAR(255) COLLATE utf8mb4_general_ci NOT NULL,
    `phoneNumber`  VARCHAR(50)  COLLATE utf8mb4_general_ci DEFAULT NULL,
    `avatarPath`   VARCHAR(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
    -- Empty means the member has never chosen a language, so the browser's own
    -- Accept-Language request decides (#763, D-060). It used to default to 'en',
    -- which is indistinguishable from choosing English and would have pinned every
    -- existing member to English the day the column started being obeyed.
    `locale`       VARCHAR(10)  COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'The language this member chose. NULL means they have not chosen, so Accept-Language decides (#763).',
    `isActive`     TINYINT(1)   DEFAULT 1,
    `isAdmin`      TINYINT(1)   DEFAULT 0,
    `isRootAdmin`  TINYINT(1)   DEFAULT 0,
    `notifyPrefs`  JSON         DEFAULT NULL COMMENT 'User notification preferences (JSON: {emailDigest, expenseUpdates, eventReminders})',
    `totpSecret`   VARCHAR(255) DEFAULT NULL COMMENT 'Encrypted TOTP shared secret (libsodium via encrypt_setting(); widened 64→255 in migration 165)',
    `totpEnabled`  TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'TOTP 2FA enabled flag (from migration 032)',
    `totpLastStep` BIGINT UNSIGNED DEFAULT NULL COMMENT 'The 30-second step of the last authenticator code accepted; a code of this step or earlier is refused, so one code works once (#624). NULL = none used yet',
    `calendarToken` VARCHAR(64) DEFAULT NULL COMMENT 'iCal feed token (from migration 080)',
    -- 🕯️ Sabbath quiet-hours per-user override (from migration 070 / #231)
    `sabbathHonour` ENUM('inherit','on','off') NOT NULL DEFAULT 'inherit' COMMENT 'Per-user Sabbath quiet-hours preference (#231)',
    -- 📇 Member Directory profile fields (from migration 079 / #261)
    `displayBio`     TEXT         DEFAULT NULL COMMENT 'Markdown bio (#261)',
    `displayPhoto`   VARCHAR(500) DEFAULT NULL COMMENT 'Path under _uploads/ to profile photo',
    `displayPhone`   VARCHAR(50)  DEFAULT NULL,
    `displayAddress` VARCHAR(500) DEFAULT NULL,
    -- 📍 Member home coordinates + what3words (from migration 181 / #456
    -- Chunk B) — PRIVATE by default; NEVER auto-geocoded (no geocodedAt/
    -- geocodeSource pair — set only by the member's own explicit "Look up
    -- coordinates" action or hand entry, see directory/me.php).
    `latitude`    DECIMAL(10,7) DEFAULT NULL COMMENT 'Member home coordinates — PRIVATE by default; see visibilityCoords (migration 181)',
    `longitude`   DECIMAL(10,7) DEFAULT NULL,
    `what3words`  VARCHAR(100)  DEFAULT NULL COMMENT 'what3words address',
    -- 🔒 Per-field directory visibility (from migration 079 / #261)
    `visibilityName`    ENUM('private','team','members','public') NOT NULL DEFAULT 'members',
    `visibilityRoles`   ENUM('private','team','members','public') NOT NULL DEFAULT 'members',
    `visibilityEmail`   ENUM('private','team','members','public') NOT NULL DEFAULT 'private',
    `visibilityPhone`   ENUM('private','team','members','public') NOT NULL DEFAULT 'private',
    `visibilityAddress` ENUM('private','team','members','public') NOT NULL DEFAULT 'private',
    -- 🔒 Coordinate visibility — INDEPENDENT of visibilityAddress; consent
    -- for address text never implies consent for a map pin (migration 181
    -- / #456 Chunk B).
    `visibilityCoords`  ENUM('private','team','members','public') NOT NULL DEFAULT 'private' COMMENT 'Coordinate visibility — INDEPENDENT of visibilityAddress; consent for address text never implies consent for a map pin (migration 181)',
    `visibilityBio`     ENUM('private','team','members','public') NOT NULL DEFAULT 'members',
    `visibilityPhoto`   ENUM('private','team','members','public') NOT NULL DEFAULT 'private',
    `createdAt`    DATETIME     DEFAULT CURRENT_TIMESTAMP,
    -- 🔐 Since migration 270 (#598, D-104, D-108): a password reset, change or
    -- administrator's new password signs the person out of every OTHER
    -- browser. Each session carries the number it signed in under, read in
    -- the same statement as the password; Auth::endSessionOfInactiveAccount()
    -- ends one carrying any other number. A number, not a time: see the migration.
    `signInVersion` BIGINT NOT NULL DEFAULT 0 COMMENT 'Goes up by a RANDOM amount every time the password is reset, changed or set by an administrator (#598, D-104, D-108), so a number never comes back after a restore. A browser session carrying any other number is ended on its next request. Written only by Auth::endOtherSessionsOf() and, for every account at once at the end of a whole-database restore (#1137), Auth::endEverySessionAfterRestore().',
    `signInChangedByOtherAtUtc` DATETIME DEFAULT NULL COMMENT 'A MOMENT IN UTC: when somebody OTHER than this account last chose its way in - set its password (Auth::storeHash) or changed its e-mail address (admin users page). Never cleared by the account itself. A merge refuses an agreement from an account whose way in was changed by somebody else recently (#1064, D-190)',
    `earlierEmails` MEDIUMTEXT DEFAULT NULL COMMENT 'Every e-mail address this account has held before its current one, as a JSON list, oldest first, appended on every change by anybody (AccountMerge::rememberReplacedAddressSql). A merge request start notice is sent to each, so a person whose address somebody else replaced is still told (#1064, D-200). MEDIUMTEXT so no number of changes can fill it. Emptied by an erasure when the request closes (GdprEraser::closeRequest)',
    PRIMARY KEY (`userID`),
    UNIQUE KEY `emailAddress` (`emailAddress`),
    KEY `idx_user_calendar_token` (`calendarToken`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- -----------------------------------------------------------------------------
-- 🔗 tblUserSites — user-to-site assignments with site-level role flags
-- (from migration 015)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblUserSites` (
    `userSiteID`      INT        NOT NULL AUTO_INCREMENT,
    `userID`          INT        NOT NULL COMMENT 'FK → tblUsers.userID',
    `siteID`          INT        NOT NULL COMMENT 'FK → tblSites.siteID',
    `isSiteAdmin`     TINYINT(1) NOT NULL DEFAULT 0
                      COMMENT 'Can manage users/settings/data for this site',
    `isSiteRootAdmin` TINYINT(1) NOT NULL DEFAULT 0
                      COMMENT 'Full control within this site, can assign site admins',
    `isActive`        TINYINT(1) NOT NULL DEFAULT 1,
    `joinedAt`        DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `leftAtUtc`       DATETIME   NULL DEFAULT NULL COMMENT 'A MOMENT IN UTC: when this membership was last switched off (isActive set to 0). Written only through the Memberships class: offboarding stamps it, a rehire empties it. Empty on a switched-on membership, and on one switched off before migration 305 or put back from a backup taken before it: nobody knows when, and no date is guessed (D-211). The consent records of a member who has left are deleted the privacy data-retention period after it (D-166, #934)',
    PRIMARY KEY (`userSiteID`),
    UNIQUE KEY `uq_user_site` (`userID`, `siteID`),
    KEY `idx_us_site` (`siteID`),
    CONSTRAINT `fk_us_user` FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_us_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Maps users to sites with per-site admin role flags (4-tier hierarchy).';


-- 🖼️ tblSiteLogos — an organisation's uploaded logos (migration 350)
CREATE TABLE IF NOT EXISTS `tblSiteLogos` (
    `siteLogoID`    INT         NOT NULL AUTO_INCREMENT,
    `siteID`        INT         NOT NULL COMMENT 'FK → tblSites.siteID',
    `shape`         VARCHAR(10) NOT NULL COMMENT 'square | wide | signin',
    `mode`          VARCHAR(10) NOT NULL COMMENT 'normal | dark | cb | still',
    `fileName`      VARCHAR(64) NOT NULL COMMENT 'Stored name in _uploads/brand: 32 hex characters and an extension',
    `isAnimated`    TINYINT(1)  NOT NULL DEFAULT 0 COMMENT '1 = animated SVG or APNG',
    `stillFileName` VARCHAR(64) NULL DEFAULT NULL COMMENT 'For an APNG: the still picture made from it at upload. NULL otherwise',
    `updatedAt`     DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`siteLogoID`),
    UNIQUE KEY `uq_sitelogo` (`siteID`, `shape`, `mode`),
    KEY `idx_sitelogo_file` (`fileName`),
    CONSTRAINT `fk_sitelogo_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='An organisation''s uploaded logos, one row per shape and mode.';


-- -----------------------------------------------------------------------------
-- 🔑 tblLocalAccounts — local username/password credentials
-- Linked 1:1 with tblUsers for local authentication
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblLocalAccounts` (
    `localID`      INT          NOT NULL AUTO_INCREMENT,
    `userID`       INT          NOT NULL,
    `username`     VARCHAR(50)  COLLATE utf8mb4_general_ci NOT NULL,
    `passwordHash` VARCHAR(255) COLLATE utf8mb4_general_ci NOT NULL
                   COMMENT 'bcrypt hash via password_hash()',
    `isVerified`   TINYINT(1)   NOT NULL DEFAULT 0
                   COMMENT 'Whether the email was verified before activation. Admins created via the installer are auto-verified (=1).',
    `lastLogin`    DATETIME     DEFAULT NULL,
    `mustChangePasswordAt` DATETIME DEFAULT NULL COMMENT 'UTC moment an administrator asked everybody to choose a new password (#582). While set, a correct old password does not sign the person in; they are told to use Forgot your password. Set only by Auth::requireNewPasswordFromEveryone(), cleared only by Auth::setPassword() and setUnusablePassword().',
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`localID`),
    UNIQUE KEY `username` (`username`),
    KEY `userID` (`userID`),
    CONSTRAINT `tblLocalAccounts_ibfk_1` FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- -----------------------------------------------------------------------------
-- 🔓 tblPasswordResets — time-limited password-reset tokens
-- (from migration 006)
-- Plaintext token is emailed; only its SHA-256 hash is stored here
-- See: https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblPasswordResets` (
    `resetID`   INT          NOT NULL AUTO_INCREMENT,
    `userID`    INT          NOT NULL COMMENT 'FK → tblUsers.userID',
    `tokenHash` VARCHAR(255) NOT NULL COMMENT 'SHA-256 hash of the plaintext reset token',
    `expiresAt` DATETIME     NOT NULL COMMENT 'Token expiry timestamp',
    `usedAt`    DATETIME     DEFAULT NULL COMMENT 'NULL until the token is consumed',
    `createdAt` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `createdIP` VARCHAR(100) DEFAULT NULL COMMENT 'IP address that requested the reset',
    PRIMARY KEY (`resetID`),
    KEY `idx_resets_user`    (`userID`),
    KEY `idx_resets_token`   (`tokenHash`),
    KEY `idx_resets_expires` (`expiresAt`),
    CONSTRAINT `fk_resets_user` FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Time-limited password-reset tokens for local accounts.';


-- -----------------------------------------------------------------------------
-- 🔗 tblLinkedAccounts — external identity provider links per user
-- (from migration 011)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblLinkedAccounts` (
    `linkID`       INT          NOT NULL AUTO_INCREMENT COMMENT 'Unique link record identifier',
    `userID`       INT          NOT NULL                COMMENT 'FK to tblUsers.userID',
    `provider`     VARCHAR(50)  NOT NULL                COMMENT 'Identity provider: ms365, google, local',
    `providerSub`  VARCHAR(255) NOT NULL                COMMENT 'Provider-specific unique subject/ID',
    `providerEmail` VARCHAR(255) DEFAULT NULL           COMMENT 'Email address from the provider (for display)',
    `linkedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When this link was created',
    PRIMARY KEY (`linkID`),
    UNIQUE KEY `uq_provider_sub` (`provider`, `providerSub`),
    KEY `idx_user` (`userID`),
    CONSTRAINT `tblLinkedAccounts_ibfk_1` FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Maps users to external identity providers for SSO login.';


-- -----------------------------------------------------------------------------
-- 🔐 tblWebAuthnCredentials — WebAuthn/PassKey credentials
-- (from migration 011)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblWebAuthnCredentials` (
    `credID`        INT            NOT NULL AUTO_INCREMENT COMMENT 'Internal DB identifier',
    `userID`        INT            NOT NULL                COMMENT 'FK to tblUsers.userID',
    `credentialID`  TEXT           NOT NULL                COMMENT 'Base64url-encoded credential ID from authenticator',
    `publicKey`     TEXT           NOT NULL                COMMENT 'Base64url-encoded COSE public key',
    `signCount`     INT UNSIGNED   NOT NULL DEFAULT 0      COMMENT 'Signature counter for clone detection',
    `friendlyName`  VARCHAR(100)   DEFAULT NULL            COMMENT 'User-chosen label (e.g. "YubiKey 5C")',
    `aaguid`        VARCHAR(36)    DEFAULT NULL            COMMENT 'Authenticator Attestation GUID (identifies key model)',
    `transports`    VARCHAR(255)   DEFAULT NULL            COMMENT 'Comma-separated transport hints: usb,nfc,ble,internal',
    `createdAt`     DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When credential was registered',
    `lastUsedAt`    DATETIME       DEFAULT NULL            COMMENT 'Last successful authentication with this key',
    PRIMARY KEY (`credID`),
    KEY `idx_user` (`userID`),
    CONSTRAINT `tblWebAuthnCredentials_ibfk_1` FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='WebAuthn/PassKey credentials for passwordless authentication.';


-- -----------------------------------------------------------------------------
-- 🏷️ tblUserRoles — who holds which role, IN WHICH ORGANISATION (#516)
-- -----------------------------------------------------------------------------
-- `siteID` is required (never NULL) — holding a role always means holding it
-- in ONE specific organisation. The two composite foreign keys below are
-- what makes an invalid holding impossible at the database level, not just
-- in application code: `fk_user_role_membership` refuses a holding for
-- somebody who is not a member of that organisation, and
-- `fk_user_role_role_site` refuses a holding that names another
-- organisation's role. The two original single-column constraints
-- (`tblUserRoles_ibfk_1`/`_2`, from before #516) are kept — redundant now
-- that the composite ones exist, but harmless, and removing them here would
-- only mean re-adding them in the migration for no benefit.
CREATE TABLE IF NOT EXISTS `tblUserRoles` (
    `userRoleID`   INT NOT NULL AUTO_INCREMENT,
    `userID`       INT NOT NULL,
    `roleID`       INT NOT NULL,
    `siteID`       INT NOT NULL
                   COMMENT 'The organisation this holding applies to (#516) — must match the role''s own siteID',
    `grantedAt`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `grantedByID`  INT DEFAULT NULL
                   COMMENT 'Who granted this holding, for the audit trail. NULL after the granter''s account is erased (GdprEraser).',
    PRIMARY KEY (`userRoleID`),
    KEY `userID` (`userID`),
    KEY `roleID` (`roleID`),
    UNIQUE KEY `uq_user_role` (`userID`,`roleID`),
    KEY `idx_user_role_site` (`userID`,`siteID`),
    KEY `idx_user_role_role_site` (`roleID`,`siteID`),
    KEY `idx_user_role_org` (`siteID`),
    KEY `idx_user_role_granter` (`grantedByID`),
    CONSTRAINT `tblUserRoles_ibfk_1` FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE,
    CONSTRAINT `tblUserRoles_ibfk_2` FOREIGN KEY (`roleID`)
        REFERENCES `tblRoles` (`roleID`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_role_membership` FOREIGN KEY (`userID`,`siteID`)
        REFERENCES `tblUserSites` (`userID`,`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_role_role_site` FOREIGN KEY (`roleID`,`siteID`)
        REFERENCES `tblRoles` (`roleID`,`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_role_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_role_granter` FOREIGN KEY (`grantedByID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- -----------------------------------------------------------------------------
-- 🖊️ tblUserRolesUnplaced — a role holding migration 202 could not place
--     automatically on a hand-edited database (#516) — the same "pen"
--     shape as tblUsersUnplaced-style handling introduced for #533. A
--     global administrator places each row by hand at
--     /admin/users/roles-unplaced. Empty on every fresh install: there is
--     nobody yet for this migration to have found anything to carry over.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblUserRolesUnplaced` (
    `unplacedID`         INT NOT NULL AUTO_INCREMENT,
    `originalUserRoleID` INT NOT NULL
                         COMMENT 'The tblUserRoles.userRoleID this was copied from, before that row was removed',
    `userID`             INT NOT NULL,
    `roleKey`            VARCHAR(50)  COLLATE utf8mb4_general_ci NOT NULL,
    `roleName`           VARCHAR(100) COLLATE utf8mb4_general_ci NOT NULL,
    `createdAt`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`unplacedID`),
    UNIQUE KEY `uq_unplaced_original` (`originalUserRoleID`),
    KEY `idx_unplaced_user` (`userID`),
    CONSTRAINT `fk_unplaced_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- -----------------------------------------------------------------------------
-- 👥 tblUserGroups — who is in which user group, IN WHICH ORGANISATION (#517)
-- -----------------------------------------------------------------------------
-- `siteID` is required (never NULL) — being in a group always means being in
-- it in ONE specific organisation. The two composite foreign keys below make
-- a wrong membership impossible at the database level, not just in page
-- code: `fk_user_group_membership` refuses a membership for somebody who is
-- not a member of that organisation (and, when that membership row is
-- deleted — "remove from this organisation" — removes only that
-- organisation's group memberships), and `fk_user_group_group_site` refuses
-- a membership naming another organisation's group. `uq_user_group` stops
-- the same person being added twice. The two original single-column
-- constraints (`tblUserGroups_ibfk_1`/`_2`, from before #517) are kept —
-- redundant now, but harmless. Written only through Portal\Core\UserGroups.
CREATE TABLE IF NOT EXISTS `tblUserGroups` (
    `userGroupID` INT NOT NULL AUTO_INCREMENT,
    `userID`      INT NOT NULL,
    `groupID`     INT NOT NULL,
    `siteID`      INT NOT NULL
                  COMMENT 'The organisation this membership applies to (#517) — must match the group''s own siteID',
    `addedAt`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `addedByID`   INT DEFAULT NULL
                  COMMENT 'Who added this person, for the audit trail. NULL after that account is erased (GdprEraser).',
    PRIMARY KEY (`userGroupID`),
    KEY `userID`  (`userID`),
    KEY `groupID` (`groupID`),
    UNIQUE KEY `uq_user_group` (`userID`,`groupID`),
    KEY `idx_user_group_site` (`userID`,`siteID`),
    KEY `idx_user_group_group_site` (`groupID`,`siteID`),
    KEY `idx_user_group_org` (`siteID`),
    KEY `idx_user_group_adder` (`addedByID`),
    CONSTRAINT `tblUserGroups_ibfk_1` FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE,
    CONSTRAINT `tblUserGroups_ibfk_2` FOREIGN KEY (`groupID`)
        REFERENCES `tblGroups` (`groupID`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_group_membership` FOREIGN KEY (`userID`,`siteID`)
        REFERENCES `tblUserSites` (`userID`,`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_group_group_site` FOREIGN KEY (`groupID`,`siteID`)
        REFERENCES `tblGroups` (`groupID`,`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_group_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_group_adder` FOREIGN KEY (`addedByID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- -----------------------------------------------------------------------------
-- 🏢 tblUserDepts — who is in which department, IN WHICH ORGANISATION, and
--    with which flags (#517)
-- -----------------------------------------------------------------------------
-- The same shape and the same four rules as tblUserGroups above (required
-- `siteID`, `uq_user_dept`, and composite foreign keys to the person's own
-- membership row and to the SAME organisation's department). The five flags
-- are unchanged. Expense approval reads three of them: a lead or a required
-- approver must approve before a claim is fully approved, and an approver
-- may approve or reject. Nothing in the portal reads `isDeptAssistant` or
-- `isDeptSecretary` yet; they are recorded for the department's own use
-- (see Portal\Core\Departments::FLAGS). Written only through
-- Portal\Core\Departments.
CREATE TABLE IF NOT EXISTS `tblUserDepts` (
    `userDeptID`          INT        NOT NULL AUTO_INCREMENT,
    `userID`              INT        NOT NULL,
    `deptID`              INT        NOT NULL,
    `siteID`              INT        NOT NULL
                          COMMENT 'The organisation this membership applies to (#517) — must match the department''s own siteID',
    `isDeptLead`          TINYINT(1) DEFAULT 0,
    `isDeptAssistant`     TINYINT(1) DEFAULT 0,
    `isDeptSecretary`     TINYINT(1) DEFAULT 0,
    `isApprover`          TINYINT(1) DEFAULT 0,
    `isMandatoryApprover` TINYINT(1) DEFAULT 0,
    `addedAt`             DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `addedByID`           INT        DEFAULT NULL
                          COMMENT 'Who added this person, for the audit trail. NULL after that account is erased (GdprEraser).',
    PRIMARY KEY (`userDeptID`),
    KEY `userID` (`userID`),
    KEY `deptID` (`deptID`),
    UNIQUE KEY `uq_user_dept` (`userID`,`deptID`),
    KEY `idx_user_dept_site` (`userID`,`siteID`),
    KEY `idx_user_dept_dept_site` (`deptID`,`siteID`),
    KEY `idx_user_dept_org` (`siteID`),
    KEY `idx_user_dept_adder` (`addedByID`),
    CONSTRAINT `tblUserDepts_ibfk_1` FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE,
    CONSTRAINT `tblUserDepts_ibfk_2` FOREIGN KEY (`deptID`)
        REFERENCES `tblDepts` (`deptID`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_dept_membership` FOREIGN KEY (`userID`,`siteID`)
        REFERENCES `tblUserSites` (`userID`,`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_dept_dept_site` FOREIGN KEY (`deptID`,`siteID`)
        REFERENCES `tblDepts` (`deptID`,`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_dept_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_dept_adder` FOREIGN KEY (`addedByID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- -----------------------------------------------------------------------------
-- 🖊️ The three "awaiting placement" pens (#517) — rows migration 203 could
--    not place automatically on a hand-edited database, the same shape as
--    tblUserRolesUnplaced above (#516). A global administrator places or
--    discards each row by hand at /admin/users/memberships-unplaced. EMPTY
--    on every fresh install: nothing could ever create a group, a department
--    or a membership before #517, so a new database has nothing to carry
--    over. The column, key and constraint text is identical to migration
--    203's own CREATE TABLE IF NOT EXISTS statements.
-- -----------------------------------------------------------------------------
-- tblUserGroupsUnplaced: a group membership whose group is parked, or whose
-- person had no membership row in the group's organisation. `groupName` is
-- a copy, because a parked group's own row is no longer in tblGroups.
CREATE TABLE IF NOT EXISTS `tblUserGroupsUnplaced` (
    `unplacedID`          INT NOT NULL AUTO_INCREMENT,
    `originalUserGroupID` INT NOT NULL,
    `userID`              INT NOT NULL,
    `groupID`             INT NOT NULL,
    `groupName`           VARCHAR(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
    `createdAt`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`unplacedID`),
    UNIQUE KEY `uq_ug_unplaced_original` (`originalUserGroupID`),
    KEY `idx_ug_unplaced_user` (`userID`),
    KEY `idx_ug_unplaced_group` (`groupID`),
    CONSTRAINT `fk_ug_unplaced_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- tblGroupsUnplaced: a hand-made group on a portal with several
-- organisations. `originalGroupID` is kept so placing it re-creates the
-- group with its ORIGINAL number — a workflow step names a group by typing
-- its number, so a new number would silently break the step.
CREATE TABLE IF NOT EXISTS `tblGroupsUnplaced` (
    `unplacedID`      INT NOT NULL AUTO_INCREMENT,
    `originalGroupID` INT NOT NULL,
    `groupName`       VARCHAR(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
    `description`     TEXT COLLATE utf8mb4_general_ci,
    `createdAt`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`unplacedID`),
    UNIQUE KEY `uq_g_unplaced_original` (`originalGroupID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- tblUserDeptsUnplaced: a department membership whose person had no
-- membership row in the department's organisation. The five flags are kept
-- (a NULL counted as 0) so placing the row restores exactly what it said.
CREATE TABLE IF NOT EXISTS `tblUserDeptsUnplaced` (
    `unplacedID`          INT NOT NULL AUTO_INCREMENT,
    `originalUserDeptID`  INT NOT NULL,
    `userID`              INT NOT NULL,
    `deptID`              INT NOT NULL,
    `isDeptLead`          TINYINT(1) NOT NULL DEFAULT 0,
    `isDeptAssistant`     TINYINT(1) NOT NULL DEFAULT 0,
    `isDeptSecretary`     TINYINT(1) NOT NULL DEFAULT 0,
    `isApprover`          TINYINT(1) NOT NULL DEFAULT 0,
    `isMandatoryApprover` TINYINT(1) NOT NULL DEFAULT 0,
    `createdAt`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`unplacedID`),
    UNIQUE KEY `uq_ud_unplaced_original` (`originalUserDeptID`),
    KEY `idx_ud_unplaced_user` (`userID`),
    KEY `idx_ud_unplaced_dept` (`deptID`),
    CONSTRAINT `fk_ud_unplaced_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ud_unplaced_dept` FOREIGN KEY (`deptID`) REFERENCES `tblDepts`(`deptID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- #############################################################################
-- SECTION 3: EXPENSE CLAIM TABLES
-- #############################################################################

-- -----------------------------------------------------------------------------
-- 💰 tblExpenseClaims — expense claim headers
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblExpenseClaims` (
    `claimID`     INT            NOT NULL AUTO_INCREMENT,
    `siteID`      INT            NOT NULL DEFAULT 1 COMMENT 'FK → tblSites.siteID',
    `userID`      INT            NOT NULL,
    `deptID`      INT            NOT NULL,
    `claimTitle`  VARCHAR(255)   COLLATE utf8mb4_general_ci DEFAULT NULL,
    `claimDate`   DATE           DEFAULT NULL,
    `totalAmount` DECIMAL(10,2)  DEFAULT NULL,
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings',
    -- 'Withdrawn' was added by migration 211 (#587): the Withdraw button had
    -- always set it, and the list did not allow it. It is LAST on purpose and
    -- must stay there. The server stores each choice as its position in this
    -- list, so a new choice goes on the END, in a numbered migration as well
    -- as here. One put anywhere else changes what stored claims mean.
    -- A withdrawn claim is final (owner's decision, 12 October 2026).
    `status`      ENUM('Pending','Approved','Rejected','Reimbursed','Withdrawn')
                  COLLATE utf8mb4_general_ci DEFAULT 'Pending',
    `fileName`    VARCHAR(255)   COLLATE utf8mb4_general_ci DEFAULT NULL,
    `createdAt`   DATETIME       DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`   DATETIME       DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `approverReminderAt` DATETIME NULL DEFAULT NULL COMMENT 'When the approvers were last reminded that nobody has decided this claim, on the database clock (#1222)',
    PRIMARY KEY (`claimID`),
    KEY `userID` (`userID`),
    KEY `deptID` (`deptID`),
    KEY `idx_claims_site` (`siteID`),
    -- Composite indexes for filtered list queries (from migration 020 / #66)
    KEY `idx_claims_site_status` (`siteID`, `status`),
    KEY `idx_claims_site_user_created` (`siteID`, `userID`, `createdAt`),
    CONSTRAINT `tblExpenseClaims_ibfk_1` FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`),
    CONSTRAINT `tblExpenseClaims_ibfk_2` FOREIGN KEY (`deptID`)
        REFERENCES `tblDepts` (`deptID`),
    CONSTRAINT `fk_claims_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- -----------------------------------------------------------------------------
-- 📝 tblExpenseClaimItems — line items within a claim
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblExpenseClaimItems` (
    `itemID`       INT            NOT NULL AUTO_INCREMENT,
    `claimID`      INT            NOT NULL,
    `itemName`     VARCHAR(255)   COLLATE utf8mb4_general_ci DEFAULT NULL,
    `description`  TEXT           COLLATE utf8mb4_general_ci,
    `unitCost`     DECIMAL(10,2)  DEFAULT NULL,
    `quantity`     INT            DEFAULT NULL,
    `lineTotal`    DECIMAL(10,2)  DEFAULT NULL,
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings',
    `quotedCurrency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'The currency the line was QUOTED in (D-139): unitCost and quotedLineTotal are in it. lineTotal is the converted amount, in `currency`',
    `quotedLineTotal` DECIMAL(10,2) DEFAULT NULL COMMENT 'quantity x unitCost, in quotedCurrency (D-139). Kept for audit beside the converted lineTotal, which is what is approved and reimbursed',
    `purchaseDate` DATE           DEFAULT NULL,
    `supplier`     VARCHAR(255)   COLLATE utf8mb4_general_ci DEFAULT NULL,
    PRIMARY KEY (`itemID`),
    KEY `claimID` (`claimID`),
    CONSTRAINT `tblExpenseClaimItems_ibfk_1` FOREIGN KEY (`claimID`)
        REFERENCES `tblExpenseClaims` (`claimID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- -----------------------------------------------------------------------------
-- 📎 tblExpenseClaimFiles — uploaded evidence/receipts
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblExpenseClaimFiles` (
    `fileID`           INT          NOT NULL AUTO_INCREMENT,
    `claimID`          INT          NOT NULL,
    `fileLabel`        VARCHAR(255) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'A name the PORTAL makes up, never the uploaders own (#714): Claim_<id>_Receipt_<n>_<date>.<ext> for an upload, Claim_<id>_<Stage>.pdf for a generated form. The claim is kept six years for HMRC, so a name taken from the claimant could not be erased.',
    `storedFilename`   VARCHAR(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
    `fileSize`         INT          DEFAULT NULL,
    `fileType`         VARCHAR(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
    `stage`            VARCHAR(50)  COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'PDF generation stage (Pending, Approved, Not Approved, Complete)',
    `uploadedAt`       DATETIME     DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`fileID`),
    KEY `claimID` (`claimID`),
    CONSTRAINT `tblExpenseClaimFiles_ibfk_1` FOREIGN KEY (`claimID`)
        REFERENCES `tblExpenseClaims` (`claimID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- -----------------------------------------------------------------------------
-- ✅ tblExpenseClaimApprovals — approver decisions (from migration 002)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblExpenseClaimApprovals` (
    `approvalID` INT          NOT NULL AUTO_INCREMENT COMMENT 'Unique approval record identifier',
    `claimID`    INT          NOT NULL                COMMENT 'FK to tblExpenseClaims.claimID',
    `userID`     INT          DEFAULT NULL            COMMENT 'FK to tblUsers.userID — the approver. Empty once they have asked to be forgotten; the approval is kept.',
    `decision`     ENUM('Approved','Rejected') NOT NULL COMMENT 'Approver decision for this claim',
    `comments`     TEXT         DEFAULT NULL             COMMENT 'Optional comments from the approver',
    `approverRole` VARCHAR(50)  DEFAULT 'approver'       COMMENT 'Role context (admin, dept_lead, mandatory_approver, dept_approver)',
    `decidedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the decision was made',
    PRIMARY KEY (`approvalID`),
    KEY `idx_approvals_claim` (`claimID`),
    KEY `idx_approvals_user`  (`userID`),
    -- Status check per claim (from migration 020 / #66)
    KEY `idx_approvals_claim_decision` (`claimID`, `decision`),
    CONSTRAINT `fk_approvals_claim` FOREIGN KEY (`claimID`)
        REFERENCES `tblExpenseClaims` (`claimID`) ON DELETE CASCADE,
    CONSTRAINT `fk_approvals_user`  FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Records each approver decision for expense claims (supports multi-approver workflow).';


-- -----------------------------------------------------------------------------
-- 💳 tblExpenseClaimPayments — reimbursement records (from migration 002)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblExpenseClaimPayments` (
    `payID`        INT            NOT NULL AUTO_INCREMENT COMMENT 'Unique payment record identifier',
    `claimID`      INT            NOT NULL                COMMENT 'FK to tblExpenseClaims.claimID',
    `payReference` VARCHAR(255)   NOT NULL                COMMENT 'Internal payment reference (bank ref, cheque number etc)',
    `payMethod`    VARCHAR(100)   DEFAULT NULL             COMMENT 'Payment method (Bank Transfer, Cheque, PayPal etc)',
    `payAmount`    DECIMAL(10,2)  DEFAULT NULL            COMMENT 'Amount paid (may differ from claim total in partial payments)',
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings',
    `paidByID`     INT            DEFAULT NULL             COMMENT 'FK to tblUsers.userID — treasury user who processed payment',
    `addedAt`      DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the payment record was created',
    PRIMARY KEY (`payID`),
    KEY `idx_payments_paid_by` (`paidByID`),
    KEY `idx_payments_claim` (`claimID`),
    CONSTRAINT `fk_payments_claim` FOREIGN KEY (`claimID`)
        REFERENCES `tblExpenseClaims` (`claimID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Records payment/reimbursement references against approved expense claims.';


-- #############################################################################
-- SECTION 3B: ATTENDANCE TABLES
-- #############################################################################

-- -----------------------------------------------------------------------------
-- 🏷️ tblAttendanceServiceTypes — types of services/events to track attendance for
-- Supports nested sub-types (e.g. Sabbath School > Children > Kindergarten).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblAttendanceServiceTypes` (
    `serviceTypeID` INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1 COMMENT 'FK → tblSites.siteID',
    `parentID`      INT          DEFAULT NULL COMMENT 'FK to self for sub-types (NULL = top-level)',
    `typeName`      VARCHAR(150) NOT NULL,
    `typeSlug`      VARCHAR(100) NOT NULL COMMENT 'URL-safe slug for routing/API',
    `shortCode`     VARCHAR(8)   DEFAULT NULL COMMENT 'Short code an administrator entered (D-296). NULL = none entered: the portal works one out from the name''s initials and never stores it.',
    `description`   VARCHAR(500) DEFAULT NULL COMMENT 'Optional description shown in UI',
    `sortOrder`     INT          NOT NULL DEFAULT 0,
    `recordingMode` ENUM('per-class','one-session') NOT NULL DEFAULT 'per-class' COMMENT 'How a type that has classes is recorded (D-295): a session per class, or one session with a count for each class.',
    `ageGroup`      ENUM('children','youth','adult') DEFAULT NULL COMMENT 'Age group label on a class (D-295). NULL = none.',
    `splitWho`      TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = counts for this class may be split by who was counted (D-295).',
    `isActive`      TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`serviceTypeID`),
    -- typeSlug is unique PER SITE, not globally (from migration 019 / #60)
    UNIQUE KEY `uq_att_type_slug_site` (`typeSlug`, `siteID`),
    KEY `idx_att_type_parent` (`parentID`),
    CONSTRAINT `fk_att_type_parent` FOREIGN KEY (`parentID`)
        REFERENCES `tblAttendanceServiceTypes` (`serviceTypeID`) ON DELETE SET NULL,
    KEY `idx_ast_site` (`siteID`),
    CONSTRAINT `fk_ast_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Service/event types for attendance tracking, with nested sub-types.';


-- -----------------------------------------------------------------------------
-- 📋 tblAttendanceSessions — a single attendance-recording session
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblAttendanceSessions` (
    `sessionID`     INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1 COMMENT 'FK → tblSites.siteID',
    `serviceTypeID` INT          NOT NULL COMMENT 'FK → tblAttendanceServiceTypes',
    `eventID`       INT          DEFAULT NULL COMMENT 'FK → tblEvents (NULL if standalone)',
    `sessionDate`   DATE         NOT NULL COMMENT 'Date of the service/event',
    `sessionTime`   TIME         DEFAULT NULL COMMENT 'Start time (optional)',
    `notes`         TEXT         DEFAULT NULL COMMENT 'Optional notes about this session',
    `isDeleted`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Soft delete flag',
    `createdByID`   INT          DEFAULT NULL COMMENT 'FK → tblUsers',
    `updatedByID`   INT          DEFAULT NULL COMMENT 'FK → tblUsers',
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`sessionID`),
    KEY `idx_att_sess_type`   (`serviceTypeID`),
    KEY `idx_att_sess_event`  (`eventID`),
    KEY `idx_att_sess_date`   (`sessionDate`),
    KEY `idx_att_sess_del`    (`isDeleted`),
    -- Composite for date-range + type queries (from migration 020 / #66)
    KEY `idx_attsess_site_date_type` (`siteID`, `sessionDate`, `serviceTypeID`),
    CONSTRAINT `fk_att_sess_type` FOREIGN KEY (`serviceTypeID`)
        REFERENCES `tblAttendanceServiceTypes` (`serviceTypeID`) ON DELETE RESTRICT,
    -- The link from `eventID` to tblEvents (`fk_att_sess_event`, emptied when the
    -- event is deleted) is NOT declared inside this CREATE TABLE, and that is
    -- deliberate: tblEvents is created further down this file, and a link
    -- written here cannot name a table that does not exist yet. It is added at
    -- the very end of this file instead, in the "from 210_upgrade_gaps.sql"
    -- block, once both tables exist (#554). Do not "restore" it here: the file
    -- stops loading.
    CONSTRAINT `fk_att_sess_creator` FOREIGN KEY (`createdByID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_att_sess_updater` FOREIGN KEY (`updatedByID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    KEY `idx_asess_site` (`siteID`),
    CONSTRAINT `fk_asess_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Individual attendance sessions — one row per service/event occasion.';


-- -----------------------------------------------------------------------------
-- 🔢 tblAttendanceCounts — headcount breakdowns within a session
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblAttendanceCounts` (
    `countID`     INT          NOT NULL AUTO_INCREMENT,
    `sessionID`   INT          NOT NULL COMMENT 'FK → tblAttendanceSessions',
    `groupLabel`  VARCHAR(100) NOT NULL COMMENT 'Age group or category label (e.g. Adults, Children, Visitors)',
    `headcount`   INT          NOT NULL DEFAULT 0 COMMENT 'Number of people counted',
    `sortOrder`   INT          NOT NULL DEFAULT 0,
    `classTypeID` INT          DEFAULT NULL COMMENT 'FK to tblAttendanceServiceTypes: the class this line counts. Filled only when the session is for the parent type (D-295).',
    `who`         ENUM('members','leaders','helpers') DEFAULT NULL COMMENT 'Who was counted on a split class line (D-295). NULL = not split.',
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`countID`),
    KEY `idx_att_count_session` (`sessionID`),
    KEY `idx_att_count_class` (`classTypeID`),
    CONSTRAINT `fk_att_count_session` FOREIGN KEY (`sessionID`)
        REFERENCES `tblAttendanceSessions` (`sessionID`) ON DELETE CASCADE,
    CONSTRAINT `fk_att_count_class` FOREIGN KEY (`classTypeID`)
        REFERENCES `tblAttendanceServiceTypes` (`serviceTypeID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Headcount breakdowns per session — multiple groups per session.';


-- #############################################################################
-- SECTION 3C: CALENDAR / EVENTS / PREACHING PLAN TABLES
-- (from migration 008, with siteID from 015, slug uniqueness from 019,
--  composite indexes from 020)
-- #############################################################################

-- -----------------------------------------------------------------------------
-- 📂 tblEventCategories — top-level and sub-categories for events
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblEventCategories` (
    `categoryID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1 COMMENT 'FK → tblSites.siteID',
    `parentID`     INT          DEFAULT NULL COMMENT 'NULL = top-level; FK to self for sub-categories',
    `categoryName` VARCHAR(150) NOT NULL,
    `categorySlug` VARCHAR(100) NOT NULL COMMENT 'URL-safe slug',
    `sortOrder`    INT          NOT NULL DEFAULT 0,
    `color`        VARCHAR(9)   DEFAULT NULL COMMENT 'Hex colour (#RRGGBB or #RRGGBBAA) for the year planner / month grid',
    `displayStyle` ENUM('background','text') NOT NULL DEFAULT 'background'
                   COMMENT 'How the colour renders in the year planner: tinted background vs. coloured text',
    `isActive`     TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`categoryID`),
    UNIQUE KEY `uq_cat_slug_site` (`categorySlug`, `siteID`),
    KEY `idx_cat_parent` (`parentID`),
    KEY `idx_ecat_site` (`siteID`),
    CONSTRAINT `fk_cat_parent` FOREIGN KEY (`parentID`)
        REFERENCES `tblEventCategories` (`categoryID`) ON DELETE SET NULL,
    CONSTRAINT `fk_ecat_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Event categories with nested sub-categories.';

-- -----------------------------------------------------------------------------
-- 🗓️ tblCalendarMonthThemes — per-year-per-month strap-line shown on the
--    year planner (e.g. "~Healthy connections~" for February 2026).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblCalendarMonthThemes` (
    `themeID`    INT          NOT NULL AUTO_INCREMENT,
    `siteID`     INT          NOT NULL COMMENT 'FK → tblSites',
    `year`       SMALLINT     NOT NULL,
    `month`      TINYINT      NOT NULL COMMENT '1..12',
    `themeText`  VARCHAR(255) NOT NULL,
    `createdAt`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`themeID`),
    UNIQUE KEY `uq_cmt_site_year_month` (`siteID`, `year`, `month`),
    KEY `idx_cmt_site_year` (`siteID`, `year`),
    CONSTRAINT `fk_cmt_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `chk_cmt_month` CHECK (`month` BETWEEN 1 AND 12)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='Per-year-per-month strap-line shown on the calendar year planner.';


-- -----------------------------------------------------------------------------
-- 🏷️ tblEventTypes — event types with optional sub-types
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblEventTypes` (
    `typeID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`   INT          NOT NULL DEFAULT 1 COMMENT 'FK → tblSites.siteID',
    `parentID` INT          DEFAULT NULL COMMENT 'NULL = top-level; FK to self for sub-types',
    `typeName` VARCHAR(150) NOT NULL,
    `typeSlug` VARCHAR(100) NOT NULL,
    `sortOrder` INT         NOT NULL DEFAULT 0,
    `isActive` TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt` DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`typeID`),
    UNIQUE KEY `uq_type_slug_site` (`typeSlug`, `siteID`),
    KEY `idx_type_parent` (`parentID`),
    KEY `idx_etype_site` (`siteID`),
    CONSTRAINT `fk_type_parent` FOREIGN KEY (`parentID`)
        REFERENCES `tblEventTypes` (`typeID`) ON DELETE SET NULL,
    CONSTRAINT `fk_etype_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Event types with nested sub-types (e.g. Worship Service > Sabbath School).';


-- -----------------------------------------------------------------------------
-- 🎨 tblEventThemes — reusable themes/tags for events
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblEventThemes` (
    `themeID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`    INT          NOT NULL DEFAULT 1 COMMENT 'FK → tblSites.siteID',
    `themeName` VARCHAR(150) NOT NULL,
    `themeSlug` VARCHAR(100) NOT NULL,
    `color`     VARCHAR(7)   DEFAULT NULL COMMENT 'Hex color code for calendar display',
    `isActive`  TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`themeID`),
    UNIQUE KEY `uq_theme_slug_site` (`themeSlug`, `siteID`),
    KEY `idx_etheme_site` (`siteID`),
    CONSTRAINT `fk_etheme_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Reusable themes/tags that can be assigned to events.';


-- -----------------------------------------------------------------------------
-- 🔄 tblEventSeries — named series of events (nestable)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblEventSeries` (
    `seriesID`    INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL DEFAULT 1 COMMENT 'FK → tblSites.siteID',
    `parentID`    INT          DEFAULT NULL COMMENT 'FK to self for nested series',
    `seriesName`  VARCHAR(255) NOT NULL,
    `seriesSlug`  VARCHAR(150) NOT NULL,
    `description` TEXT         DEFAULT NULL,
    `heroImage`   VARCHAR(500) DEFAULT NULL COMMENT 'Path in _uploads/calendar/',
    `isActive`    TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`seriesID`),
    UNIQUE KEY `uq_series_slug_site` (`seriesSlug`, `siteID`),
    KEY `idx_series_parent` (`parentID`),
    KEY `idx_eseries_site` (`siteID`),
    CONSTRAINT `fk_series_parent` FOREIGN KEY (`parentID`)
        REFERENCES `tblEventSeries` (`seriesID`) ON DELETE SET NULL,
    CONSTRAINT `fk_eseries_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Named event series (can be nested). Events link to a series.';


-- -----------------------------------------------------------------------------
-- 🔁 tblRecurrenceRules — recurrence patterns for event series
-- Weekly, Monthly, Quarterly, Yearly with flexible nth-day rules.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblRecurrenceRules` (
    `ruleID`       INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1 COMMENT 'FK → tblSites (added by migration 018)',
    `seriesID`     INT          NOT NULL COMMENT 'FK → tblEventSeries',
    `frequency`    ENUM('weekly','fortnightly','monthly','quarterly','yearly','custom')
                   NOT NULL DEFAULT 'weekly',
    `intervalVal`  INT          NOT NULL DEFAULT 1 COMMENT 'e.g. every 2 weeks',
    `dayOfWeek`    VARCHAR(20)  DEFAULT NULL COMMENT 'CSV of days: 0=Sun..6=Sat (for weekly/fortnightly)',
    `dayOfMonth`   INT          DEFAULT NULL COMMENT 'Day of month (1-31) for monthly/yearly',
    `weekOfMonth`  INT          DEFAULT NULL COMMENT 'Nth week (1-5, -1=last) for monthly patterns',
    `monthOfYear`  INT          DEFAULT NULL COMMENT 'Month (1-12) for yearly patterns',
    `startDate`    DATE         NOT NULL COMMENT 'When recurrence begins',
    `endDate`      DATE         DEFAULT NULL COMMENT 'When recurrence ends (NULL=no end)',
    `maxOccurrences` INT        DEFAULT NULL COMMENT 'Max number of occurrences (NULL=unlimited)',
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`ruleID`),
    KEY `idx_recur_series` (`seriesID`),
    KEY `idx_recur_site` (`siteID`),
    CONSTRAINT `fk_recur_series` FOREIGN KEY (`seriesID`)
        REFERENCES `tblEventSeries` (`seriesID`) ON DELETE CASCADE,
    CONSTRAINT `fk_recur_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Recurrence rules for event series — generates individual event dates.';


-- -----------------------------------------------------------------------------
-- 🛑 Stop here if tblEvents is MISSING while attendance sessions point at events
-- -----------------------------------------------------------------------------
-- This file is about to make tblEvents if it is not there. On a brand-new
-- database that is all there is to it. But take an existing database that has
-- lost the table (a restore that got part-way, or a table dropped by hand)
-- while tblAttendanceSessions still holds rows pointing at events. Making the
-- table again, EMPTY, turns every one of those pointers into "a pointer to an
-- event that no longer exists", and the block at the very end of this file
-- (and migration 210, which the installer replays next) then empties them all.
-- An independent check showed exactly that on 12 October 2026, the day the
-- block at the end was added: six sessions, five pointers, all emptied, exit
-- code 0, no message. Once the events were put back, no session would have
-- been attached to its event any more. It was caught before any release.
--
-- So: if the table is missing AND any session holds a pointer, the load stops
-- HERE, before the table is made, with the database's own error
-- ("Table '…tblEvents' doesn't exist", error 1146). No session is touched.
-- That is the same stop, with the same message, that migration 210 gives on
-- the same database, which is how the two files stay in step: 210 never makes
-- tblEvents, so it needs no such statement; this file does, so it needs this
-- one. The fix is to put tblEvents back from a backup and run again.
--
-- Why the stop is here and not at the end of the file. The first idea was to
-- remember here whether the table was there, skip the UPDATE at the end when
-- it was not, and let the ALTER there stop the load (error 1452). That only
-- protects the FIRST run: it leaves the new, empty tblEvents behind, so a
-- second run of the installer (the natural thing to try after an error), or
-- migration 210 run from the upgrade page, finds the table "already there" and
-- empties every pointer after all. Stopping before the table is made leaves
-- the database exactly as broken as it was, so every later run stops the same
-- way until somebody repairs it.
--
-- What this CANNOT tell: a tblEvents that is there but does not have its rows
-- back yet (a restore still half done). A pointer at an event missing from a
-- table that exists is emptied at the end of this file, exactly as migration
-- 210 does. Restore the whole database before running the installer over it.
--
-- AND THE SECOND THING IT CANNOT TELL, WHICH IS INHERENT AND NOT AN OVERSIGHT
-- (#594 item 4 — item 3 in that issue's own numbering): a tblEvents that has
-- been LOST while NO session points at an event. This guard asks for a pointer
-- because a pointer is the ONLY evidence in the database that it ever held
-- events — and a brand-new database is in exactly the same state, tblEvents
-- absent and no pointers. The two are indistinguishable from here, so the
-- choice is between stopping every fresh install and letting this one case
-- through. It lets it through, and the table is made again EMPTY with the load
-- reporting success over a database that has lost its calendar.
--
-- This is recorded rather than fixed because no extra condition can separate
-- the two states: whatever is asked, a fresh install answers it the same way.
-- What WOULD separate them is somebody saying which it is, and the installer
-- already has that — the "carry on with the existing database" choice, which
-- is only offered when the database holds tables. A customer who reaches that
-- page has an existing database by definition; a fresh install never sees it.
-- Using it here would mean this file knowing which installer step ran it, and
-- it is also loaded by the migration harness and by hand. So the honest
-- statement is the one above: restore the WHOLE database before running the
-- installer over it, and this file cannot save you from a half-restored one.
--
-- A brand-new database passes straight through: tblAttendanceSessions was
-- made, empty, a little above, so no session holds a pointer. The first
-- question is asked of information_schema, so it works whether or not the
-- table exists; the second names only tblAttendanceSessions, which always
-- exists by this line. A SELECT that is made to fail is the way this file
-- already stops a load further down (search for SCHEMA_LOAD_STOPPED).

SET @events_table_missing := (
    SELECT COUNT(*) = 0 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME   = 'tblEvents'
);
SET @sessions_pointing := (
    SELECT COUNT(*) FROM `tblAttendanceSessions` WHERE `eventID` IS NOT NULL
);
SET @sql := IF(@events_table_missing = 1 AND @sessions_pointing > 0,
    'SELECT 1 FROM `tblEvents`',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;


-- -----------------------------------------------------------------------------
-- 📅 tblEvents — individual event instances
-- Each row is a single scheduled occurrence (standalone or part of a series).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblEvents` (
    `eventID`       INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1 COMMENT 'FK → tblSites.siteID',
    `seriesID`      INT          DEFAULT NULL COMMENT 'FK → tblEventSeries (NULL if standalone)',
    -- 🔁 from 232_series_repattern.sql (#669) — placed HERE, immediately after
    --    seriesID, so a fresh install ends with the columns in the same order
    --    as a database brought up to date by the migration, which adds it
    --    `AFTER seriesID`.
    `patternStart`  DATETIME     DEFAULT NULL COMMENT 'The moment a repeat pattern produced this date, as a reading of the event''s own clock in its own timezone - NEVER a UTC moment. Equal to startDateTime means nobody has moved it; different means somebody has. NULL means the origin is not recorded (created before migration 232, or not made by a pattern at all), and SeriesRepattern then falls back to the series rule. Written only by the calendar save handler and the series repattern page.',
    `patternEnd`    DATETIME     DEFAULT NULL COMMENT 'The finish time a repeat pattern produced for this date, beside patternStart and read only with it. A move writes both, so both must still match for the date to count as untouched - comparing the start alone let a hand-lengthened service be silently shortened again (found 31 October 2026). NULL means no finish time, or an origin that is not recorded.',
    `categoryID`    INT          DEFAULT NULL COMMENT 'FK → tblEventCategories',
    `typeID`        INT          DEFAULT NULL COMMENT 'FK → tblEventTypes',
    `eventName`     VARCHAR(255) NOT NULL,
    `eventSlug`     VARCHAR(200) NOT NULL COMMENT 'URL-safe slug for direct linking',
    `description`   TEXT         DEFAULT NULL,
    `startDateTime` DATETIME     NOT NULL COMMENT 'Event start — wall-clock local (venue/site local); NOT UTC',
    `endDateTime`   DATETIME     DEFAULT NULL COMMENT 'Event end — wall-clock local (venue/site local); NOT UTC',
    -- 🕰️ The ONE column an event's zone is kept in (#604, migration 217).
    -- There used to be a second, `eventTimezone` (migration 070), which only
    -- the calendar importer wrote; for every event made in the portal it held
    -- "Europe/London" whatever zone the event was in. It is gone. This column
    -- has NO DEFAULT on purpose: its default was "Europe/London" too, so a
    -- writer that named no zone quietly stored London for every customer. Now
    -- the database refuses such a writer.
    `timezone`      VARCHAR(50)  NOT NULL COMMENT 'The zone startDateTime and endDateTime are a clock reading in: an IANA name such as Pacific/Auckland. The ONE column an event keeps its zone in (#604). No default, on purpose: every writer names the zone, and takes the zone of the organisation when none is given.',
    `isAllDay`      TINYINT(1)   NOT NULL DEFAULT 0,

    -- 📍 Location fields (can override series location)
    `locationName`    VARCHAR(255) DEFAULT NULL,
    `locationAddress` TEXT         DEFAULT NULL,
    `locationWebURL`  VARCHAR(500) DEFAULT NULL,
    `locationGeoLat`  DECIMAL(10,7) DEFAULT NULL,
    `locationGeoLng`  DECIMAL(10,7) DEFAULT NULL,
    `locationW3W`     VARCHAR(100)  DEFAULT NULL COMMENT 'what3words address',
    `locationPhone`   VARCHAR(50)   DEFAULT NULL,
    `locationEmail`   VARCHAR(255)  DEFAULT NULL,
    `locationNotAHome` TINYINT(1)  NOT NULL DEFAULT 0 COMMENT '1 = whoever set the place said it is a public place, not anybody''s home (D-128, D-183), so a map of it may be shown if the map settings allow; 0 = a home, or not said: the safe reading, no outside map (D-120). Set by calendar/manage/save.php; never by the events API or imports (migration 303)',

    -- 🏢 Organisation fields
    `hostOrgName`    VARCHAR(255)  DEFAULT NULL COMMENT 'Organisation hosting the event',
    `partnerOrgs`    TEXT          DEFAULT NULL COMMENT 'JSON array of partner org names',

    -- 🖼️ Images (paths relative to _uploads/calendar/)
    `heroImage`      VARCHAR(500)  DEFAULT NULL,
    `posterImage`    VARCHAR(500)  DEFAULT NULL,
    `profileImage`   VARCHAR(500)  DEFAULT NULL,

    -- 📊 Status and visibility
    `status`       ENUM('draft','published','cancelled','postponed') NOT NULL DEFAULT 'draft',
    `isPublic`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Visible on public calendar. A new event starts members-only (D-079, migration 259); existing events kept what they had.',
    -- 🌐 added by migration 258 (#493, P1) — placed HERE, straight
    --    after isPublic, so a fresh install has the columns in the same order as
    --    a database brought up to date by the migration (`AFTER isPublic`). The
    --    comments are the migration's, word for word: the migration harness
    --    compares the two.
    `showOnWebsite` TINYINT(1)  NOT NULL DEFAULT 0 COMMENT 'The portal''s own events only: 1 = a person allowed to publish (capability website.publish, D-077) ticked "Show on the public website" (D-057). The website also needs isPublic = 1 and today inside websiteFrom..websiteUntil (D-078). Starts at 0 on every row (#493, migration 258). Decides the website only through EventVisibility (web/_core/EventVisibility.php); written only after PublicWebsite::judgeEventFields() allows the change. Ignored on an event copied in from an outside calendar.',
    `websiteFrom`   DATE        DEFAULT NULL COMMENT 'The first DAY the event may be on the public website (D-078), inclusive. A calendar date on the ORGANISATION''s calendar - not a moment and not the event''s own clock. NULL = no limit on that side. Narrows showOnWebsite, never widens it.',
    `websiteUntil`  DATE        DEFAULT NULL COMMENT 'The last DAY the event may be on the public website (D-078), inclusive. A calendar date on the ORGANISATION''s calendar - not a moment and not the event''s own clock. NULL = no limit on that side. Narrows showOnWebsite, never widens it.',
    `isFeatured`   TINYINT(1)   NOT NULL DEFAULT 0,
    `isDeleted`    TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Soft delete flag',
    `deletedAt`    DATETIME     DEFAULT NULL COMMENT 'Timestamp of soft-delete (set when isDeleted flips to 1)',
    `capacity`     INT          DEFAULT NULL COMMENT 'Max attendees (NULL = unlimited)',

    -- 🔢 Metadata
    `createdByID`  INT           DEFAULT NULL COMMENT 'FK → tblUsers',
    `updatedByID`  INT           DEFAULT NULL COMMENT 'FK → tblUsers',
    `createdAt`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    -- 📝 Submission moderation (#326 — added by migration 112)
    `submissionStatus`   ENUM('pending','approved','rejected') DEFAULT NULL
                          COMMENT 'NULL = admin-created; non-NULL = went through public submission moderation',
    `submittedByID`      INT           DEFAULT NULL COMMENT 'FK → tblUsers when submitter logged in; NULL for anonymous',
    `submitterName`      VARCHAR(120)  DEFAULT NULL,
    `submitterEmail`     VARCHAR(255)  DEFAULT NULL,
    `submittedAt`        DATETIME      DEFAULT NULL,
    `moderatedByID`      INT           DEFAULT NULL,
    `moderatedAt`        DATETIME      DEFAULT NULL,
    `moderationNote`     TEXT          DEFAULT NULL,
    `cancelledWhileWaiting` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = this suggestion was cancelled while it was still waiting to be approved (before #965 refused that), so approving it needs a confirmation (D-197). Kept because the status and reason that showed it can later be lost (D-196 empties the reason). Set by migration 300 and HiddenSeriesDates::restore(); never cleared',
    `postponedWhileWaiting` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = this suggestion was postponed while it was still waiting to be approved (before #965 refused that), so approving it needs a confirmation (D-198). Kept because the status and reason that showed it can later be lost (D-196 empties the reason). Set by migration 300 and HiddenSeriesDates::restore(); never cleared',

    -- 🚫 Cancellation audit (#337 — added by migration 112)
    `cancelReason`       TEXT          DEFAULT NULL,
    `statusChangedByID`  INT           DEFAULT NULL,
    `statusChangedAt`    DATETIME      DEFAULT NULL,

    -- 🎟️ Registration window (#347 — added by migration 124)
    `capacityCount`         INT          DEFAULT NULL COMMENT 'NULL = unlimited',
    `registrationEnabled`   TINYINT(1)   NOT NULL DEFAULT 0,
    `registrationOpensAt`   DATETIME     DEFAULT NULL,
    `registrationClosesAt`  DATETIME     DEFAULT NULL,

    -- 🗓️ How long this event keeps its registrations (#479 — added by
    -- migration 191). Empty means "use the portal-wide setting"
    -- (events.registrationRetentionDays, 90 days). A number here wins over it,
    -- because events genuinely differ: a residential trip may need longer for
    -- insurance, a single afternoon far less. 0 means keep indefinitely, and
    -- has to be set deliberately on the event — it is never the default,
    -- because "we kept a child's medical notes for ever" should never be
    -- something that happens by accident.
    `registrationRetentionDays` INT DEFAULT NULL COMMENT 'Days after this event ends before its registrations are deleted. Empty uses the portal-wide setting. 0 means keep indefinitely and must be set deliberately.',

    -- 🔄 External calendar feed import (#327 — added by migration 129)
    `externalFeedID`     INT           DEFAULT NULL,
    `externalUid`        VARCHAR(255)  DEFAULT NULL,

    -- 👁️ Who may see a copied-in event, and how much of it (#514 — added by
    -- migration 204). Used ONLY on rows where externalFeedID is set; the
    -- portal's own events keep using isPublic exactly as before. The
    -- defaults are the narrow ones on purpose (hidden, basic), so anything
    -- that writes an imported row and forgets these columns fails closed.
    -- The rule that reads them is Portal\Core\EventVisibility. A fresh
    -- install has no imported rows, so migration 204's backfill (public,
    -- full, owned by its own calendar) has nothing to do here and is not
    -- repeated.
    `importLevel`        ENUM('public','members','groups','hidden') NOT NULL DEFAULT 'hidden' COMMENT 'Imported events only: who may see it, as worked out by FeedResolver. Ignored when externalFeedID IS NULL.',
    `importDetail`       ENUM('full','basic') NOT NULL DEFAULT 'basic' COMMENT 'Imported events only: detail for viewers outside the calendar''s own audience.',
    `importWebsite`      TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Imported events only: 1 = may go to the organisation''s public website feeds (D4).',
    -- 🔑 Added by migration 206 (#514, part P7): may an API key receive this
    -- copied-in event? It defaults to 1 (no) on purpose, like the other
    -- stored answers above: a writer that forgets it hides the event from API
    -- keys rather than sending it. FeedResolver writes the real answer. A
    -- fresh install has no imported rows, so migration 206's one-time
    -- backfill (0 on every existing imported row) has nothing to do here.
    `importApiOptOut`    TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Imported events only: 1 = API keys never receive it. Written only by FeedResolver: 1 when the calendar or ANY choice or rule that applies to the event opts out. Default 1 so a writer that forgets it fails closed; ignored when externalFeedID IS NULL.',
    `importAudienceType` ENUM('feed','choice','rule') DEFAULT NULL COMMENT 'Owner of the audience list used at the groups level.',
    `importAudienceID`   INT DEFAULT NULL COMMENT 'feedID, choiceID or ruleID matching importAudienceType. No foreign key: it points at one of three tables.',
    `importSource`       ENUM('calendar','date','series','rule','waiting','private','conflict','duplicate') DEFAULT NULL COMMENT 'Why importLevel is what it is; shown to administrators.',
    `importSourceID`     INT DEFAULT NULL,
    `importRecheckAt`    DATETIME DEFAULT NULL COMMENT 'UTC moment after which the stored answer is not trusted; only administrators see the event until it is worked out again.',
    `externalPrivate`    TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = the outside calendar marked it private or confidential (any CLASS other than PUBLIC).',

    -- 🆔 How the importer recognises a copied-in event (#514 — added by
    -- migration 205). `externalUidHash` is the SHA-256 of the EXACT bytes of
    -- the UID the outside calendar gave the event, stored as raw bytes
    -- rather than text on purpose: this table compares text ignoring capital
    -- letters, so `ABC@example.com` and `abc@example.com` — two different
    -- events under RFC 5545 — would otherwise be treated as one and
    -- overwrite each other on every refresh. Migration 205's header explains
    -- in full. `externalRecurrenceKey` says WHICH date of a repeating event
    -- this row is; it is an identifier and never an event time.
    -- `externalLastSeenAt` is a UTC moment, not an event time.
    `externalUidHash`       BINARY(32)   DEFAULT NULL COMMENT 'SHA-256 of the exact UID bytes; binary so capital letters never collide',
    `externalRecurrenceKey` VARCHAR(20)  NOT NULL DEFAULT '' COMMENT 'Empty for a one-off; the occurrence''s original start as a UTC instant (YmdTHisZ) or all-day date (Ymd)',
    `externalLastSeenAt`    DATETIME     DEFAULT NULL COMMENT 'UTC moment of the last complete download that contained it',
    `externalUrl`           VARCHAR(500) DEFAULT NULL COMMENT 'The link the outside calendar gave for this event',
    `externalDuplicate`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = the last download held this identity twice; a narrowing choice or rule still applies to it, a widening one is ignored and never gets an approval row (round-1 check FIX B, 24 September 2026; the column was first added by migration 205; this description was corrected by migration 206; see FeedResolver.php plan() step 6)',

    -- 🏛️ Per-event venue/room links (#436 — added by migration 179).
    -- Optional, NULL = no link (every pre-#436 event). The FKs
    -- (fk_event_venue -> tblVenues, fk_event_room -> tblVenueRooms) are
    -- deliberately NOT folded here — tblVenues/tblVenueRooms are created
    -- much further down this file, so a forward-referencing FK on a fresh
    -- install would fail with errno 1824. They're added by migration 179's
    -- guarded ADD CONSTRAINT blocks on replay instead (the installer
    -- replays every numbered migration after this file — see that
    -- migration's own header note, and the matching comment at the
    -- tblVenues section below).
    `venueID`            INT           DEFAULT NULL COMMENT 'Optional link to the hired external venue hosting this event — tblVenues.venueID; NULL = none (#436)',
    `roomID`             INT           DEFAULT NULL COMMENT 'Optional room within venueID — tblVenueRooms.roomID; NULL = whole venue (#436)',

    PRIMARY KEY (`eventID`),

    KEY `idx_event_submitted_by` (`submittedByID`),

    KEY `idx_event_status_changed_by` (`statusChangedByID`),

    KEY `idx_event_moderated_by` (`moderatedByID`),
    UNIQUE KEY `uq_event_site_slug` (`siteID`, `eventSlug`),
    KEY `idx_event_series`   (`seriesID`),
    KEY `idx_event_category` (`categoryID`),
    KEY `idx_event_type`     (`typeID`),
    KEY `idx_event_start`    (`startDateTime`),
    KEY `idx_event_status`   (`status`),
    KEY `idx_event_submission` (`submissionStatus`, `submittedAt`),
    -- 🔐 The identity of a copied-in event, and it is UNIQUE (#514 — added
    -- by migration 205): two rows can never claim to be the same date of the
    -- same event of the same calendar, so a fault in the importer becomes a
    -- caught error instead of a quietly duplicated event. Rows with an empty
    -- identity are exempt, because MySQL treats NULLs in a unique key as all
    -- different — which is what lets the old #327 rows sit here until the
    -- importer's first complete refresh removes them.
    --
    -- The #327 key `idx_event_external (externalFeedID, externalUid)` is
    -- DELIBERATELY not here: migration 205 drops it, so leaving it in this
    -- file would make a fresh install and the end of the migration chain
    -- disagree. Migration 129 still adds it, and migration 205 still drops
    -- it, on a full installer replay; see migration 205, step C1.
    UNIQUE KEY `uq_event_external_identity` (`externalFeedID`, `externalUidHash`, `externalRecurrenceKey`),
    KEY `idx_event_external_seen` (`externalFeedID`, `externalLastSeenAt`),
    KEY `idx_event_import` (`externalFeedID`, `importLevel`),
    KEY `idx_event_import_recheck` (`importRecheckAt`),
    KEY `idx_event_deleted`  (`isDeleted`),
    KEY `idx_event_public`   (`isPublic`, `status`, `isDeleted`),
    KEY `idx_events_site`    (`siteID`),
    KEY `idx_events_site_status_date` (`siteID`, `status`, `isDeleted`, `startDateTime`),
    KEY `idx_event_venue`    (`venueID`),
    KEY `idx_event_room`     (`roomID`),
    CONSTRAINT `fk_event_series`   FOREIGN KEY (`seriesID`)   REFERENCES `tblEventSeries` (`seriesID`)     ON DELETE SET NULL,
    CONSTRAINT `fk_event_category` FOREIGN KEY (`categoryID`) REFERENCES `tblEventCategories` (`categoryID`) ON DELETE SET NULL,
    CONSTRAINT `fk_event_type`     FOREIGN KEY (`typeID`)     REFERENCES `tblEventTypes` (`typeID`)       ON DELETE SET NULL,
    CONSTRAINT `fk_event_creator`  FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`)           ON DELETE SET NULL,
    CONSTRAINT `fk_event_updater`  FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers` (`userID`)           ON DELETE SET NULL,
    CONSTRAINT `fk_events_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Individual event instances — standalone or part of a series.';


-- -----------------------------------------------------------------------------
-- 🏷️ tblEventThemeMap — many-to-many: events ↔ themes
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblEventThemeMap` (
    `mapID`    INT NOT NULL AUTO_INCREMENT,
    `eventID`  INT NOT NULL,
    `themeID`  INT NOT NULL,
    PRIMARY KEY (`mapID`),
    UNIQUE KEY `uq_event_theme` (`eventID`, `themeID`),
    CONSTRAINT `fk_etheme_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents` (`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_etheme_theme` FOREIGN KEY (`themeID`) REFERENCES `tblEventThemes` (`themeID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Many-to-many mapping of events to themes.';


-- -----------------------------------------------------------------------------
-- 👤 tblEventPeople — people associated with an event (host, speaker, etc.)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblEventPeople` (
    `eventPersonID` INT          NOT NULL AUTO_INCREMENT,
    `eventID`       INT          NOT NULL,
    `userID`        INT          DEFAULT NULL COMMENT 'FK → tblUsers (NULL if external person)',
    `externalName`  VARCHAR(255) DEFAULT NULL COMMENT 'Name if person is not a portal user',
    `role`          VARCHAR(100) NOT NULL DEFAULT 'host' COMMENT 'host, speaker, musician, organiser, etc.',
    `isPrimary`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Primary person for this role',
    `sortOrder`     INT          NOT NULL DEFAULT 0,
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`eventPersonID`),
    KEY `idx_epeople_event` (`eventID`),
    KEY `idx_epeople_user`  (`userID`),
    CONSTRAINT `fk_epeople_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents` (`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_epeople_user`  FOREIGN KEY (`userID`)  REFERENCES `tblUsers` (`userID`)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='People assigned to events with roles (host, speaker, musician, etc.).';


-- -----------------------------------------------------------------------------
-- 🔗 tblEventLinks — URLs associated with an event
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblEventLinks` (
    `linkID`    INT          NOT NULL AUTO_INCREMENT,
    `eventID`   INT          NOT NULL,
    `linkType`  VARCHAR(50)  NOT NULL DEFAULT 'website' COMMENT 'website, rsvp, social, booking, livestream, etc.',
    `linkURL`   VARCHAR(2048) NOT NULL,
    `linkLabel` VARCHAR(255)  DEFAULT NULL COMMENT 'Display label for the link',
    `sortOrder` INT          NOT NULL DEFAULT 0,
    `createdAt` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`linkID`),
    KEY `idx_elinks_event` (`eventID`),
    CONSTRAINT `fk_elinks_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents` (`eventID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='URLs related to an event — social media, booking pages, livestream links, etc.';


-- -----------------------------------------------------------------------------
-- 📎 tblEventMaterials — downloadable documents for an event
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblEventMaterials` (
    `materialID`   INT          NOT NULL AUTO_INCREMENT,
    `eventID`      INT          NOT NULL,
    `materialType` VARCHAR(50)  NOT NULL DEFAULT 'document' COMMENT 'document, notes, slides, audio, video',
    `fileName`     VARCHAR(255) NOT NULL COMMENT 'Original filename',
    `filePath`     VARCHAR(500) NOT NULL COMMENT 'Path relative to _uploads/calendar/materials/',
    `fileSize`     INT          DEFAULT NULL COMMENT 'File size in bytes',
    `mimeType`     VARCHAR(100) DEFAULT NULL,
    `sortOrder`    INT          NOT NULL DEFAULT 0,
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`materialID`),
    KEY `idx_ematerials_event` (`eventID`),
    CONSTRAINT `fk_ematerials_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents` (`eventID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Downloadable materials/documents attached to events.';


-- -----------------------------------------------------------------------------
-- 🎟️ tblEventRSVPs — event RSVP/registration responses
-- (from migration 028)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblEventRSVPs` (
    `rsvpID`       INT         NOT NULL AUTO_INCREMENT,
    `eventID`      INT         NOT NULL,
    `userID`       INT         NOT NULL,
    `siteID`       INT         NOT NULL DEFAULT 1,
    `response`     ENUM('going','maybe','not_going') NOT NULL DEFAULT 'going',
    `guestCount`   INT         NOT NULL DEFAULT 0 COMMENT '#334 +N guests (added by migration 112)',
    `status`       ENUM('confirmed','waitlist','cancelled') NOT NULL DEFAULT 'confirmed'
                    COMMENT '#334 waitlist support (added by migration 112)',
    `waitlistedAt` DATETIME    DEFAULT NULL COMMENT 'Stamped when moved to waitlist (added by migration 112)',
    `createdAt`    DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`    DATETIME    DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`rsvpID`),
    KEY `idx_rsvp_user` (`userID`),
    UNIQUE KEY `uq_event_user`     (`eventID`, `userID`),
    KEY        `idx_event_response` (`eventID`, `response`),
    KEY        `idx_event_rsvp_status` (`eventID`, `status`, `createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Event RSVP/registration responses';


-- -----------------------------------------------------------------------------
-- 🏷️ tblLeadershipRoles — types of leadership positions
-- (from migration 017)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblLeadershipRoles` (
    `roleID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL DEFAULT 1 COMMENT 'FK → tblSites.siteID',
    `roleName`    VARCHAR(150) NOT NULL,
    `roleSlug`    VARCHAR(100) NOT NULL COMMENT 'URL-safe slug',
    `description` VARCHAR(500) DEFAULT NULL,
    `sortOrder`   INT          NOT NULL DEFAULT 0,
    `isActive`    TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`roleID`),
    UNIQUE KEY `uq_lr_slug_site` (`roleSlug`, `siteID`),
    KEY `idx_lr_site` (`siteID`),
    CONSTRAINT `fk_lr_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Leadership role definitions (e.g. Pastor, Elder, Deacon).';


-- -----------------------------------------------------------------------------
-- 👥 tblLeadershipAssignments — person-to-role assignments with term dates
-- (from migration 017)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblLeadershipAssignments` (
    `assignmentID` INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1 COMMENT 'FK → tblSites.siteID',
    `roleID`       INT          NOT NULL COMMENT 'FK → tblLeadershipRoles',
    `userID`       INT          DEFAULT NULL COMMENT 'FK → tblUsers (NULL if external person)',
    `personName`   VARCHAR(255) DEFAULT NULL COMMENT 'Name if not a portal user',
    `personEmail`  VARCHAR(255) DEFAULT NULL COMMENT 'Email if not a portal user',
    `startDate`    DATE         DEFAULT NULL COMMENT 'Term start date',
    `endDate`      DATE         DEFAULT NULL COMMENT 'Term end date (NULL = current)',
    `notes`        TEXT         DEFAULT NULL,
    `isActive`     TINYINT(1)   NOT NULL DEFAULT 1,
    `createdByID`  INT          DEFAULT NULL COMMENT 'FK → tblUsers',
    `updatedByID`  INT          DEFAULT NULL COMMENT 'FK → tblUsers',
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`assignmentID`),
    KEY `idx_la_site` (`siteID`),
    KEY `idx_la_role` (`roleID`),
    KEY `idx_la_user` (`userID`),
    KEY `idx_la_active` (`isActive`, `endDate`),
    -- Composite for current-role lookups (from migration 020 / #66)
    KEY `idx_leadassign_site_active_end` (`siteID`, `isActive`, `endDate`),
    CONSTRAINT `fk_la_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_la_role` FOREIGN KEY (`roleID`)
        REFERENCES `tblLeadershipRoles` (`roleID`) ON DELETE RESTRICT,
    CONSTRAINT `fk_la_user` FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_la_creator` FOREIGN KEY (`createdByID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_la_updater` FOREIGN KEY (`updatedByID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Leadership role assignments — who holds what role, with term tracking.';


-- #############################################################################
-- SECTION 4: LOGGING TABLES
-- #############################################################################

-- -----------------------------------------------------------------------------
-- 📝 tblActivityLogs — audit trail for all portal activity
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblActivityLogs` (
    `logID`               INT          NOT NULL AUTO_INCREMENT,
    `siteID`              INT          DEFAULT NULL COMMENT 'FK → tblSites.siteID (nullable for pre-bootstrap logs)',
    `userID`              INT          DEFAULT NULL,
    `activityType`        VARCHAR(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
    `activityDescription` TEXT         COLLATE utf8mb4_general_ci,
    `claimID`             INT          DEFAULT NULL,
    `requestHeaders`      LONGTEXT     COLLATE utf8mb4_general_ci
                          COMMENT 'Request headers from the request which triggered the action',
    `sessionID`           VARCHAR(255) COLLATE utf8mb4_general_ci DEFAULT NULL
                          COMMENT 'A FINGERPRINT of the browser session, never its identifier (which is the sign-in cookie): the text sha256: followed by the SHA-256 of the identifier in hexadecimal. The same for every record of one session. It cannot be turned back and is no use for signing in. Written only by Logger::sessionFingerprint() (#622). Empty when there was no session',
    `visitorIP`           VARCHAR(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
    `userAgent`           TEXT         COLLATE utf8mb4_general_ci,
    `sessionDataSnapshot` TEXT         COLLATE utf8mb4_general_ci
                          COMMENT 'A short list of facts about the session, as JSON that starts with format facts-1: signed in or not, the account, the organisation chosen, an account waiting for its second step, an account at a kiosk. Whole numbers and true or false only. NEVER a copy of the session. Written only by Logger::sessionFacts() (#622). Empty when there was no session',
    `timestamp`           DATETIME     DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`logID`),
    KEY `userID`  (`userID`),
    KEY `claimID` (`claimID`),
    CONSTRAINT `tblActivityLogs_ibfk_1` FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`),
    CONSTRAINT `tblActivityLogs_ibfk_2` FOREIGN KEY (`claimID`)
        REFERENCES `tblExpenseClaims` (`claimID`),
    KEY `idx_logs_site` (`siteID`),
    -- 📇 Since migration 270 (#598 item 11): the sign-in failure counts in
    -- RateLimiter read this log on every sign-in try, and had no index.
    KEY `idx_logs_type_ip_time` (`activityType`, `visitorIP`, `timestamp`),
    KEY `idx_logs_type_time` (`activityType`, `timestamp`),
    CONSTRAINT `fk_logs_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Audit trail for all portal activity — login, actions, errors.';


-- -----------------------------------------------------------------------------
-- 🚨 tblErrors — centralised error/warning/notice log (from migration 001)
-- Referenced by core/Logger.php::errorPlatform()
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblErrors` (
    `errorID`        INT           NOT NULL AUTO_INCREMENT COMMENT 'Unique error record identifier',
    `siteID`         INT           DEFAULT NULL COMMENT 'FK → tblSites.siteID (nullable for pre-bootstrap errors)',
    `errorPlatform`  VARCHAR(50)   NOT NULL DEFAULT 'PHP'  COMMENT 'Platform where error occurred (PHP, MySQL, dompdf, MS365, cURL, JS etc)',
    `errorSeverity`  VARCHAR(50)   NOT NULL DEFAULT 'Error' COMMENT 'Severity: Notification, Warning, Error, Fatal',
    `errorCode`      VARCHAR(100)  DEFAULT NULL             COMMENT 'Platform-specific error code',
    `errorTitle`     VARCHAR(500)  DEFAULT NULL             COMMENT 'Short error description',
    `errorDetail`    LONGTEXT      DEFAULT NULL             COMMENT 'Full error detail including backtrace',
    `userID`         INT           DEFAULT NULL             COMMENT 'UserID of logged-in user (NULL if anonymous)',
    `visitorIP`      VARCHAR(100)  DEFAULT NULL             COMMENT 'Client IP (respects CF-Connecting-IP / X-Forwarded-For)',
    `userAgent`      TEXT          DEFAULT NULL             COMMENT 'Browser user-agent',
    `requestURL`     VARCHAR(2048) DEFAULT NULL             COMMENT 'Full request URI',
    `requestHeaders` LONGTEXT      DEFAULT NULL             COMMENT 'JSON-encoded request headers',
    `isResolved`     TINYINT(1)    NOT NULL DEFAULT 0       COMMENT 'Whether admin has reviewed/resolved this error',
    `resolvedAt`     DATETIME      DEFAULT NULL             COMMENT 'When the error was marked resolved',
    `resolvedByID`   INT           DEFAULT NULL             COMMENT 'UserID of admin who resolved this error',
    `createdAt`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the error was logged',
    PRIMARY KEY (`errorID`),
    KEY `idx_errors_platform`  (`errorPlatform`),
    KEY `idx_errors_severity`  (`errorSeverity`),
    KEY `idx_errors_created`   (`createdAt`),
    KEY `idx_errors_resolved`  (`isResolved`),
    KEY `idx_errors_user`      (`userID`),
    KEY `idx_errors_site`     (`siteID`),
    CONSTRAINT `fk_errors_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Centralised error log for all platforms/libraries. See core/Logger.php.';

-- ── from 176_ms365_shared_mailbox.sql (#234) — per-send email audit trail,
-- BOTH mail providers. Also closes the #230 dependency. See that
-- migration's header for the full model-decision rationale.
CREATE TABLE IF NOT EXISTS `tblEmailLog` (
    `emailLogID`      INT           NOT NULL AUTO_INCREMENT COMMENT 'Unique send-log record identifier',
    `siteID`          INT           DEFAULT NULL COMMENT 'The organisation the message was for. Sent at once: the organisation the sending request is working for (Site::id(), which a scheduled job moves with Site::forceContext() while it works for one). Sent later by the mail job from the queue: the queue row''s own organisation, whichever route writes the line (Mailer::queueRowSite(), #683, #1006). NULL when a queued message was kept for no organisation, or when the organisation has since been deleted (ON DELETE SET NULL)',
    `provider`        VARCHAR(20)   NOT NULL COMMENT 'The route the attempt was made through: ms365, ms365-shared, google or smtp',
    `fromAddress`     VARCHAR(255)  NOT NULL DEFAULT '' COMMENT 'Effective sender address at send time',
    `toRecipients`    TEXT          NOT NULL COMMENT 'Comma-joined recipient address list',
    `subject`         VARCHAR(500)  NOT NULL DEFAULT '' COMMENT 'Truncated subject line',
    `attachmentCount` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Number of files actually attached',
    `status`          ENUM('sent','failed','queued','held','expired') NOT NULL COMMENT 'sent: a mail service accepted it. failed: it did not go and is not being tried again. queued: kept, and will be tried again. held: kept, waiting for a person or for the mail route to be put right. expired: its use-by moment passed before it could go',
    `httpCode`        SMALLINT      DEFAULT NULL COMMENT 'The number the mail service answered with, when it gave one: an HTTP status from Microsoft 365 or Google, an SMTP reply code from a mail server',
    `errorCode`       VARCHAR(100)  NOT NULL DEFAULT '' COMMENT 'Provider error code, e.g. Graph ErrorAccessDenied',
    `errorDetail`     VARCHAR(500)  NOT NULL DEFAULT '' COMMENT 'Truncated error message. Never token or secret material',
    `sentAt`          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `sentAtUtc`       DATETIME      DEFAULT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): when this attempt was recorded. The hourly limit counts on it. Empty for rows from before migration 213, which are not counted. (sentAt beside it is the database server''s own clock, not UTC.)',
    `recipientCount`  SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'How many addresses the message was for. The hourly limit adds these up',
    PRIMARY KEY (`emailLogID`),
    KEY `idx_emaillog_site_sent` (`siteID`, `sentAt`),
    KEY `idx_emaillog_sent_utc` (`sentAtUtc`),
    CONSTRAINT `fk_emaillog_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Per-send audit trail for outbound email (#234, #230). See _core/Mailer.php::logSend().';


-- #############################################################################
-- SECTION 4B: APP TABLES FROM MIGRATIONS 029-036
-- (announcements, documents, audit trail, TOTP backup codes, workflow engine,
--  tasks — ported from individual migration files. tblMigrations marks them
--  executed, so fresh installs MUST have these tables here too or those
--  apps silently break.)
-- #############################################################################

-- -----------------------------------------------------------------------------
-- 📢 tblAnnouncements — site noticeboard posts (from migration 029)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblAnnouncements` (
    `announcementID` INT          NOT NULL AUTO_INCREMENT,
    `siteID`         INT          NOT NULL DEFAULT 1,
    `title`          VARCHAR(255) NOT NULL,
    `slug`           VARCHAR(200) NOT NULL,
    `body`           TEXT         NOT NULL,
    `priority`       ENUM('normal','important','urgent') NOT NULL DEFAULT 'normal',
    `isPinned`       TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Pinned to top of list and dashboard',
    `publishAt`      DATETIME     DEFAULT NULL COMMENT 'Scheduled publish time (NULL = immediate)',
    `expiresAt`      DATETIME     DEFAULT NULL COMMENT 'Auto-hide after this date (NULL = never)',
    `isPublished`    TINYINT(1)   NOT NULL DEFAULT 0,
    `isDeleted`      TINYINT(1)   NOT NULL DEFAULT 0,
    `emailMembers` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'The author asked for it to be e-mailed to members when it goes live (#1224)',
    `emailLiveAt`  DATETIME DEFAULT NULL COMMENT 'UTC moment it went live while ticked, or was ticked while live; the e-mail window is measured from this or publishAt, never from updatedAt',
    `emailedAt`    DATETIME DEFAULT NULL COMMENT 'UTC moment the e-mails were put in the mail queue; filled once, never cleared by an edit',
    `emailedCount` INT DEFAULT NULL COMMENT 'How many people it was queued for',
    `createdByID`    INT          DEFAULT NULL,
    `updatedByID`    INT          DEFAULT NULL,
    `createdAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`announcementID`),
    UNIQUE KEY `uq_announcement_slug` (`slug`, `siteID`),
    KEY `idx_announcement_site` (`siteID`),
    KEY `idx_announcement_published` (`siteID`, `isPublished`, `isDeleted`, `publishAt`),
    KEY `idx_announcement_pinned` (`siteID`, `isPinned`, `isPublished`, `isDeleted`),
    KEY `idx_announcement_email` (`emailMembers`, `emailedAt`),
    CONSTRAINT `fk_announcement_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_announcement_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_announcement_updater` FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Site announcements / noticeboard posts';


-- -----------------------------------------------------------------------------
-- 📁 tblDocCategories — document library categories / folders (migration 030)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblDocCategories` (
    `categoryID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1,
    `categoryName` VARCHAR(100) NOT NULL,
    `description`  VARCHAR(255) DEFAULT NULL,
    `sortOrder`    INT          NOT NULL DEFAULT 0,
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`categoryID`),
    UNIQUE KEY `uq_doc_cat_name_site` (`categoryName`, `siteID`),
    KEY `idx_doc_cat_site` (`siteID`),
    CONSTRAINT `fk_doccat_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Document library categories / folders';


-- -----------------------------------------------------------------------------
-- 📄 tblDocuments — document library files (migration 030)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblDocuments` (
    `documentID`    INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `categoryID`    INT          DEFAULT NULL,
    `eventID`       INT          DEFAULT NULL COMMENT 'Optional FK → tblEvents — scope this document to a single event (#351, migration 113)',
    `kind`          ENUM('file','link') NOT NULL DEFAULT 'file' COMMENT 'file = an uploaded copy; link = a share address in SharePoint, OneDrive or Google Drive (migration 390)',
    `linkUrl`       VARCHAR(1000) DEFAULT NULL COMMENT 'Share address when kind = link; judged again by DocumentLinks::openAddress() every time it is shown',
    `linkService`   VARCHAR(20)  DEFAULT NULL COMMENT 'sharepoint, onedrive, googledrive or googledocs when kind = link',
    `sourceChangedAtUtc` DATETIME DEFAULT NULL COMMENT 'GOV.UK page: when GOV.UK says it last changed it (a real moment, UTC; migration 515)',
    `sourceCheckedAtUtc` DATETIME DEFAULT NULL COMMENT 'GOV.UK page: when this portal last asked GOV.UK about it (UTC)',
    `sourceState`   VARCHAR(20)  DEFAULT NULL COMMENT 'GOV.UK page, as of the last check: live, changed, withdrawn, moved or gone',
    `title`         VARCHAR(255) NOT NULL,
    `description`   TEXT         DEFAULT NULL,
    `fileName`      VARCHAR(255) NOT NULL COMMENT 'Original upload filename',
    `filePath`      VARCHAR(500) NOT NULL COMMENT 'Path relative to _uploads/documents/',
    `fileSize`      INT          NOT NULL DEFAULT 0 COMMENT 'Size in bytes',
    `mimeType`      VARCHAR(100) DEFAULT NULL,
    `isPublished`   TINYINT(1)   NOT NULL DEFAULT 1,
    `isDeleted`     TINYINT(1)   NOT NULL DEFAULT 0,
    `downloadCount` INT          NOT NULL DEFAULT 0,
    `uploadedByID`  INT          DEFAULT NULL,
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`documentID`),
    KEY `idx_doc_site` (`siteID`),
    KEY `idx_doc_category` (`categoryID`),
    KEY `idx_doc_published` (`siteID`, `isPublished`, `isDeleted`),
    KEY `idx_doc_event_pub` (`eventID`, `isPublished`, `isDeleted`),
    CONSTRAINT `fk_doc_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_doc_category` FOREIGN KEY (`categoryID`) REFERENCES `tblDocCategories` (`categoryID`) ON DELETE SET NULL,
    CONSTRAINT `fk_doc_uploader` FOREIGN KEY (`uploadedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_doc_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents` (`eventID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Document library files';


-- -----------------------------------------------------------------------------
-- 📋 tblAuditTrail — before/after change tracking (migration 031)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblAuditTrail` (
    `auditID`    INT          NOT NULL AUTO_INCREMENT,
    `siteID`     INT          DEFAULT NULL,
    `userID`     INT          DEFAULT NULL,
    `apiKeyID`   INT          DEFAULT NULL COMMENT 'tblApiKeys.keyID when the change arrived via bearer API key (#323 Phase 2)',
    `source`     ENUM('session','apikey') NOT NULL DEFAULT 'session' COMMENT 'Auth channel that made the change (#323 Phase 2)',
    `tableName`  VARCHAR(100) NOT NULL COMMENT 'Affected database table',
    `recordID`   INT          NOT NULL COMMENT 'Primary key of affected record',
    `action`     ENUM('create','update','delete') NOT NULL,
    `fieldName`  VARCHAR(100) DEFAULT NULL COMMENT 'Specific field changed (NULL = whole record)',
    `oldValue`   TEXT         DEFAULT NULL COMMENT 'Previous value (JSON for complex types)',
    `newValue`   TEXT         DEFAULT NULL COMMENT 'New value (JSON for complex types)',
    `changeSet`  JSON         DEFAULT NULL COMMENT 'Full diff: {field: {old, new}} for multi-field changes',
    `ipAddress`  VARCHAR(45)  DEFAULT NULL,
    `createdAt`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`auditID`),
    KEY `idx_audit_table_record` (`tableName`, `recordID`),
    KEY `idx_audit_user` (`userID`),
    KEY `idx_audit_site` (`siteID`),
    KEY `idx_audit_date` (`createdAt`),
    KEY `idx_audit_action` (`action`, `tableName`),
    KEY `idx_audit_apikey` (`apiKeyID`),
    KEY `idx_audit_table_field` (`tableName`, `fieldName`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Detailed audit trail with before/after change tracking';


-- -----------------------------------------------------------------------------
-- 🔑 tblTotpBackupCodes — TOTP recovery codes (migration 032)
-- The matching `totpSecret` + `totpEnabled` columns live inline in
-- the tblUsers CREATE TABLE in SECTION 2.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblTotpBackupCodes` (
    `codeID`    INT          NOT NULL AUTO_INCREMENT,
    `userID`    INT          NOT NULL,
    `codeHash`  VARCHAR(255) NOT NULL COMMENT 'Hashed backup code',
    `isUsed`    TINYINT(1)   NOT NULL DEFAULT 0,
    `usedAt`    DATETIME     DEFAULT NULL,
    `createdAt` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`codeID`),
    KEY `idx_backup_user` (`userID`),
    CONSTRAINT `fk_backup_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='TOTP backup/recovery codes';


-- -----------------------------------------------------------------------------
-- 🛟 tblRestoreHeldRows — rows a restore was about to lose (migration 233, #694)
-- -----------------------------------------------------------------------------
-- A whole-database restore from an OLD-FORM snapshot (one .json per table, no
-- `format` in the manifest) holds back the tables on
-- `DbBackup::WHOLE_DATABASE_ONLY` that it contains, because each records what
-- has already happened. In practice that is three of the four on the list: such
-- a snapshot predates `tblRestoreHeldRows` (migration 233) and cannot hold it. But it still replaces `tblSites` and `tblUsers` — and two of those
-- held-back tables are their children with ON DELETE CASCADE:
--
--     tblSettings.siteID        -> tblSites.siteID        ON DELETE CASCADE
--     tblTotpBackupCodes.userID -> tblUsers.userID        ON DELETE CASCADE
--
-- so the cascade deleted them and nothing put them back. Since migration 231
-- (#677) that silently cost every organisation its postal address, map
-- position, what3words address and support e-mail on any restore of a backup
-- taken before 27 October 2026. The rows now land here instead.
--
-- NO FOREIGN KEY on `siteID` or `userID`, deliberately: a row is here precisely
-- BECAUSE the parent it pointed at has just been deleted. A key would refuse
-- the insert, or a later cascade would delete the very rows this table exists
-- to keep.
--
-- Rows wait until an administrator puts them back or discards them, from the
-- Backup page. Nothing expires on a clock (the owner, 31 October 2026): these
-- rows exist while somebody is mid-recovery, so a timer that deleted them
-- part-way through would be the same silent loss, one step on.
--
-- `GdprEraser` clears this table by `userID` — not optional, because the backup
-- codes make it a second copy of authentication material outside the table
-- erasure protects.
CREATE TABLE IF NOT EXISTS `tblRestoreHeldRows` (
    `heldID`       INT          NOT NULL AUTO_INCREMENT,
    `tableName`    VARCHAR(64)  NOT NULL COMMENT 'The table the row came out of. Only the names on DbBackup''s own allow-list are ever written here',
    `siteID`       INT          DEFAULT NULL COMMENT 'The organisation the row belonged to, copied out of the row so the Backup page can say whose it was. NO foreign key on purpose: the row is here because that organisation''s row has just been deleted',
    `userID`       INT          DEFAULT NULL COMMENT 'The person the row belonged to, copied out of the row so GdprEraser can reach it (#694). NO foreign key, for the same reason as siteID',
    `rowJson`      JSON         DEFAULT NULL COMMENT 'The whole row as it was read, so putting it back writes exactly what was there. EMPTIED the moment the row is put back (#694): a marked row is never offered again and nothing deletes one, so keeping the copy would leave a hash of somebody''s sign-in code, or a stored setting value, here for ever and in every later snapshot. What is kept is the RECORD that it was held and returned - every other column',
    `snapshotName` VARCHAR(255) NOT NULL COMMENT 'Which snapshot was being restored when this row was taken',
    `heldAtUtc`    DATETIME     NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): when the restore took this row',
    `putBackAtUtc` DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC: when an administrator put this row back. NULL means it is still waiting. A row is never deleted by a clock - the owner decided on 31 October 2026 that it waits until somebody clears it',
    PRIMARY KEY (`heldID`),
    KEY `idx_heldrows_user` (`userID`),
    KEY `idx_heldrows_site` (`siteID`),
    KEY `idx_heldrows_waiting` (`tableName`, `putBackAtUtc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Rows a whole-database restore was about to lose to a cascade, kept so somebody can put them back or discard them (#694)';


-- -----------------------------------------------------------------------------
-- 🔄 tblWorkflows — configurable workflow definitions (migration 034)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblWorkflows` (
    `workflowID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1,
    `workflowName` VARCHAR(100) NOT NULL,
    `workflowKey`  VARCHAR(50)  NOT NULL COMMENT 'Machine-readable key (e.g. expense_approval)',
    `description`  VARCHAR(255) DEFAULT NULL,
    `isActive`     TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`workflowID`),
    UNIQUE KEY `uq_workflow_key_site` (`workflowKey`, `siteID`),
    KEY `idx_workflow_site` (`siteID`),
    CONSTRAINT `fk_workflow_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Configurable workflow definitions';


-- -----------------------------------------------------------------------------
-- 🪜 tblWorkflowSteps — ordered stages within a workflow (migration 034)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblWorkflowSteps` (
    `stepID`        INT          NOT NULL AUTO_INCREMENT,
    `workflowID`    INT          NOT NULL,
    `stepOrder`     INT          NOT NULL DEFAULT 1,
    `stepName`      VARCHAR(100) NOT NULL,
    `stepType`      ENUM('approval','review','notification','auto') NOT NULL DEFAULT 'approval',
    `assigneeType`  ENUM('role','user','group') NOT NULL DEFAULT 'role',
    `assigneeValue` VARCHAR(100) DEFAULT NULL COMMENT 'Role name, userID, or groupID',
    `autoAction`    ENUM('approve','reject','escalate') DEFAULT NULL COMMENT 'For auto steps',
    `timeoutHours`  INT          DEFAULT NULL COMMENT 'Auto-escalate after N hours',
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`stepID`),
    KEY `idx_wfstep_assignee` (`assigneeType`, `assigneeValue`),
    KEY `idx_wfstep_workflow` (`workflowID`),
    CONSTRAINT `fk_wfstep_workflow` FOREIGN KEY (`workflowID`) REFERENCES `tblWorkflows` (`workflowID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Ordered steps within a workflow';


-- -----------------------------------------------------------------------------
-- 🏃 tblWorkflowInstances — running workflows tied to a source record (034;
-- subjectLabel/contextJson/currentStepStartedAt/outcome + idx_wfi_site_status
-- folded in from migration 174, #443)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblWorkflowInstances` (
    `instanceID`           INT          NOT NULL AUTO_INCREMENT,
    `workflowID`           INT          NOT NULL,
    `siteID`               INT          NOT NULL DEFAULT 1,
    `tableName`            VARCHAR(100) NOT NULL COMMENT 'Source table (e.g. tblExpenseClaims)',
    `recordID`             INT          NOT NULL COMMENT 'PK of the source record',
    `subjectLabel`         VARCHAR(255) DEFAULT NULL COMMENT 'Display snapshot of the subject for the inbox (#443)',
    `contextJson`          TEXT         DEFAULT NULL COMMENT 'JSON context recorded at start(), e.g. {url: ...} (#443)',
    `currentStep`          INT          NOT NULL DEFAULT 1,
    `currentStepStartedAt` DATETIME     DEFAULT NULL COMMENT 'When the current step became active — drives the timeout sweep (#443)',
    `status`               ENUM('pending','in_progress','completed','cancelled') NOT NULL DEFAULT 'pending',
    `outcome`              ENUM('approved','rejected','cancelled') DEFAULT NULL COMMENT 'Terminal disposition, set alongside status=completed|cancelled (#443)',
    `startedByID`          INT          DEFAULT NULL,
    `startedAt`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completedAt`          DATETIME     DEFAULT NULL,
    PRIMARY KEY (`instanceID`),
    KEY `idx_wfi_workflow` (`workflowID`),
    KEY `idx_wfi_record` (`tableName`, `recordID`),
    KEY `idx_wfi_status` (`status`),
    KEY `idx_wfi_site_status` (`siteID`, `status`),
    CONSTRAINT `fk_wfi_workflow` FOREIGN KEY (`workflowID`) REFERENCES `tblWorkflows` (`workflowID`),
    CONSTRAINT `fk_wfi_starter` FOREIGN KEY (`startedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Running workflow instances linked to source records';


-- -----------------------------------------------------------------------------
-- 📜 tblWorkflowActions — action log for step completions (migration 034;
-- 'commented' enum value folded in from migration 174, #443)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblWorkflowActions` (
    `actionID`   INT          NOT NULL AUTO_INCREMENT,
    `instanceID` INT          NOT NULL,
    `stepID`     INT          NOT NULL,
    `action`     ENUM('approved','rejected','escalated','skipped','commented') NOT NULL,
    `comment`    TEXT         DEFAULT NULL,
    `actedByID`  INT          DEFAULT NULL,
    `actedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`actionID`),
    KEY `idx_wfa_instance` (`instanceID`),
    CONSTRAINT `fk_wfa_instance` FOREIGN KEY (`instanceID`) REFERENCES `tblWorkflowInstances` (`instanceID`) ON DELETE CASCADE,
    CONSTRAINT `fk_wfa_step` FOREIGN KEY (`stepID`) REFERENCES `tblWorkflowSteps` (`stepID`),
    CONSTRAINT `fk_wfa_actor` FOREIGN KEY (`actedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Action log for workflow step completions';


-- -----------------------------------------------------------------------------
-- ✅ tblTasks — recurring tasks + reminders (migration 036)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblTasks` (
    `taskID`             INT          NOT NULL AUTO_INCREMENT,
    `siteID`             INT          NOT NULL DEFAULT 1,
    `title`              VARCHAR(255) NOT NULL,
    `description`        TEXT         DEFAULT NULL,
    `assignedToID`       INT          DEFAULT NULL COMMENT 'FK → tblUsers',
    `createdByID`        INT          DEFAULT NULL,
    `priority`           ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
    `status`             ENUM('pending','in_progress','completed','cancelled') NOT NULL DEFAULT 'pending',
    `dueDate`            DATE         DEFAULT NULL,
    `completedAt`        DATETIME     DEFAULT NULL,

    -- 🔄 Recurrence fields
    `isRecurring`        TINYINT(1)   NOT NULL DEFAULT 0,
    `recurrenceType`     ENUM('daily','weekly','monthly','yearly') DEFAULT NULL,
    `recurrenceInterval` INT          DEFAULT 1 COMMENT 'Every N days/weeks/months/years',
    `recurrenceEndDate`  DATE         DEFAULT NULL COMMENT 'Stop recurring after this date',
    `recurrenceDay` TINYINT UNSIGNED DEFAULT NULL COMMENT 'Day of the month a monthly or yearly series belongs to (31 stays 31 through short months, D-307). NULL = the due date''s own day',
    `parentTaskID`       INT          DEFAULT NULL COMMENT 'FK → tblTasks (parent recurring task)',

    -- 🔔 Reminder fields
    `reminderDate`       DATETIME     DEFAULT NULL COMMENT 'When to send the reminder: a WALL-CLOCK reading on the organisation''s own clock (Site::timezone()), as typed on the form -- NOT a UTC moment. Compared as text with I18n::wallClockNow() (#1041)',
    `reminderSent`       TINYINT(1)   NOT NULL DEFAULT 0,

    `isDeleted`          TINYINT(1)   NOT NULL DEFAULT 0,
    `createdAt`          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`taskID`),
    KEY `idx_task_site` (`siteID`),
    KEY `idx_task_assignee` (`assignedToID`),
    KEY `idx_task_status` (`siteID`, `status`, `isDeleted`),
    KEY `idx_task_due` (`dueDate`, `status`),
    KEY `idx_task_reminder` (`reminderDate`, `reminderSent`),
    KEY `idx_task_parent` (`parentTaskID`),
    CONSTRAINT `fk_task_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_task_assignee` FOREIGN KEY (`assignedToID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_task_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_task_parent` FOREIGN KEY (`parentTaskID`) REFERENCES `tblTasks` (`taskID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Recurring tasks and reminders';


-- #############################################################################
-- SECTION 5: SEED DATA — Settings
-- (ON DUPLICATE KEY preserves existing values)
-- #############################################################################

-- 🏠 Default site (siteID=1) — bootstrap before any FK-dependent seed.
--    A dozen tables (tblEventTypes, tblEventCategories, tblUserSites, …)
--    declare `siteID INT NOT NULL DEFAULT 1` with an FK back to
--    `tblSites(siteID)`. Without this row the SECTION 5B / 6 INSERTs
--    further down trip the FK and the installer's step-3 schema run
--    halts. Originally seeded by migration `015_multisite.sql`; dropped
--    when the migrations were consolidated into this file — restored
--    here. Idempotent: re-runs skip via `WHERE NOT EXISTS`.
INSERT INTO `tblSites` (`siteID`, `siteName`, `siteKey`, `copyrightOrg`, `timezone`)
SELECT 1, 'Portal', 'default', NULL, 'UTC'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `tblSites` WHERE `siteID` = 1);

-- ─── Site settings ───────────────────────────────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('site.name', 'Portal', 0, 'Portal')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('site.tagline', 'Staff and Volunteer Admin Portal', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- 🕰️ There is no `site.timezone` setting any more (#604, migration 217). An
--    organisation's zone is kept in its own row, `tblSites`.`timezone`, and
--    nowhere else. The row below is the mark that says so: while it is
--    absent, Portal\Core\Site::timezone() takes the database for one that
--    has not been through migration 217 and reads the old setting instead.
--
--    IT IS WRITTEN ONLY INTO A DATABASE THAT NEVER HELD THE OLD ARRANGEMENT:
--    one with no `site.timezone` row and no `tblEvents`.`eventTimezone`
--    column. This script is not only run on an empty database. The
--    installer's "carry on with what is there" choice runs it over an OLDER
--    database, then every numbered migration. Written without the test, the
--    mark went in first; migration 217 then found it, took the organisations
--    for already brought into line, skipped its copy and deleted the old
--    setting. Every organisation's zone was lost: pages that had been on
--    Auckland were on UTC, and nothing was listed, because "UTC" is a real
--    zone (found by the independent check, 13 October 2026, on both MySQL
--    versions). With the test, such a database gets no mark here, migration
--    217 does its work, and writes the mark itself.
--    WHAT THE TEST CANNOT SEE: an older database from which somebody had
--    deleted every `site.timezone` row AND which is older than the column
--    (before migration 070). Nothing in such a database says which it is.
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
SELECT 'site.timezoneKeptAt', 'organisation', 0, 'organisation'
  FROM DUAL
 WHERE NOT EXISTS (
           SELECT 1 FROM (
               SELECT `settingID` FROM `tblSettings` WHERE `settingKey` = 'site.timezone'
           ) AS oldSetting
       )
   AND NOT EXISTS (
           SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblEvents' AND COLUMN_NAME = 'eventTimezone'
       )
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('site.defaultFromEmail', '', 0, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('site.replyToEmail', '', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('site.brandLogoURL', '/assets/images/logo.svg', 0, '/assets/images/logo.svg')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('site.footerText', '', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('site.copyrightOrg', 'MWBM Partners Ltd', 0, 'Organisation Name')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('site.copyrightStartYear', '2025', 0, '2025')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Portal settings ─────────────────────────────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('portal.version', '0.8.1', 0, '0.8.1')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('portal.devAccessRoles', '', 0, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('portal.alphaAccessRoles', '', 0, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('portal.betaAccessRoles', '', 0, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Feature toggles ─────────────────────────────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('features.darkModeEnabled', 'true', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('features.timezoneAwareness', 'true', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Auth — general ──────────────────────────────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.method', 'local', 0, 'local')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.allowWordPressLogin', 'false', 0, 'false')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.allowMS365Login', 'false', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.allowGoogleLogin', 'false', 0, 'false')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Auth — two-step sign-in for administrators (D-241): off as shipped ────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.twoStep.requireAdmins', '0', 0, '0')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Auth — rate limiting ────────────────────────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.rateLimit.maxAttempts', '25', 0, '25')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.rateLimit.windowMinutes', '15', 0, '15')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Auth — password policy (from migrations 006 + 041) ─────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.password.minLength', '12', 0, '12')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.password.maxLength', '128', 0, '128')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.password.requireUppercase', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.password.requireLowercase', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.password.requireNumber', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.password.requireSpecial', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.passwordReset.tokenExpiry', '60', 0, '60')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- 🔑 May a member give their OWN account a password (#731, migration 247)?
--    For an account that signs in only through Microsoft, Google or a passkey
--    this is the only route to one: an administrator may not type a password
--    for somebody else (decision D-018, #586), and "forgot password" finds
--    nothing because it joins the sign-in table.
--
--    SEEDED INSTALLATION-WIDE (no `siteID`) AND SWITCHED ON, because it is a
--    recovery route and #499's "fail closed" was built first and locked members
--    out. **The STRICTER level wins** (D-026, quoting D-013): it is offered only
--    where the installation AND the organisation both allow it, so an
--    organisation may add its own row of '0' and may never turn it back on when
--    this row says '0'. That is why `Portal\Core\SelfServicePassword` reads the
--    merged settings and the installation's own layer separately — the merged
--    array lets an organisation's row win, which is right for an ordinary
--    setting and wrong for this one.
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.password.selfAdd', '1', 0, '1')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Auth — may a Microsoft or Google sign-in make a NEW account? (#1042) ────
--    '1' allow (the default, D-185: "nothing changes until somebody chooses"),
--    '0' refuse. The STRICTER level wins, as for `auth.password.selfAdd`: an
--    organisation may add its own row of '0' on Admin, Integrations and may
--    never allow what this row refuses. A MISSING row counts as allow (the
--    opposite of selfAdd, on purpose — see `Portal\Core\SsoNewAccounts`).
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.sso.createAccounts', '1', 0, '1')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Auth — MS365 OAuth credentials (dormant until configured) ───────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.ms365.tenantID', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- 🔓 NOT marked as a secret (isSensitive = 0), since migration 214. It is a
--    yes/no and nothing reads it. It used to be seeded with the mark on while
--    holding the plain text `true`, which is not something the portal can
--    decrypt: one mistaken row that would have stopped every page the day the
--    settings load began decrypting (#497).
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.ms365.tenantOnly', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.ms365.enduser.clientID', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.ms365.enduser.clientSecret', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.ms365.enduser.redirectURI', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.ms365.appwide.clientID', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.ms365.appwide.clientSecret', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.ms365.appwide.redirectURI', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.ms365.defaultFrom', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.ms365.defaultReplyTo', '', 0, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Auth — Captcha ──────────────────────────────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.recaptcha.siteKey', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.recaptcha.secretKey', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.recaptcha.version', 'v2', 0, 'v2')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.turnstile.siteKey', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.turnstile.secretKey', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.hcaptcha.siteKey', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.hcaptcha.secretKey', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.recaptcha.v3.action', 'submit', 0, 'submit')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.recaptcha.v3.threshold', '0.5', 0, '0.5')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.captcha.priority', 'turnstile,recaptcha,hcaptcha', 0, 'turnstile,recaptcha,hcaptcha')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Auth — Google OAuth ─────────────────────────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.google.clientID', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.google.clientSecret', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.google.redirectURI', '', 1, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.google.hostedDomain', '', 0, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Auth — WebAuthn ────────────────────────────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.webauthn.rpName', '', 0, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('auth.webauthn.rpID', '', 0, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Multisite settings (from migration 015) ────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('multisite.enabled', 'false', 0, 'false')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('multisite.detectionMode', 'session', 0, 'session')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── i18n settings (from migration 012) ─────────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('i18n.defaultLocale', 'en', 0, 'en')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('i18n.enabled', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Mail settings ───────────────────────────────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('mail.defaultFromName', 'Portal', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('mail.defaultFromAddress', '', 0, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('mail.defaultReplyTo', '', 0, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('mail.useGraphAPI', 'true', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('mail.sendFromSharedMailbox', 'true', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('mail.provider', 'ms365', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('mail.google.serviceAccountKeyFile', '', 1, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('mail.google.delegateUser', '', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Notification settings ───────────────────────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('notifications.allowSMS', 'false', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('notifications.allowEmail', 'true', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('notifications.enableDigestMode', 'true', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('notifications.senderName', 'Portal Notifications', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('notifications.digestEnabled', 'true', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('notifications.digestDay', 'monday', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Expenses app settings ───────────────────────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('expenses.enabled', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('expenses.displayName', 'Expense Claims', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('expenses.displayIcon', 'fa-solid fa-receipt', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('expenses.brandColor', '#007B55', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('expenses.approvalThreshold', '500.00', 0, '500.00')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('expenses.requireTreasuryApproval', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('expenses.followUpDays', '7', 0, '7')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('expenses.emailNotifications', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── API endpoint toggles ────────────────────────────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('api.expenses.list.enabled', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('api.expenses.stats.enabled', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('api.expenses.attachments.enabled', 'true', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('api.expenses.update-status.enabled', 'false', 0, 'false')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- NOTE: seeded 'true' to match migration 147, which added the version 1 write
-- endpoints and deliberately switched this on. It used to be seeded 'false'
-- here and 'true' there; because portal-wide settings could not be
-- de-duplicated (see migration 187) the later row simply won, so 'true' is
-- what every install has actually been running. Seeding it correctly here
-- means no migration has to reach in and change an existing value.
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('api.expenses.delete.enabled', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── The app switches ────────────────────────────────────────────────────────
-- This heading read "Future app toggles (disabled by default)" until
-- 3 November 2026 (#481), and by then it was untrue of the rows under it: the
-- apps were built, and migration 225 brought the seeded values into line with
-- what the portal can actually do. The stale heading mattered because it is
-- the sentence somebody reads before deciding whether a value here is
-- deliberate. The apps still shipped off are the ones needing a paid account
-- or an outside service, and each says so where it is seeded.
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('attendance.enabled', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('attendance.displayName', 'Attendance', 0, 'Attendance')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('attendance.displayIcon', 'fa-solid fa-clipboard-list', 0, 'fa-solid fa-clipboard-list')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('attendance.brandColor', '#6f42c1', 0, '#6f42c1')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('calendar.enabled', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('calendar.displayName', 'Calendar', 0, 'Calendar')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('calendar.displayIcon', 'fa-solid fa-calendar-days', 0, 'fa-solid fa-calendar-days')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('calendar.brandColor', '#0d6efd', 0, '#0d6efd')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- Default calendar view (matches migration 042 — issue #136).
-- Valid values: day | week | weekdays | weekend | month | year | list
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('calendar.defaultView', 'month', 0, 'month')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- 🔁 How big a repeating series may be (migration 227).
--
-- A repeat rule with no end date and no "repeat N times" is endless, and every
-- date it produces is a real row in `tblEvents` created inside ONE web request
-- on shared hosting. So there has to be a stop. These two rows are where it is
-- set, rather than in the code: a church with one Sunday service and a school
-- with a daily registration period want different numbers, and this portal is
-- a product rather than one customer's installation.
--
-- These are the installation-wide defaults (no siteID). An organisation that
-- wants its own writes a row with its own siteID, from
-- /admin/settings/repeats; the settings loader lets a site row overwrite the
-- installation-wide one.
--
-- `Portal\Core\EventRecurrence::limitsFrom()` is the ONE place these are read.
-- It falls back to its own defaults for anything unusable, 0 included — a
-- ceiling of none would make the repeat controls appear to work and silently
-- produce nothing. It also refuses to honour more than 1,000 dates or 10 years
-- however these rows are edited; that stop is in the class, because it is not
-- a customer's choice.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'calendar.repeat.maxOccurrences', '200', '200', 0),
    (NULL, 'calendar.repeat.maxYears',       '3',   '3',   0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('leadership.enabled', 'true', 0, 'true')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('leadership.displayName', 'Leadership', 0, 'Leadership')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('leadership.displayIcon', 'fa-solid fa-crown', 0, 'fa-solid fa-crown')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('leadership.brandColor', '#d4af37', 0, '#d4af37')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
VALUES ('preachingplan.enabled', 'false', 0, 'false')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;


-- #############################################################################
-- SECTION 5B: SEED DATA — Calendar event types, categories
-- (from migration 008)
-- #############################################################################

-- ─── Default event types ───────────────────────────────────────────────────
INSERT INTO `tblEventTypes` (`typeName`, `typeSlug`, `sortOrder`) VALUES
    ('Worship Service', 'worship-service', 1),
    ('Prayer Meeting', 'prayer-meeting', 2),
    ('Bible Study', 'bible-study', 3),
    ('Social Event', 'social-event', 4),
    ('Community Outreach', 'community-outreach', 5),
    ('Conference', 'conference', 6),
    ('Workshop', 'workshop', 7),
    ('Meeting', 'meeting', 8),
    ('Other', 'other', 99)
ON DUPLICATE KEY UPDATE `typeName` = VALUES(`typeName`);

-- ─── Sub-types for Worship Service ─────────────────────────────────────────
INSERT INTO `tblEventTypes` (`parentID`, `typeName`, `typeSlug`, `sortOrder`) VALUES
    ((SELECT t.typeID FROM (SELECT typeID FROM `tblEventTypes` WHERE typeSlug = 'worship-service') t), 'Sabbath School', 'sabbath-school', 1),
    ((SELECT t.typeID FROM (SELECT typeID FROM `tblEventTypes` WHERE typeSlug = 'worship-service') t), 'Divine Service', 'divine-service', 2),
    ((SELECT t.typeID FROM (SELECT typeID FROM `tblEventTypes` WHERE typeSlug = 'worship-service') t), 'Family Worship', 'family-worship', 3),
    ((SELECT t.typeID FROM (SELECT typeID FROM `tblEventTypes` WHERE typeSlug = 'worship-service') t), 'Afternoon Service', 'afternoon-service', 4),
    ((SELECT t.typeID FROM (SELECT typeID FROM `tblEventTypes` WHERE typeSlug = 'worship-service') t), 'Vespers', 'vespers', 5)
ON DUPLICATE KEY UPDATE `typeName` = VALUES(`typeName`);

-- ─── Default event categories ──────────────────────────────────────────────
INSERT INTO `tblEventCategories` (`categoryName`, `categorySlug`, `sortOrder`) VALUES
    ('Church Service', 'church-service', 1),
    ('Community', 'community', 2),
    ('Youth', 'youth', 3),
    ('Children', 'children', 4),
    ('Music', 'music', 5),
    ('Education', 'education', 6),
    ('Administration', 'administration', 7),
    ('Special Event', 'special-event', 8)
ON DUPLICATE KEY UPDATE `categoryName` = VALUES(`categoryName`);


-- #############################################################################
-- SECTION 6: SEED DATA — Routes
-- (ON DUPLICATE KEY updates targetFile so routes stay current)
-- #############################################################################

-- ─── Core pages ──────────────────────────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('dashboard', 'dashboard/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('login', 'auth/login/index.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ─── Auth — forgot/reset password, account ───────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('forgot-password', 'auth/forgot-password/index.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('forgot-password/save', 'auth/forgot-password/save.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('reset-password', 'auth/reset-password/index.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('reset-password/save', 'auth/reset-password/save.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('account', 'auth/account/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('account/save', 'auth/account/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('account/change-password', 'auth/account/change-password.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 🔑 "Add a password to my own account" (#731, migration 247): the form and
--    its handler. Both protected, so only a signed-in person reaches them; each
--    then asks `Portal\Core\SelfServicePassword` whether THIS person may go on,
--    which also requires a sign-in no more than five minutes old.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('account/add-password', 'auth/account/add-password.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('account/add-password-save', 'auth/account/add-password-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 🪦 account/linked-accounts route removed — target file was never
--    created; clicking the link 404s. Removed from this schema and
--    DELETEd on existing installs by migration 058. See issue #205.
--    Re-add here AND remove the DELETE in 058 if/when the page is built.

-- 🔐 WebAuthn AJAX endpoint (POSTed from the login form). isProtected=0
--    because it runs during login (pre-auth). See issue #206.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('login/webauthn', 'auth/login/webauthn.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('account/unlink', 'auth/account/unlink.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('account/webauthn', 'auth/account/webauthn.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('account/webauthn/delete', 'auth/account/webauthn-delete.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ─── Expenses ────────────────────────────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('expenses/submit', 'expenses/submit/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('expenses/submit/save', 'expenses/submit/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('expenses/approve', 'expenses/approve/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('expenses/approve/save', 'expenses/approve/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('expenses/treasury', 'expenses/treasury/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('expenses/treasury/save', 'expenses/treasury/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('expenses/view', 'expenses/view/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 📥 Opening one receipt of a claim (#867, migration 278). Who may open it is
--    who may open the claim (Portal\Core\ExpenseRules); this row must stay in
--    step with web/_sql/278_expense_receipt_route.sql.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('expenses/receipt', 'expenses/view/receipt.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

-- 📄 Opening a claim's own generated PDF (#954, migration 292). The same rule
--    as a receipt (Portal\Core\ExpenseRules); this row must stay in step with
--    web/_sql/292_expense_claim_pdf_route.sql.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('expenses/claim-pdf', 'expenses/view/claim-pdf.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

-- ✏️ Changing a claim nobody has decided on yet (#651, migration 223). The
--    rule about when that is allowed is in Portal\Core\ExpenseRules; these
--    two rows must stay in step with web/_sql/223_expenses_edit_routes.sql.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('expenses/edit', 'expenses/edit/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('expenses/edit/save', 'expenses/edit/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ─── Settings ────────────────────────────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('settings', 'settings/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('settings/save', 'settings/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ─── Admin ───────────────────────────────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('admin/migrations', 'admin/migrations/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('admin/integrations', 'admin/integrations/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('admin/upgrade', 'admin/upgrade.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ─── Multi-site (from migration 015) ────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('admin/sites', 'admin/sites/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('admin/sites/save', 'admin/sites/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('admin/sites/users', 'admin/sites/users.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- Logos page and its save handler (migration 350).
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/sites/logos',      'admin/sites/logos.php',      1),
    ('admin/sites/logos/save', 'admin/sites/logos-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('site/switch', 'site/switch.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ─── Which organisation (from migration 212, #502) ──────────────────────────
-- The chooser a person with several organisations sees after signing in, and
-- the set-up page where a global administrator chooses how organisations are
-- told apart, with its save handler. The statement is migration 212's own.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('site/choose',            'site/choose.php',            1),
    ('admin/sites/setup',      'admin/sites/setup.php',      1),
    ('admin/sites/setup/save', 'admin/sites/setup-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ─── Help Centre ─────────────────────────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('help', 'help/index.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('help/getting-started', 'help/getting-started.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('help/expenses', 'help/expenses.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('help/approvals', 'help/approvals.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('help/treasury', 'help/treasury.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('help/admin', 'help/admin.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('help/faq', 'help/faq.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('help/translations', 'help/translations.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('help/calendar', 'help/calendar.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('help/noticeboard', 'help/noticeboard.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ─── Calendar ───────────────────────────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar', 'calendar/index.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar/event', 'calendar/event.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar/manage', 'calendar/manage/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar/manage/save', 'calendar/manage/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar/manage/delete', 'calendar/manage/delete.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar/manage/series', 'calendar/manage/series.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar/manage/series-edit', 'calendar/manage/series-edit.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 🔁 from 232_series_repattern.sql (#669) — changing a whole series' pattern.
--    The page handles its own form posts, like series-edit above, so there is
--    no separate save address: the preview and the change must be worked out by
--    the same code from the same facts, or somebody could confirm one thing and
--    have another happen.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar/manage/series-repattern', 'calendar/manage/series-repattern.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar/manage/types', 'calendar/manage/types.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar/manage/month-themes', 'calendar/manage/month-themes.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar/export', 'calendar/export.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar/rsvp', 'calendar/rsvp.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ─── Attendance ────────────────────────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('attendance', 'attendance/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('attendance/record', 'attendance/record.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('attendance/record/save', 'attendance/record/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('attendance/record/delete', 'attendance/record/delete.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('attendance/manage', 'attendance/manage/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('attendance/manage/save', 'attendance/manage/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('attendance/report', 'attendance/report.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ─── Leadership ──────────────────────────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('leadership', 'leadership/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('leadership/assign', 'leadership/assign.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('leadership/save', 'leadership/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('leadership/delete', 'leadership/delete.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('leadership/history', 'leadership/history.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('leadership/manage', 'leadership/manage/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('leadership/manage/save', 'leadership/manage/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ─── CSV Export Endpoints ────────────────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('expenses/api/export', 'expenses/api/export.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('attendance/export', 'attendance/export.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('leadership/export', 'leadership/export.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('admin/activity/export', 'admin/activity/export.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('admin/users/export', 'admin/users/export.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('admin/users/import', 'admin/users/import.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);


-- #############################################################################
-- SECTION 6B: ROUTES + SEEDS FROM MIGRATIONS 029-036
-- (announcements, documents, audit, 2FA, workflows, tasks — matches the
--  table definitions added in SECTION 4B above)
-- #############################################################################

-- ─── Announcements (migration 029) ──────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('announcements', 'announcements/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('announcements/view', 'announcements/view.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('announcements/manage', 'announcements/manage.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('announcements/save', 'announcements/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('announcements/delete', 'announcements/delete.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('announcements.enabled', 'true', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('announcements.displayName', 'Announcements', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('announcements.displayIcon', 'fa-solid fa-bullhorn', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('announcements.brandColor', '#fd7e14', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Documents (migration 030) ──────────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('documents', 'documents/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('documents/upload', 'documents/upload.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('documents/download', 'documents/download.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('documents/delete', 'documents/delete.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('documents/categories', 'documents/categories.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('documents.enabled', 'true', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('documents.displayName', 'Documents', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('documents.displayIcon', 'fa-solid fa-folder-open', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('documents.brandColor', '#6f42c1', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('documents.maxFileSize', '10485760', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Audit trail (migration 031) ────────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('admin/audit', 'admin/audit/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ─── TOTP / 2FA (migration 032) ─────────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('auth/2fa/verify', 'auth/2fa/verify.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('auth/2fa/setup', 'auth/2fa/setup.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('auth/2fa/disable', 'auth/2fa/disable.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('auth.totpEnabled', 'true', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('auth.totpIssuer', 'WebMS Portal', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ─── Workflow engine (migration 034) ────────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('admin/workflows', 'admin/workflows/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('admin/workflows/save', 'admin/workflows/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 📋 Seed default expense-approval workflow (siteID=1 row required, seeded
--    in SECTION 5 above). Idempotent via the (workflowKey, siteID) unique key.
INSERT INTO `tblWorkflows` (`siteID`, `workflowName`, `workflowKey`, `description`)
VALUES (1, 'Expense Approval', 'expense_approval', 'Default expense claim approval workflow')
ON DUPLICATE KEY UPDATE `workflowName` = VALUES(`workflowName`);

-- ─── Tasks / reminders (migration 036) ──────────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('tasks', 'tasks/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('tasks/save', 'tasks/save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('tasks/complete', 'tasks/complete.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('tasks.enabled', 'true', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('tasks.displayName', 'Tasks', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('tasks.displayIcon', 'fa-solid fa-list-check', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`)
VALUES ('tasks.brandColor', '#20c997', 0, NULL)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;


-- #############################################################################
-- SECTION 7: MARK ALL MIGRATIONS AS EXECUTED
-- Prevents the web-based Migrator from re-running individual migration files
-- #############################################################################

INSERT INTO `tblMigrations` (`filename`) VALUES ('000_create_migrations_table.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('001_create_tblErrors.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('002_create_expense_support_tables.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('003_add_missing_settings.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('004_seed_routes.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('005_add_help_routes_and_dev_settings.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('006_local_auth_enhancement.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('007_admin_routes.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('008_calendar_events_schema.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('009_attendance_schema.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('010_expenses_phase6.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('011_auth_phase7.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('012_i18n_phase8.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('013_help_translations_route.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('014_admin_integrations_route.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('015_multisite.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('016_google_mail.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('017_leadership.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('018_multisite_fixes.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('019_slug_uniqueness_multisite.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('020_composite_indexes.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('021_display_format_settings.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('022_expense_withdrawal.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('023_series_bulk_edit_route.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('024_csv_export_routes.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('025_install_upgrade_route.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('026_notification_preferences.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('027_user_import_route.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('028_event_rsvp.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('029_announcements.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('030_document_library.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('031_audit_trail.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('032_totp_2fa.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('033_reports.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('034_workflow_engine.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('035_api_expansion.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('036_tasks_reminders.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('037_site_favicon.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('038_branding_powered_by.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('039_prayer_requests.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('040_captcha_providers.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('041_password_policy_hardening.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('042_calendar_default_view.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('043_calendar_categories_and_month_themes.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('044_robots_and_ai_indexing_settings.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('045_ratelimit_username_setting.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('046_audit_retention_settings.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('047_2fa_trusted_devices.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('048_privacy_gdpr.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('049_rest_api_expansion.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('050_notification_prefs_ui.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('051_email_templates.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('052_bulk_importers.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('053_local_accounts_columns.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('054_events_deleted_at.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('055_admin_upgrade_route_fix.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('056_remove_redundant_api_routes.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('057_remove_dead_linked_accounts_route.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('058_login_webauthn_route.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('059_fix_api_expenses_delete_isSensitive.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('060_portal_versioning_and_maintenance.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('061_security_headers.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('062_help_support_route.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('063_rollout_pilot_mode.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('064_backup_freshness_check.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('065_admin_backup_ui.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/maintenance/backup', 'admin/maintenance/backup.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('066_system_health.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/maintenance/health', 'admin/maintenance/health.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 🔎 "Check this portal" (#477, migration 249). Read-only: it reports what is
--    inconsistent in this installation's own set-up and never changes a thing.
--    Who may open it is the `portal.check` capability (D-017), not a role
--    written into the page.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/check', 'admin/check/index.php', 1)
ON DUPLICATE KEY UPDATE `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('067_alerts_and_email_admin.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('068_first_run_admin.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('069_tours_and_demo_data.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('070_sabbath_and_timezone.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('071_polish_followups.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('072_email_templates.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/email-templates', 'admin/integrations/email-templates.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('073_app_registry.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('074_rota.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('075_praise_reports.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('praise',     'praise/index.php', 1),
    ('praise/new', 'praise/new.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'praise.enabled',     '1',              '1',              0),
    (NULL, 'praise.displayName', 'Praise Reports', 'Praise Reports', 0),
    (NULL, 'praise.displayIcon', 'fa-solid fa-hands-clapping', 'fa-solid fa-hands-clapping', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('076_milestones.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

CREATE TABLE IF NOT EXISTS `tblUserMilestone` (
    `milestoneID`  INT          NOT NULL AUTO_INCREMENT,
    `userID`       INT          NOT NULL,
    `kind`         ENUM('birthday','anniversary','baptism','joining','wedding','other') NOT NULL DEFAULT 'other',
    `label`        VARCHAR(100) DEFAULT NULL,
    `monthDay`     CHAR(5)      NOT NULL,
    `originYear`   INT          DEFAULT NULL,
    `privacy`      ENUM('private','team','members','public') NOT NULL DEFAULT 'team',
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`milestoneID`),
    KEY `idx_milestone_user` (`userID`),
    KEY `idx_milestone_md`   (`monthDay`),
    CONSTRAINT `fk_milestone_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('milestones',      'milestones/index.php',  1),
    ('milestones/me',   'milestones/me.php',     1),
    ('milestones/save', 'milestones/save.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'milestones.enabled',           '1', '1', 0),
    (NULL, 'milestones.digest_recipients', '',  '',  0),
    (NULL, 'milestones.displayName',       'Milestones', 'Milestones', 0),
    (NULL, 'milestones.displayIcon',       'fa-solid fa-cake-candles', 'fa-solid fa-cake-candles', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('077_care.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

CREATE TABLE IF NOT EXISTS `tblCareCase` (
    `caseID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `personUserID`  INT          DEFAULT NULL,
    `personName`    VARCHAR(255) DEFAULT NULL,
    `category`      ENUM('illness','hospital','bereavement','family','transition','other') NOT NULL DEFAULT 'other',
    `summary`       VARCHAR(500) DEFAULT NULL COMMENT 'What the case is about. EMPTIABLE on purpose (#715, migration 240): an erasure empties it, as it already empties the visit notes, and a NOT NULL column cannot be emptied',
    `status`        ENUM('active','resolved','long-term') NOT NULL DEFAULT 'active',
    `openedByID`    INT          DEFAULT NULL,
    `openedByName`  VARCHAR(255) DEFAULT NULL COMMENT 'The name of whoever opened the case, written when it is opened. KEPT when that person is erased, by decision D-110 of the owner (#703, migration 272)',
    `openedAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `closedAt`      DATETIME     DEFAULT NULL,
    PRIMARY KEY (`caseID`),
    KEY `idx_care_case_site_status` (`siteID`, `status`),
    KEY `idx_care_case_person` (`personUserID`),
    CONSTRAINT `fk_care_case_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_care_case_person` FOREIGN KEY (`personUserID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_care_case_opener` FOREIGN KEY (`openedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblCareVisit` (
    `visitID`       INT      NOT NULL AUTO_INCREMENT,
    `caseID`        INT      NOT NULL,
    `visitedByID`   INT      DEFAULT NULL COMMENT 'Who made the visit. KEPT when that person is erased (D-016, #703, migration 272); their name is on visitedByName, because their own account is emptied. Empty only on a visit whose visitor was erased before that change.',
    `visitedByName` VARCHAR(255) DEFAULT NULL COMMENT 'The name of whoever made the visit, written when the visit is recorded. KEPT when that person is erased, by decision D-016 of the owner (#703, migration 272): a pastoral record must still say who made the visit',
    `visitedAt`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `kind`          ENUM('visit','call','message','prayer','other') NOT NULL DEFAULT 'visit',
    `notes`         TEXT     DEFAULT NULL,
    `followUpAt`    DATE     DEFAULT NULL,
    `followUpAssignedToID` INT DEFAULT NULL,
    `createdAt`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`visitID`),
    KEY `idx_care_visit_case` (`caseID`),
    KEY `idx_care_visit_visitor` (`visitedByID`),
    KEY `idx_care_visit_followup` (`followUpAt`, `followUpAssignedToID`),
    CONSTRAINT `fk_care_visit_case` FOREIGN KEY (`caseID`) REFERENCES `tblCareCase` (`caseID`) ON DELETE CASCADE,
    CONSTRAINT `fk_care_visit_visitor` FOREIGN KEY (`visitedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE RESTRICT,
    CONSTRAINT `fk_care_visit_assignee` FOREIGN KEY (`followUpAssignedToID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblCareAccessLog` (
    `accessID`   INT      NOT NULL AUTO_INCREMENT,
    `caseID`     INT      NOT NULL,
    `viewerID`   INT      NOT NULL,
    `viewedAt`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`accessID`),
    KEY `idx_care_access_case` (`caseID`),
    KEY `idx_care_access_viewer` (`viewerID`),
    CONSTRAINT `fk_care_access_case` FOREIGN KEY (`caseID`) REFERENCES `tblCareCase` (`caseID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('care',           'care/index.php',     1),
    ('care/case',      'care/case.php',      1),
    ('care/case-save', 'care/case-save.php', 1),
    ('care/visit-save','care/visit-save.php',1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'care.enabled',           '0', '0', 0),
    (NULL, 'care.redact_after_days', '90','90', 0),
    (NULL, 'care.displayName',       'Care Register', 'Care Register', 0),
    (NULL, 'care.displayIcon',       'fa-solid fa-hand-holding-heart', 'fa-solid fa-hand-holding-heart', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('078_visitors.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

CREATE TABLE IF NOT EXISTS `tblVisitor` (
    `visitorID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`           INT          NOT NULL DEFAULT 1,
    `fullName`         VARCHAR(255) NOT NULL,
    `email`            VARCHAR(255) DEFAULT NULL,
    `phone`            VARCHAR(50)  DEFAULT NULL,
    `firstVisitedAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `source`           ENUM('in-person','public-form','referral','website','other') NOT NULL DEFAULT 'in-person',
    `assignedToID`     INT          DEFAULT NULL,
    `status`           ENUM('new','in-touch','converted','lost') NOT NULL DEFAULT 'new',
    `notes`            TEXT         DEFAULT NULL,
    `convertedUserID`  INT          DEFAULT NULL,
    `createdByID`      INT          DEFAULT NULL,
    `createdAt`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`visitorID`),
    KEY `idx_visitor_site_status` (`siteID`, `status`),
    KEY `idx_visitor_assignee` (`assignedToID`),
    CONSTRAINT `fk_visitor_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_visitor_assignee` FOREIGN KEY (`assignedToID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_visitor_converted` FOREIGN KEY (`convertedUserID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_visitor_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblVisitorContact` (
    `contactID`     INT      NOT NULL AUTO_INCREMENT,
    `visitorID`     INT      NOT NULL,
    `contactedByID` INT      DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `contactedAt`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `method`        ENUM('visit','call','email','text','other') NOT NULL DEFAULT 'call',
    `summary`       TEXT     DEFAULT NULL,
    `nextContactAt` DATE     DEFAULT NULL,
    PRIMARY KEY (`contactID`),
    KEY `idx_visitor_contact_visitor` (`visitorID`),
    KEY `idx_visitor_contact_next` (`nextContactAt`),
    CONSTRAINT `fk_visitor_contact_visitor` FOREIGN KEY (`visitorID`) REFERENCES `tblVisitor` (`visitorID`) ON DELETE CASCADE,
    CONSTRAINT `fk_visitor_contact_by` FOREIGN KEY (`contactedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('visitors',              'visitors/index.php',         1),
    ('visitors/new',          'visitors/new.php',           1),
    ('visitors/save',         'visitors/save.php',          1),
    ('visitors/profile',      'visitors/profile.php',       1),
    ('visitors/contact-save', 'visitors/contact-save.php',  1),
    ('visitors/my-follow-ups','visitors/my-follow-ups.php', 1),
    ('visit',                 'visitors/public-form.php',   0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'visitors.enabled',                   '1', '1', 0),
    (NULL, 'visitors.followup_initial_days',     '7',  '7',  0),
    (NULL, 'visitors.public_capture_enabled',    '0',  '0',  0),
    (NULL, 'visitors.displayName',               'Visitor Tracking', 'Visitor Tracking', 0),
    (NULL, 'visitors.displayIcon',               'fa-solid fa-user-plus', 'fa-solid fa-user-plus', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('079_directory.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('directory',             'directory/index.php',   1),
    ('directory/profile',     'directory/profile.php', 1),
    ('directory/my-settings', 'directory/me.php',      1),
    ('directory/save',        'directory/save.php',    1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'directory.enabled',     '1', '1', 0),
    (NULL, 'directory.displayName', 'Member Directory', 'Member Directory', 0),
    (NULL, 'directory.displayIcon', 'fa-solid fa-address-book', 'fa-solid fa-address-book', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('080_ical_feed.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- `tblUsers.calendarToken` + `idx_user_calendar_token` (migration 080) are
-- folded directly into the `tblUsers` CREATE TABLE above — no ALTER needed
-- for a fresh install; the guarded migration 080 handles a stale replay.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('calendar.ics',          'calendar/feed.php',         0),
    ('account/calendar-feed', 'calendar/account-feed.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('081_sabbath_admin.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/settings/sabbath', 'admin/settings/sabbath/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

CREATE TABLE IF NOT EXISTS `tblRotaRoleType` (
    `roleTypeID`  INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL DEFAULT 1,
    `name`        VARCHAR(100) NOT NULL,
    `description` VARCHAR(255) DEFAULT NULL,
    `colorHex`    VARCHAR(7)   NOT NULL DEFAULT '#5e6ad2',
    `isActive`    TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`roleTypeID`),
    UNIQUE KEY `uq_rota_role_name_site` (`name`, `siteID`),
    KEY `idx_rota_role_site` (`siteID`),
    CONSTRAINT `fk_rota_role_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblRotaSlot` (
    `slotID`        INT      NOT NULL AUTO_INCREMENT,
    `siteID`        INT      NOT NULL DEFAULT 1,
    `roleTypeID`    INT      NOT NULL,
    `slotDate`      DATE     NOT NULL,
    `startTime`     TIME     DEFAULT NULL,
    `endTime`       TIME     DEFAULT NULL,
    `assignedToID`  INT      DEFAULT NULL,
    `notes`         VARCHAR(500) DEFAULT NULL,
    `reminderSentAt` DATETIME DEFAULT NULL,
    `createdByID`   INT      DEFAULT NULL,
    `createdAt`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`slotID`),
    KEY `idx_rota_slot_site_date` (`siteID`, `slotDate`),
    KEY `idx_rota_slot_role` (`roleTypeID`),
    KEY `idx_rota_slot_assignee` (`assignedToID`),
    CONSTRAINT `fk_rota_slot_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_rota_slot_role` FOREIGN KEY (`roleTypeID`) REFERENCES `tblRotaRoleType` (`roleTypeID`) ON DELETE CASCADE,
    CONSTRAINT `fk_rota_slot_assignee` FOREIGN KEY (`assignedToID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_rota_slot_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblRotaSwapRequest` (
    `swapID`           INT      NOT NULL AUTO_INCREMENT,
    `slotID`           INT      NOT NULL,
    `requestedByID`    INT      DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `targetUserID`     INT      DEFAULT NULL,
    `status`           ENUM('pending','accepted','declined','cancelled') NOT NULL DEFAULT 'pending',
    `requestMessage`   VARCHAR(500) DEFAULT NULL,
    `responseMessage`  VARCHAR(500) DEFAULT NULL,
    `respondedAt`      DATETIME DEFAULT NULL,
    `createdAt`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `createdAtUtc`     DATETIME DEFAULT NULL COMMENT 'A MOMENT IN UTC (#989, migration 298): when the request was made, written with UTC_TIMESTAMP() by RotaSwaps::request(). The per-day limit (D-171) counts a member''s requests since the start of the organisation''s own day by this column. Empty for a request made before migration 298, which the count leaves out',
    PRIMARY KEY (`swapID`),
    KEY `idx_rota_swap_slot` (`slotID`),
    KEY `idx_rota_swap_requester` (`requestedByID`),
    KEY `idx_rota_swap_target` (`targetUserID`),
    CONSTRAINT `fk_rota_swap_slot` FOREIGN KEY (`slotID`) REFERENCES `tblRotaSlot` (`slotID`) ON DELETE CASCADE,
    CONSTRAINT `fk_rota_swap_requester` FOREIGN KEY (`requestedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_rota_swap_target` FOREIGN KEY (`targetUserID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('rota',             'rota/index.php',        1),
    ('rota/manage',      'rota/manage.php',       1),
    ('rota/role-types',  'rota/role-types.php',   1),
    ('rota/slot-save',   'rota/slot-save.php',    1),
    ('rota/swap',        'rota/swap.php',         1),
    ('rota/swap-respond','rota/swap-respond.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'rota.enabled',              '1', '1', 0),
    (NULL, 'rota.reminder_days_before', '3', '3', 0),
    (NULL, 'rota.allow_open_swap',      '1', '1', 0),
    (NULL, 'rota.displayName',          'Duty Roster', 'Duty Roster', 0),
    (NULL, 'rota.displayIcon',          'fa-solid fa-calendar-week', 'fa-solid fa-calendar-week', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/apps', 'admin/apps/index.php', 1),
    -- 📱 Brand-aware PWA manifest (issue #296) — static manifest.json removed
    --    in favour of a brand-aware PHP controller. Browsers fetch this before
    --    login so isProtected=0.
    ('manifest.json', 'manifest.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 🏷️ Product brand layer (issue #296) — system-level brand identity that sits
--    above the existing per-tenant `branding.*` settings. The installer's
--    Step 1.5 "organisation type" pick seeds these to a matching preset; the
--    rows ship with the historical "WebMS Intra" defaults so fresh installs
--    that skip the picker keep current behaviour.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.industry',   '',                                     '',                                     0),
    (NULL, 'product.name',      'WebMS Intra',                          'WebMS Intra',                          0),
    (NULL, 'product.tagline',   'Internal Management System',           'Internal Management System',           0),
    (NULL, 'product.publisher', 'MWBM Partners Ltd (t/a MWservices)',   'MWBM Partners Ltd (t/a MWservices)',   0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- 🌐 product.publisherUrl ships EMPTY (#863, D-160, migration 296): the
--    publisher's website, shown as the "Website" link beside the publisher's
--    name on the API page (/api-docs, from /openapi.json). The installer asks
--    for it on its Web addresses page; empty means no link is shown. It
--    replaces a fixed link to the product's own source repository that used
--    to be written into web/_core/api-spec.json. Judged on every read by
--    Portal\Core\PublisherWebsite.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'product.publisherUrl', '', '', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.i18n.minimum_coverage_for_switcher', '0', '0', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- 🕰️ portal.sabbath.timezone ships EMPTY (#782): empty means each
--    organisation's own time zone (Sabbath::zone(), through Site::zoneFor()).
--    It used to ship as "Europe/London" for every installation. Migration 273
--    changes only the default value of an existing row, never the value in
--    force, because a London already stored may be somebody's choice.
-- 📍 portal.sabbath.location_lat / location_lng ship EMPTY too (#935): empty
--    means each organisation's own map position (Sabbath::place()), and with
--    neither known the fixed times are used. They used to ship as Cambridge's
--    coordinates for every installation. Migration 274 changes only the
--    default value of an existing row, for the same reason as 273.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.sabbath.enabled',              '0',              '0',              0),
    (NULL, 'portal.sabbath.method',               'fixed',          'fixed',          0),
    (NULL, 'portal.sabbath.timezone',             '',               '',               0),
    (NULL, 'portal.sabbath.location_lat',         '',               '',               0),
    (NULL, 'portal.sabbath.location_lng',         '',               '',               0),
    (NULL, 'portal.sabbath.start_offset_minutes', '0',              '0',              0),
    (NULL, 'portal.sabbath.end_offset_minutes',   '0',              '0',              0),
    (NULL, 'portal.sabbath.bypass_critical',      '1',              '1',              0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

CREATE TABLE IF NOT EXISTS `tblTours` (
    `tourID`     INT          NOT NULL AUTO_INCREMENT,
    `tourKey`    VARCHAR(64)  NOT NULL,
    `version`    VARCHAR(20)  NOT NULL,
    `title`      VARCHAR(255) NOT NULL,
    `steps`      TEXT         NOT NULL,
    `isActive`   TINYINT(1)   NOT NULL DEFAULT 1,
    `forRoles`   VARCHAR(255) NOT NULL DEFAULT '',
    `createdAt`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`tourID`),
    UNIQUE KEY `uq_tour_key_version` (`tourKey`, `version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblUserTours` (
    `userTourID`   INT      NOT NULL AUTO_INCREMENT,
    `userID`       INT      NOT NULL,
    `tourID`       INT      NOT NULL,
    `completedAt`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`userTourID`),
    UNIQUE KEY `uq_user_tour` (`userID`, `tourID`),
    KEY `idx_user_tours_user` (`userID`),
    CONSTRAINT `fk_user_tour_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_tour_tour` FOREIGN KEY (`tourID`) REFERENCES `tblTours`(`tourID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/maintenance/demo-data', 'admin/maintenance/demo-data.php', 1),
    ('admin/tours', 'admin/tours/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.demo_mode.enabled',   '0', '0', 0),
    (NULL, 'portal.tours.welcome_active','1', '1', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- 🎯 Tour playback routes (matches migration 082 / #253) — the api/tours/*
-- rows were dead config (ApiRouter never consults tblRoutes for api/* paths;
-- see .claude/CLAUDE.md → "ApiRouter routing trap") and were removed by
-- migration 158 (#373 fold-in dead-route cleanup).

-- 🎛️ Settings group sub-pages (matches migration 083 / #252)
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/settings/alerts',      'admin/settings/group.php', 1),
    ('admin/settings/backups',     'admin/settings/group.php', 1),
    ('admin/settings/headers',     'admin/settings/group.php', 1),
    ('admin/settings/upgrade',     'admin/settings/group.php', 1),
    ('admin/settings/maintenance', 'admin/settings/group.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('help/admin-first-steps', 'help/admin-first-steps.php', 1),
    ('admin/settings/dismiss-first-run', 'admin/settings/dismiss-first-run.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.first_run.dismissed',                '0', '0', 0),
    (NULL, 'portal.first_run.steps.site_branding',      '0', '0', 0),
    (NULL, 'portal.first_run.steps.email_delivery',     '0', '0', 0),
    (NULL, 'portal.first_run.steps.test_backup',        '0', '0', 0),
    (NULL, 'portal.first_run.steps.retention_cron',     '0', '0', 0),
    (NULL, 'portal.first_run.steps.invite_users',       '0', '0', 0),
    (NULL, 'portal.first_run.steps.first_announcement', '0', '0', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/email', 'admin/integrations/email.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.alerts.recipients',       '',                '',                0),
    (NULL, 'portal.alerts.severities',       'Critical,Fatal',  'Critical,Fatal',  0),
    (NULL, 'portal.alerts.cooldown_minutes', '30',              '30',              0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/maintenance/backup-check', 'admin/maintenance/backup-check.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.backups.max_age_hours',    '36', '36', 0),
    (NULL, 'portal.backups.alert_recipients', '',   '',   0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.rollout.pilot_mode', '1', '1', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('help/support', 'help/support.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- The support address is seeded EMPTY (#500, migration 215). It used to be seeded
-- with the address of the product's first customer, so every other customer's
-- Help page told their members to write to somebody else's mailbox. It is typed
-- at Admin, Settings, Organisation. The clause after ON DUPLICATE KEY writes
-- nothing, on purpose: when the installer runs this file over a database that
-- already exists, an address an administrator has saved must not be touched.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.support.email', '', '', 0)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- 🛡️ Baseline security response headers (matches migration 061 / issue #160).
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.headers.strict_transport_security', 'max-age=31536000; includeSubDomains', 'max-age=31536000; includeSubDomains', 0),
    (NULL, 'portal.headers.permissions_policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), magnetometer=(), accelerometer=(), gyroscope=(), browsing-topics=(), interest-cohort=()', 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), magnetometer=(), accelerometer=(), gyroscope=(), browsing-topics=(), interest-cohort=()', 0),
    (NULL, 'portal.headers.coop', 'same-origin', 'same-origin', 0),
    (NULL, 'portal.headers.corp', 'same-origin', 'same-origin', 0),
    (NULL, 'portal.headers.referrer_policy', 'strict-origin-when-cross-origin', 'strict-origin-when-cross-origin', 0),
    (NULL, 'portal.headers.x_frame_options', 'SAMEORIGIN', 'SAMEORIGIN', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- 🔢 Portal version tracking + maintenance gate settings (matches migration 060).
--    Seeded as empty here; the installer writes the actual `portal.installed_version`
--    on step 5 finalisation, and /admin/upgrade updates it on successful migrate.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.installed_version',     '',  '',  0),
    (NULL, 'portal.maintenance.active',    '0', '0', 0),
    (NULL, 'portal.maintenance.message',   '',  '',  0),
    (NULL, 'portal.upgrade.backup.enabled',           '1',  '1',  0),
    (NULL, 'portal.upgrade.backup.keep_last_n',       '10', '10', 0),
    (NULL, 'portal.upgrade.fresh_required_below',     '',   '',   0),
    (NULL, 'portal.upgrade.require_hostname_confirm', '1',  '1',  0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('calendar/manage/import',    'calendar/manage/import.php',    1),
    ('leadership/manage/import',  'leadership/manage/import.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 📨 Email template store (matches migration 051)
CREATE TABLE IF NOT EXISTS `tblEmailTemplates` (
    `templateID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`          INT          DEFAULT NULL,
    `templateKey`     VARCHAR(100) NOT NULL,
    `subject`         VARCHAR(255) NOT NULL,
    `bodyHtml`        MEDIUMTEXT   NOT NULL,
    `description`     VARCHAR(500) DEFAULT NULL,
    `availableTokens` TEXT         DEFAULT NULL,
    `isActive`        TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    -- Worked out by the database: the organisation number, or -1 when the
    -- template applies to every organisation. It exists so the unique key
    -- below can cover portal-wide templates, which siteID alone cannot:
    -- MySQL never treats one empty value as equal to another, so two rows
    -- that both say (empty, 'auth.passwordReset') are not duplicates as far
    -- as a key on siteID is concerned, and every replay of migration 051 added
    -- another copy. VIRTUAL, not STORED, because fk_template_site below is a
    -- foreign key with ON DELETE CASCADE and MySQL refuses one of those on a
    -- table holding a STORED generated column (ERROR 1215). Added by
    -- migration 222; the same arrangement as tblSettings (migration 187).
    `siteScope`       INT AS (COALESCE(`siteID`, -1)) VIRTUAL
                      COMMENT 'Worked out by the database: the organisation number, or -1 when the template applies to every organisation. Exists so the unique key below can cover portal-wide templates, which siteID alone cannot because MySQL never treats one empty value as equal to another.',
    PRIMARY KEY (`templateID`),
    -- Kept as well as the key below: still correct for an organisation's own
    -- template, and fk_template_site needs an index on siteID to stand on.
    UNIQUE KEY `uq_template_site_key` (`siteID`, `templateKey`),
    UNIQUE KEY `uq_template_key_scope` (`templateKey`, `siteScope`),
    KEY `idx_template_key` (`templateKey`),
    CONSTRAINT `fk_template_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='Editable email templates with Mustache-style {{token}} substitution.';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/email-templates',         'admin/email-templates/index.php',  1),
    ('admin/email-templates/edit',    'admin/email-templates/edit.php',   1),
    ('admin/email-templates/save',    'admin/email-templates/save.php',   1),
    ('admin/email-templates/preview', 'admin/email-templates/preview.php',1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 📬 Notification prefs UI gating: REMOVED (#569, migration 225).
-- This block seeded `notifications.deliveryReady` = 'false'. Nothing that sends
-- anything ever read it: it was read in one place, the Notification preferences
-- page, purely to show every member a banner saying notifications were "not yet
-- being sent on this site" — which was untrue, because the mail queue sent them
-- regardless. The banner and the setting are both gone. The whole statement is
-- removed rather than emptied: an INSERT ... VALUES with no rows is a syntax
-- error, which is what a first attempt at this left behind.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('account/notifications',      'auth/account/notifications.php',      1),
    ('account/notifications/save', 'auth/account/notifications-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 🛰️ REST API enable flags (matches migration 049)
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'api.announcements.list.enabled',   'true', 'true', 0),
    (NULL, 'api.attendance.list.enabled',      'true', 'true', 0),
    (NULL, 'api.events.list.enabled',          'true', 'true', 0),
    (NULL, 'api.events.detail.enabled',        'true', 'true', 0),
    (NULL, 'api.users.list.enabled',           'true', 'true', 0),
    (NULL, 'api.users.suggest.enabled',        'true', 'true', 0),
    (NULL, 'api.events.create.enabled',        'true', 'true', 0),
    (NULL, 'api.events.update.enabled',        'true', 'true', 0),
    (NULL, 'api.events.delete.enabled',        'true', 'true', 0),
    (NULL, 'api.leadership.list.enabled',      'true', 'true', 0),
    (NULL, 'api.tasks.list.enabled',           'true', 'true', 0),
    (NULL, 'api.prayer-requests.list.enabled', 'true', 'true', 0),
    (NULL, 'api.documents.list.enabled',       'true', 'true', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('api-docs',     'api-docs/index.php', 0),
    ('openapi.json', 'openapi.php',        0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 🇪🇺 Privacy / GDPR (matches migration 048 — closes #47)
CREATE TABLE IF NOT EXISTS `tblConsentLog` (
    `consentID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL,
    `userID`      INT          DEFAULT NULL,
    `sessionID`   VARCHAR(255) DEFAULT NULL
                  COMMENT 'A FINGERPRINT of the browser session that made this decision, never its identifier: the text sha256: followed by the SHA-256 of the identifier in hexadecimal. Written only by Logger::sessionFingerprint() (#622). Empty when there was no session',
    `consentType` ENUM('cookies','privacy_policy','marketing','analytics') NOT NULL,
    `decision`    ENUM('accept','reject','withdraw') NOT NULL,
    `policyHash`  CHAR(64)     DEFAULT NULL,
    `ipAddress`   VARCHAR(45)  DEFAULT NULL,
    `userAgent`   VARCHAR(255) DEFAULT NULL,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`consentID`),
    KEY `idx_consent_user`    (`userID`),
    KEY `idx_consent_session` (`sessionID`),
    KEY `idx_consent_type`    (`siteID`, `consentType`),
    CONSTRAINT `fk_consent_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_consent_user` FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='Audit trail of cookie / privacy policy consent decisions.';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'privacy.controllerName',     '',  '',  0),
    (NULL, 'privacy.contactEmail',       '',  '',  0),
    (NULL, 'privacy.policyURL',          '',  '',  0),
    (NULL, 'privacy.dataRetentionDays',  '730', '730', 0),
    (NULL, 'privacy.cookieBannerEnabled','true','true',0),
    (NULL, 'privacy.allowAccountDelete', 'true','true',0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('privacy',                   'privacy/index.php',              0),
    ('privacy/consent',           'privacy/consent.php',            0),
    ('account/data-export',       'auth/account/data-export.php',   1),
    ('account/delete',            'auth/account/delete.php',        1),
    ('account/delete/confirm',    'auth/account/delete-confirm.php',1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 🔐 2FA trusted-device cookie (matches migration 047)
CREATE TABLE IF NOT EXISTS `tblTrustedDevices` (
    `deviceID`    INT          NOT NULL AUTO_INCREMENT,
    `userID`      INT          NOT NULL,
    `tokenHash`   CHAR(64)     NOT NULL COMMENT 'SHA-256 of the cookie token',
    `label`       VARCHAR(255) DEFAULT NULL COMMENT 'User-agent snippet for the user-facing list',
    `createdIP`   VARCHAR(45)  DEFAULT NULL,
    `lastSeenAt`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `expiresAt`   DATETIME     NOT NULL,
    `revokedAt`   DATETIME     DEFAULT NULL,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`deviceID`),
    UNIQUE KEY `uq_td_token_hash` (`tokenHash`),
    KEY `idx_td_user_active` (`userID`, `revokedAt`, `expiresAt`),
    CONSTRAINT `fk_td_user` FOREIGN KEY (`userID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='Trusted devices that bypass the 2FA challenge for a configured window.';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'auth.twoFactor.trustedDeviceDays', '30', '30', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- Audit / error retention + cron token (matches migration 046)
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'audit.retentionDays',   '365', '365', 0),
    (NULL, 'errors.retentionDays',  '365', '365', 0),
    (NULL, 'maintenance.cronToken', '',    '',    1)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- How long a network address is kept where nothing else limits it (#1019,
-- D-178; matches migration 295). 0 means "keep for ever", allowed for an
-- organisation only where the installation holds 0 too. Set at Admin,
-- Maintenance, Retention through Portal\Core\NetworkAddressRetention.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'privacy.networkAddressDays', '365', '365', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/maintenance/retention', 'admin/maintenance/retention.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ── from 196_scheduled_job_addresses.sql (#497) ───────────────────────────────
-- Placed here, beside the staff pages these jobs came from, rather than at the
-- end of the file with the other late migrations: the end of this file was
-- being edited by separate, not-yet-committed work when this was added, and
-- keeping apart makes the two changes easy to tell apart.
--
-- The retention sweep, the full health checks and the backup freshness alert
-- used to be "?cron=1&token=…" modes of the protected staff pages
-- admin/maintenance/retention, …/health and …/backup-check. Once the Router
-- really enforced sign-in, a scheduler with a token and no session would have
-- been redirected to the sign-in page and the jobs would have stopped
-- silently. So they have their own cron/... addresses, NOT protected, each
-- checking maintenance.cronToken itself — the convention every other scheduled
-- job already follows. isProtected is reset on replay because a job address
-- that ended up protected would fail in exactly that silent way.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('cron/retention-sweep', 'cron/retention-sweep.php', 0),
    ('cron/health',          'cron/health.php',          0),
    ('cron/backup-check',    'cron/backup-check.php',    0),
    -- ⏰ Takes a backup on a schedule (migration 228). UNPROTECTED for the
    --    same reason as cron/backup-check: a scheduler has a token and no
    --    session, so a protected address would send it to the sign-in page and
    --    no backup would ever be taken. The token is checked in the file.
    ('cron/backup-run',      'cron/backup-run.php',      0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('196_scheduled_job_addresses.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- Rate-limit by username threshold (matches migration 045 — issue #52)
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'auth.rateLimit.maxAttemptsByUsername', '10', '10', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- Admin Release Notes viewer route
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/release-notes', 'admin/release-notes/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- Robots / AI-indexing opt-in (matches migration 044)
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'site.allowIndexing',   'false', 'false', 0),
    (NULL, 'site.allowAiIndexing', 'false', 'false', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- Seed the branding.hidePoweredBy setting (matches migration 038)
INSERT INTO `tblSettings`
    (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`)
VALUES
    (NULL, 'branding.hidePoweredBy', 'false', 'false', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- 🙏 tblPrayerRequests — prayer-request submissions (matches migration 039)
-- =============================================================================
CREATE TABLE IF NOT EXISTS `tblPrayerRequests` (
    `requestID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`         INT          NOT NULL
                     COMMENT 'FK → tblSites — the site the request was submitted to',
    `submitterID`    INT          DEFAULT NULL
                     COMMENT 'FK → tblUsers — NULL for anonymous public submissions',
    `assignedToUserID` INT        DEFAULT NULL
                     COMMENT 'FK → tblUsers — the prayer partner assigned to this request (#311, migration 110)',
    `assignedAt`     DATETIME     DEFAULT NULL
                     COMMENT 'When the request was assigned to its current partner',
    `partnerNote`    TEXT         DEFAULT NULL
                     COMMENT 'Private note from/to the assigned prayer partner (#311, migration 148) — ONLY the assignee or an admin may read/write this (enforced in PHP)',
    `partnerLastPrayedAt` DATETIME DEFAULT NULL
                     COMMENT 'When the assigned partner last tapped "mark prayed for" on My Prayer List (#311, migration 148)',
    `submitterName`  VARCHAR(100) DEFAULT NULL
                     COMMENT 'Optional display name supplied by an anonymous submitter',
    `submitterEmail` VARCHAR(255) DEFAULT NULL
                     COMMENT 'Optional contact email supplied by an anonymous submitter (for follow-up)',
    `submitterIP`    VARCHAR(45)  DEFAULT NULL
                     COMMENT 'IPv4 or IPv6 of the submitter — for spam analysis only',
    `subject`        VARCHAR(255) DEFAULT NULL
                     COMMENT 'Short title for the request. EMPTIABLE on purpose (#715, migration 240): an erasure empties what the submitter said about themselves, and a NOT NULL column cannot be emptied - the attempt fails quietly and the request can still close with their words in place',
    `body`           TEXT         DEFAULT NULL
                     COMMENT 'Full text of the prayer request. EMPTIABLE for the same reason as subject above (#715, migration 240)',
    `kind`           ENUM('request','praise','testimony') NOT NULL DEFAULT 'request'
                     COMMENT 'request=prayer ask, praise=answered/gratitude, testimony=longer-form (#260)',
    `visibility`     ENUM('leadership','congregation') NOT NULL DEFAULT 'leadership'
                     COMMENT 'Who can see the request once published',
    `status`         ENUM('pending','active','answered','archived') NOT NULL DEFAULT 'pending'
                     COMMENT 'Lifecycle: pending → active → answered → archived',
    `isAnonymous`    TINYINT(1)   NOT NULL DEFAULT 0
                     COMMENT '1 = display "Anonymous" as the submitter in any visible view',
    `testimony`      TEXT         DEFAULT NULL
                     COMMENT 'Optional praise / testimony note attached when status moves to answered',
    `answeredAt`     DATETIME     DEFAULT NULL
                     COMMENT 'When the request was marked answered',
    `moderatorID`    INT          DEFAULT NULL
                     COMMENT 'FK → tblUsers — last admin who moderated this request',
    `moderatedAt`    DATETIME     DEFAULT NULL,
    `createdAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`requestID`),
    KEY `idx_site_status` (`siteID`, `status`),
    KEY `idx_submitter`   (`submitterID`),
    KEY `idx_pr_assigned` (`assignedToUserID`, `status`),
    -- Praise/testimony listing query (from migration 075 / #260)
    KEY `idx_pr_kind_site_status` (`siteID`, `kind`, `status`),
    CONSTRAINT `fk_pr_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE RESTRICT,
    CONSTRAINT `fk_pr_submitter` FOREIGN KEY (`submitterID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_pr_moderator` FOREIGN KEY (`moderatorID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_pr_assigned` FOREIGN KEY (`assignedToUserID`)
        REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='Prayer requests submitted by members or anonymously via the public route.';

-- Seed default prayer-request settings (matches migration 039)
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'prayer-requests.enabled',              'true',  'true',  0),
    (NULL, 'prayer-requests.allowAnonymous',       'true',  'true',  0),
    (NULL, 'prayer-requests.allowCongregationFeed','true',  'true',  0),
    (NULL, 'prayer-requests.requireModeration',    'true',  'true',  0),
    (NULL, 'prayer-requests.allowTestimony',       'true',  'true',  0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- Seed prayer-request routes (matches migration 039)
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('prayer-requests',                'prayer-requests/index.php',           1),
    ('prayer-requests/submit',         'prayer-requests/submit.php',          1),
    ('prayer-requests/save',           'prayer-requests/save.php',            1),
    ('prayer-requests/view',           'prayer-requests/view.php',            1),
    ('prayer-requests/manage',         'prayer-requests/manage.php',          1),
    ('prayer-requests/moderate',       'prayer-requests/moderate.php',        1),
    ('prayer-requests/anonymous',      'prayer-requests/anonymous.php',       0),
    ('prayer-requests/anonymous/save', 'prayer-requests/anonymous-save.php',  0),
    ('help/prayer-requests',           'help/prayer-requests.php',            0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- Seed admin captcha routes (matches migration 040)
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/captcha',      'admin/captcha/index.php', 1),
    ('admin/captcha/save', 'admin/captcha/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('084_reading_plans.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

CREATE TABLE IF NOT EXISTS `tblReadingPlan` (
    `planID`       INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1,
    `slug`         VARCHAR(100) NOT NULL,
    `name`         VARCHAR(255) NOT NULL,
    `description`  TEXT         DEFAULT NULL,
    `kind`         ENUM('bible','book','curriculum','custom') NOT NULL DEFAULT 'bible',
    `totalDays`    INT          NOT NULL DEFAULT 365,
    `isPublic`     TINYINT(1)   NOT NULL DEFAULT 1,
    `createdByID`  INT          DEFAULT NULL,
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`planID`),
    UNIQUE KEY `uq_rp_slug_site` (`slug`, `siteID`),
    KEY `idx_rp_site_kind` (`siteID`, `kind`),
    CONSTRAINT `fk_rp_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_rp_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblReadingPlanDay` (
    `dayID`     INT          NOT NULL AUTO_INCREMENT,
    `planID`    INT          NOT NULL,
    `dayNumber` INT          NOT NULL,
    `label`     VARCHAR(255) NOT NULL,
    `content`   TEXT         DEFAULT NULL,
    PRIMARY KEY (`dayID`),
    UNIQUE KEY `uq_rpd_plan_day` (`planID`, `dayNumber`),
    CONSTRAINT `fk_rpd_plan` FOREIGN KEY (`planID`) REFERENCES `tblReadingPlan` (`planID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblReadingPlanEnrollment` (
    `enrollmentID` INT      NOT NULL AUTO_INCREMENT,
    `planID`       INT      NOT NULL,
    `userID`       INT      NOT NULL,
    `startedAt`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completedAt`  DATETIME DEFAULT NULL,
    `currentDay`   INT      NOT NULL DEFAULT 1,
    PRIMARY KEY (`enrollmentID`),
    UNIQUE KEY `uq_rpe_plan_user` (`planID`, `userID`),
    KEY `idx_rpe_user` (`userID`),
    CONSTRAINT `fk_rpe_plan` FOREIGN KEY (`planID`) REFERENCES `tblReadingPlan` (`planID`) ON DELETE CASCADE,
    CONSTRAINT `fk_rpe_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblReadingPlanProgress` (
    `progressID`   INT      NOT NULL AUTO_INCREMENT,
    `enrollmentID` INT      NOT NULL,
    `dayNumber`    INT      NOT NULL,
    `completedAt`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`progressID`),
    UNIQUE KEY `uq_rpp_enrollment_day` (`enrollmentID`, `dayNumber`),
    CONSTRAINT `fk_rpp_enrollment` FOREIGN KEY (`enrollmentID`) REFERENCES `tblReadingPlanEnrollment` (`enrollmentID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblReadingPlan` (`siteID`, `slug`, `name`, `description`, `kind`, `totalDays`, `isPublic`) VALUES
    (1, 'bible-in-a-year',     'Bible in a Year',       'Read the whole Bible over 365 days, roughly 3-4 chapters per day.', 'bible', 365, 1),
    (1, 'bible-chronological', 'Bible Chronologically', 'Read the Bible in the order events occurred.', 'bible', 365, 1)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('reading-plans',          'reading-plans/index.php',  1),
    ('reading-plans/my',       'reading-plans/my.php',     1),
    ('reading-plans/plan',     'reading-plans/plan.php',   1),
    ('reading-plans/enroll',   'reading-plans/enroll.php', 1),
    ('reading-plans/check',    'reading-plans/check.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'reading_plans.enabled',          '0', '0', 0),
    (NULL, 'reading_plans.daily_reminder',   '1', '1', 0),
    (NULL, 'reading_plans.displayName',      'Reading Plans', 'Reading Plans', 0),
    (NULL, 'reading_plans.displayIcon',      'fa-solid fa-book-open', 'fa-solid fa-book-open', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('085_qr.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('qr',                  'qr.php',                        1),
    ('admin/settings/qr',   'admin/settings/qr/index.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.qr.provider',              'local', 'local', 0),
    (NULL, 'portal.qr.cuercode.api_endpoint', '',      '',      0),
    (NULL, 'portal.qr.cuercode.api_key',      '',      '',      1)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('086_invites.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

CREATE TABLE IF NOT EXISTS `tblInvitation` (
    `invitationID`  INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `email`         VARCHAR(255) NOT NULL,
    `tokenHash`     CHAR(64)     NOT NULL,
    `intendedRole`  VARCHAR(64)  DEFAULT NULL,
    `welcomeMessage` TEXT        DEFAULT NULL,
    `expiresAt`     DATETIME     NOT NULL,
    `acceptedAt`    DATETIME     DEFAULT NULL,
    `acceptedByID`  INT          DEFAULT NULL,
    `revokedAt`     DATETIME     DEFAULT NULL,
    `revokedByID`   INT          DEFAULT NULL,
    `createdByID`   INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`invitationID`),
    UNIQUE KEY `uq_invite_token` (`tokenHash`),
    KEY `idx_invite_site_email` (`siteID`, `email`),
    KEY `idx_invite_status` (`acceptedAt`, `revokedAt`, `expiresAt`),
    CONSTRAINT `fk_invite_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_invite_accepted_user` FOREIGN KEY (`acceptedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_invite_revoked_user`  FOREIGN KEY (`revokedByID`)  REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_invite_creator`       FOREIGN KEY (`createdByID`)  REFERENCES `tblUsers` (`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('invites',         'invites/index.php',        1),
    ('invites/new',     'invites/new.php',          1),
    ('invites/save',    'invites/save.php',         1),
    ('invites/revoke',  'invites/revoke.php',       1),
    ('invites/resend',  'invites/resend.php',       1),
    ('auth/invite',     'invites/accept.php',       0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'invites.enabled',           '1',  '1',  0),
    (NULL, 'invites.default_expiry_days','7',  '7',  0),
    (NULL, 'invites.default_role',      'user','user',0),
    (NULL, 'invites.displayName',       'Invitations', 'Invitations', 0),
    (NULL, 'invites.displayIcon',       'fa-solid fa-envelope-open-text', 'fa-solid fa-envelope-open-text', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('087_offboarding.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

CREATE TABLE IF NOT EXISTS `tblOffboarding` (
    `offboardingID`  INT          NOT NULL AUTO_INCREMENT,
    `userID`         INT          NOT NULL,
    `effectiveDate`  DATE         NOT NULL,
    `reason`         VARCHAR(500) DEFAULT NULL,
    `dataDisposition` ENUM('retain','anonymise','delete','erase') NOT NULL DEFAULT 'retain',
                     -- 'erase' is what the form sends now (#569, migration 226). 'anonymise'
                     -- and 'delete' are KEPT so existing audit rows still read as they were
                     -- written; both are treated as 'erase' when read, because under the old
                     -- code neither did anything at all, so there is no behaviour to preserve.
    `offboardedByID` INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `offboardedAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `rehiredAt`      DATETIME     DEFAULT NULL,
    `rehiredByID`    INT          DEFAULT NULL,
    `stepsLog`       JSON         DEFAULT NULL,
    PRIMARY KEY (`offboardingID`),
    KEY `idx_offboard_user` (`userID`),
    CONSTRAINT `fk_offboard_user`         FOREIGN KEY (`userID`)         REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_offboard_by`           FOREIGN KEY (`offboardedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT,
    CONSTRAINT `fk_offboard_rehired_by`   FOREIGN KEY (`rehiredByID`)    REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('offboarding',         'offboarding/index.php',     1),
    ('offboarding/user',    'offboarding/user.php',      1),
    ('offboarding/do',      'offboarding/do.php',        1),
    ('offboarding/rehire',  'offboarding/rehire.php',    1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'offboarding.enabled',          '0',  '0',  0),
    (NULL, 'offboarding.undo_window_days', '7',  '7',  0),
    -- 🗑️ When an erasure that offboarding asked for is actually carried out (#569).
    --    'on_request'        — it waits on Admin → Erasure for somebody to run. The
    --                          default, because nothing has to be scheduled for it to
    --                          be safe, and nothing irreversible happens on its own.
    --    'after_undo_window' — the daily housekeeping job runs it once
    --                          offboarding.undo_window_days has passed.
    --    Running it the instant somebody is offboarded is #663, deliberately not
    --    offered yet: it would make the undo window meaningless for that person.
    (NULL, 'offboarding.erasureMode',      'on_request', 'on_request', 0),
    (NULL, 'offboarding.displayName',      'Offboarding', 'Offboarding', 0),
    (NULL, 'offboarding.displayIcon',      'fa-solid fa-door-open', 'fa-solid fa-door-open', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('088_resources.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

CREATE TABLE IF NOT EXISTS `tblResource` (
    `resourceID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`            INT          NOT NULL DEFAULT 1,
    `name`              VARCHAR(255) NOT NULL,
    `description`       TEXT         DEFAULT NULL,
    `category`          ENUM('room','equipment','vehicle','other') NOT NULL DEFAULT 'room',
    `capacity`          INT          DEFAULT NULL,
    `location`          VARCHAR(255) DEFAULT NULL,
    -- 📍 from 180_location_geocoding.sql (#456) — standard location block
    `latitude`          DECIMAL(10,7) DEFAULT NULL,
    `longitude`         DECIMAL(10,7) DEFAULT NULL,
    `what3words`        VARCHAR(100)  DEFAULT NULL COMMENT 'what3words address',
    `geocodedAt`        DATETIME      DEFAULT NULL COMMENT 'When lat/lng last set by the Geocoder (migration 180)',
    `geocodeSource`     VARCHAR(20)   DEFAULT NULL COMMENT 'google, nominatim, manual or w3w',
    `requiresApproval`  TINYINT(1)   NOT NULL DEFAULT 0,
    `hourlyRatePence`   INT          DEFAULT NULL,
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings',
    `bufferMinutes`     INT          NOT NULL DEFAULT 0,
    `isActive`          TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`resourceID`),
    KEY `idx_resource_site_active` (`siteID`, `isActive`),
    CONSTRAINT `fk_resource_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblResourceBooking` (
    `bookingID`     INT          NOT NULL AUTO_INCREMENT,
    `resourceID`    INT          NOT NULL,
    `bookedByID`    INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    -- WALL-CLOCK local to the organisation, not a moment in history. The
    -- booking form stores what the member typed, the conflict query compares
    -- these as text, and the pages show them with I18n::formatClockDateTime().
    -- Never put one through strtotime() or a DateTime constructor: on the
    -- morning the clocks go forward the hour it names does not exist, so PHP
    -- moves it an hour. See #777.
    `startAt`       DATETIME     NOT NULL COMMENT 'WALL-CLOCK local to the organisation, not a moment. Never pass through strtotime() or a DateTime constructor (#777).',
    `endAt`         DATETIME     NOT NULL COMMENT 'WALL-CLOCK local to the organisation, not a moment. Never pass through strtotime() or a DateTime constructor (#777).',
    `purpose`       VARCHAR(255) DEFAULT NULL,
    `status`        ENUM('pending','approved','declined','cancelled') NOT NULL DEFAULT 'pending',
    `approvedByID`  INT          DEFAULT NULL,
    `approvedAt`    DATETIME     DEFAULT NULL,
    `declineReason` VARCHAR(500) DEFAULT NULL,
    `notes`         TEXT         DEFAULT NULL,
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`bookingID`),
    KEY `idx_booking_resource_start` (`resourceID`, `startAt`),
    KEY `idx_booking_status` (`status`, `startAt`),
    KEY `idx_booking_booker` (`bookedByID`),
    CONSTRAINT `fk_booking_resource`     FOREIGN KEY (`resourceID`)   REFERENCES `tblResource`(`resourceID`) ON DELETE CASCADE,
    CONSTRAINT `fk_booking_booker`       FOREIGN KEY (`bookedByID`)   REFERENCES `tblUsers`(`userID`)        ON DELETE RESTRICT,
    CONSTRAINT `fk_booking_approver`     FOREIGN KEY (`approvedByID`) REFERENCES `tblUsers`(`userID`)        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('resources',             'resources/index.php',         1),
    ('resources/resource',    'resources/resource.php',      1),
    ('resources/book',        'resources/book.php',          1),
    ('resources/my-bookings', 'resources/my-bookings.php',   1),
    ('resources/approvals',   'resources/approvals.php',     1),
    ('resources/action',      'resources/action.php',        1),
    ('resources/manage',      'resources/manage.php',        1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'resources.enabled',         '1', '1', 0),
    (NULL, 'resources.default_buffer',  '15','15', 0),
    (NULL, 'resources.lookahead_days',  '90','90', 0),
    (NULL, 'resources.displayName',     'Resource Booking', 'Resource Booking', 0),
    (NULL, 'resources.displayIcon',     'fa-solid fa-building', 'fa-solid fa-building', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('089_service_plans.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 178_hymnal_lookup_public_oos.sql (gap #128 residual) ───────────────
-- 📖 tblHymnals / tblHymnalEntries / tblHymnLookupCache — new, standalone
-- (see full note + tblSongs relocation banner further down). Placed here,
-- ahead of tblServicePlan/tblServicePlanItem, purely so tblSongs (below,
-- relocated from its original migration-135 position) exists before
-- tblServicePlanItem's songID FK needs it — "FK ordering respected" (file
-- header guarantee); house precedent for reasoning about this exact
-- ordering constraint: migration 173's header.
CREATE TABLE IF NOT EXISTS `tblHymnals` (
    `hymnalID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`     INT          NOT NULL,
    `code`       VARCHAR(20)  NOT NULL COMMENT 'Short code, e.g. CH, SDAH, MP',
    `name`       VARCHAR(120) NOT NULL COMMENT 'Human-readable hymnal name',
    `publisher`  VARCHAR(255) DEFAULT NULL,
    `isActive`   TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`hymnalID`),
    UNIQUE KEY `uq_hymnal_site_code` (`siteID`, `code`),
    KEY `idx_hymnal_site_active` (`siteID`, `isActive`),
    CONSTRAINT `fk_hymnal_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Gap #128 residual — hymn books known to a site (metadata index, no lyrics)';

CREATE TABLE IF NOT EXISTS `tblHymnalEntries` (
    `entryID`        INT          NOT NULL AUTO_INCREMENT,
    `hymnalID`       INT          NOT NULL,
    `number`         VARCHAR(20)  NOT NULL COMMENT 'Supports non-numeric suffixes, e.g. "256a"',
    `numberSort`     INT          NOT NULL DEFAULT 0 COMMENT 'Numeric prefix of number, for ordering',
    `title`          VARCHAR(255) NOT NULL,
    `firstLine`      VARCHAR(255) DEFAULT NULL,
    `author`         VARCHAR(255) DEFAULT NULL,
    `tuneName`       VARCHAR(120) DEFAULT NULL,
    `meter`          VARCHAR(40)  DEFAULT NULL,
    `ccliNumber`     VARCHAR(40)  DEFAULT NULL,
    `copyrightLine`  VARCHAR(500) DEFAULT NULL,
    `sourceRef`      VARCHAR(255) DEFAULT NULL COMMENT 'External id/URL when sourced from a remote provider (e.g. iHymns)',
    `createdAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`entryID`),
    UNIQUE KEY `uq_hymnalentry` (`hymnalID`, `number`),
    KEY `idx_hymnalentry_sort` (`hymnalID`, `numberSort`),
    FULLTEXT KEY `ft_hymnal_search` (`title`, `firstLine`, `author`, `tuneName`),
    CONSTRAINT `fk_hymnalentry_hymnal` FOREIGN KEY (`hymnalID`) REFERENCES `tblHymnals`(`hymnalID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Gap #128 residual — hymn metadata only (number/title/tune/author/CCLI). No lyrics.';

CREATE TABLE IF NOT EXISTS `tblHymnLookupCache` (
    `cacheID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL,
    `queryHash`    CHAR(64)     NOT NULL COMMENT 'SHA-256 of the normalised query+hymnal',
    `resultsJson`  MEDIUMTEXT   NOT NULL,
    `fetchedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`cacheID`),
    UNIQUE KEY `uq_hymncache` (`siteID`, `queryHash`),
    KEY `idx_hymncache_fetched` (`fetchedAt`),
    CONSTRAINT `fk_hymncache_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Gap #128 residual — 24h cache of Tier-2 remote hymn-search results, never load-bearing';

-- ── from 135_song_library.sql ────────────────────────────────────────────
-- 🎵 RELOCATED here (originally created just before migration 136's tables,
-- much later in this file) by migration 178 so tblServicePlanItem.songID
-- (below) can carry its FK inline, per the file's "FK ordering respected"
-- guarantee — see the relocation note left at the original position.
-- hymnalCode/hymnNumber/tuneName (migration 178) folded inline.
CREATE TABLE IF NOT EXISTS `tblSongs` (
    `songID`         INT NOT NULL AUTO_INCREMENT,
    `siteID`         INT NOT NULL,
    `title`          VARCHAR(255) NOT NULL,
    `author`         VARCHAR(255) DEFAULT NULL,
    `ccliNumber`     VARCHAR(40)  DEFAULT NULL,
    `copyrightLine`  VARCHAR(500) DEFAULT NULL COMMENT 'e.g. © 1995 Kingsway Thankyou Music',
    `defaultKey`     VARCHAR(10)  DEFAULT NULL,
    `defaultTempo`   VARCHAR(20)  DEFAULT NULL COMMENT 'BPM or descriptor',
    `lyrics`         MEDIUMTEXT   DEFAULT NULL,
    `tags`           VARCHAR(255) DEFAULT NULL COMMENT 'Comma-separated themes',
    `hymnalCode`     VARCHAR(20)  DEFAULT NULL COMMENT 'Hymnal code this song was promoted from (gap #128, migration 178)',
    `hymnNumber`     VARCHAR(20)  DEFAULT NULL COMMENT 'Hymn number within hymnalCode (gap #128, migration 178)',
    `tuneName`       VARCHAR(120) DEFAULT NULL COMMENT 'Tune name, carried over from a promoted hymnal entry (gap #128, migration 178)',
    `isActive`       TINYINT(1)   NOT NULL DEFAULT 1,
    `createdByID`    INT DEFAULT NULL,
    `createdAt`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`songID`),
    KEY `idx_song_site_title` (`siteID`, `title`),
    KEY `idx_song_ccli`       (`ccliNumber`),
    FULLTEXT KEY `ft_song_search` (`title`, `author`, `lyrics`),
    CONSTRAINT `fk_song_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_song_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblServicePlan` (
    `planID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `eventID`       INT          DEFAULT NULL,
    `title`         VARCHAR(255) NOT NULL,
    `serviceDate`   DATE         NOT NULL,
    `status`        ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
    `publicToken`   CHAR(32)     DEFAULT NULL COMMENT '32-hex public share token, bin2hex(random_bytes(16)) — mirrors tblAssets.publicToken (gap #128, migration 178)',
    `isPublicShared` TINYINT(1)  NOT NULL DEFAULT 0 COMMENT 'Plan-level opt-in for the /os/{token} public view — OFF by default (gap #128, migration 178)',
    `preparedByID`  INT          DEFAULT NULL,
    `startedAt`     DATETIME     DEFAULT NULL COMMENT 'When the live runtime was started by an operator (#300, migration 110)',
    `closedAt`      DATETIME     DEFAULT NULL COMMENT 'When the live runtime was closed (the service ended)',
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`planID`),
    KEY `idx_sp_site_date` (`siteID`, `serviceDate`),
    KEY `idx_sp_event` (`eventID`),
    UNIQUE KEY `uq_sp_public_token` (`publicToken`),
    CONSTRAINT `fk_sp_site`     FOREIGN KEY (`siteID`)       REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_sp_event`    FOREIGN KEY (`eventID`)      REFERENCES `tblEvents`(`eventID`) ON DELETE SET NULL,
    CONSTRAINT `fk_sp_prepared` FOREIGN KEY (`preparedByID`) REFERENCES `tblUsers`(`userID`)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblServicePlanItem` (
    `itemID`        INT          NOT NULL AUTO_INCREMENT,
    `planID`        INT          NOT NULL,
    `sectionType`   ENUM('greeting','song','prayer','scripture','sermon','offering','communion','special_music','announcement','reading','other') NOT NULL DEFAULT 'other',
    `position`      INT          NOT NULL DEFAULT 0,
    `title`         VARCHAR(255) DEFAULT NULL,
    `songID`        INT          DEFAULT NULL COMMENT 'Optional canonical song reference -> tblSongs.songID (gap #128, migration 178)',
    `presenterID`   INT          DEFAULT NULL,
    `presenterText` VARCHAR(255) DEFAULT NULL,
    `durationMin`   INT          DEFAULT NULL,
    `notes`         TEXT         DEFAULT NULL,
    PRIMARY KEY (`itemID`),
    KEY `idx_spi_plan_position` (`planID`, `position`),
    KEY `idx_spi_song` (`songID`),
    CONSTRAINT `fk_spi_plan`      FOREIGN KEY (`planID`)      REFERENCES `tblServicePlan`(`planID`) ON DELETE CASCADE,
    CONSTRAINT `fk_spi_presenter` FOREIGN KEY (`presenterID`) REFERENCES `tblUsers`(`userID`)      ON DELETE SET NULL,
    CONSTRAINT `fk_spi_song`      FOREIGN KEY (`songID`)      REFERENCES `tblSongs`(`songID`)      ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('service-plans',          'service-plans/index.php',     1),
    ('service-plans/new',      'service-plans/new.php',       1),
    ('service-plans/edit',     'service-plans/edit.php',      1),
    ('service-plans/save',     'service-plans/save.php',      1),
    ('service-plans/print',    'service-plans/print.php',     1),
    ('service-plans/item-save','service-plans/item-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'service_plans.enabled',     '0', '0', 0),
    (NULL, 'service_plans.displayName', 'Service Plans', 'Service Plans', 0),
    (NULL, 'service_plans.displayIcon', 'fa-solid fa-list-ol', 'fa-solid fa-list-ol', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- ── from 178_hymnal_lookup_public_oos.sql (gap #128 residual) ───────────────
-- Route seeds for the hymnal admin page + the public-share toggle handler.
-- `/os/{token}` itself is a Router special route (like `/a/{token}`) and is
-- deliberately NOT seeded here — see Router.php.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/hymns',         'admin/hymns.php',         1),
    ('admin/hymns/save',    'admin/hymns-save.php',    1),
    ('service-plans/share', 'service-plans/share.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ⚙️ Settings seeds — remote hymn lookup + public Order-of-Service sharing
-- both OFF by default; the ApiRouter gating flag for hymn-search is 'true'
-- (the endpoint itself still requires a live session).
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'hymns.remote.enabled',                  'false', 'false', 0),
    (NULL, 'hymns.remote.host',                     '',      '',      0),
    (NULL, 'hymns.remote.baseUrl',                  '',      '',      0),
    (NULL, 'hymns.remote.apiKey',                   '',      '',      1),
    (NULL, 'hymns.remote.cacheTtl',                 '86400', '86400', 0),
    (NULL, 'service_plans.public_share.enabled',    'false', 'false', 0),
    (NULL, 'api.service-plans.hymn-search.enabled', 'true',  'true',  0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Livestream (migration 090, #273)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblLivestreamChannel` (
    `channelID`          INT          NOT NULL AUTO_INCREMENT,
    `siteID`             INT          NOT NULL DEFAULT 1,
    `name`               VARCHAR(255) NOT NULL,
    `platform`           ENUM('youtube','youtube-live','vimeo','twitch','facebook','custom') NOT NULL DEFAULT 'youtube',
    `channelOrVideoId`   VARCHAR(100) DEFAULT NULL,
    `embedHtmlOverride`  TEXT         DEFAULT NULL COMMENT 'Used when platform=custom',
    `isPrimary`          TINYINT(1)   NOT NULL DEFAULT 0,
    `createdAt`          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`channelID`),
    KEY `idx_lsc_site` (`siteID`),
    CONSTRAINT `fk_lsc_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblLivestreamSchedule` (
    `scheduleID` INT          NOT NULL AUTO_INCREMENT,
    `channelID`  INT          NOT NULL,
    `dayOfWeek`  TINYINT      NOT NULL COMMENT '0=Sun, 6=Sat',
    `startTime`  TIME         NOT NULL,
    `endTime`    TIME         NOT NULL,
    -- 🕰️ NO DEFAULT, on purpose (#782, migration 273). It used to default to
    -- "Europe/London", the schedule form arrived with London typed in, and an
    -- empty box became London too — so a slot for a church anywhere else was
    -- read on London's clock unless somebody noticed, and a London stored that
    -- way cannot be told from a London somebody chose. Now the database refuses
    -- a writer that names no zone, as it does for tblEvents.timezone (#604).
    `timezone`   VARCHAR(50)  NOT NULL COMMENT 'The clock dayOfWeek, startTime and endTime are read on: an IANA zone name such as Pacific/Auckland. No default, on purpose (#782): every writer names the zone, and the schedule form takes the zone of the organisation when none is given. Turned into a clock only by Livestream::zoneOf(); the admin page also shows the stored text as it is.',
    `isActive`   TINYINT(1)   NOT NULL DEFAULT 1,
    PRIMARY KEY (`scheduleID`),
    KEY `idx_lss_channel_dow` (`channelID`, `dayOfWeek`),
    CONSTRAINT `fk_lss_channel` FOREIGN KEY (`channelID`) REFERENCES `tblLivestreamChannel`(`channelID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('live',                'live/index.php',          1),
    ('admin/livestream',    'admin/livestream/dashboard.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'livestream.enabled',     '0', '0', 0),
    (NULL, 'livestream.displayName', 'Livestream', 'Livestream', 0),
    (NULL, 'livestream.displayIcon', 'fa-solid fa-tower-broadcast', 'fa-solid fa-tower-broadcast', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Recordings library (migration 091, #264)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblRecording` (
    `recordingID`     INT          NOT NULL AUTO_INCREMENT,
    `siteID`          INT          NOT NULL DEFAULT 1,
    `title`           VARCHAR(255) NOT NULL,
    `presenterID`     INT          DEFAULT NULL,
    `presenterText`   VARCHAR(255) DEFAULT NULL,
    `recordedAt`      DATE         DEFAULT NULL,
    `durationSeconds` INT          DEFAULT NULL,
    `kind`            ENUM('sermon','teaching','music','event','other') NOT NULL DEFAULT 'sermon',
    `scripture`       VARCHAR(255) DEFAULT NULL,
    `topics`          VARCHAR(500) DEFAULT NULL,
    `summary`         TEXT         DEFAULT NULL,
    `filePath`        VARCHAR(255) DEFAULT NULL,
    `fileSize`        BIGINT       DEFAULT NULL,
    `mimeType`        VARCHAR(100) DEFAULT NULL,
    `externalUrl`     VARCHAR(500) DEFAULT NULL,
    `thumbnailPath`   VARCHAR(255) DEFAULT NULL,
    `isPublished`     TINYINT(1)   NOT NULL DEFAULT 1,
    `uploadedByID`    INT          DEFAULT NULL,
    `createdAt`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`recordingID`),
    KEY `idx_rec_site_date` (`siteID`, `recordedAt`),
    KEY `idx_rec_kind`      (`kind`),
    CONSTRAINT `fk_rec_site`      FOREIGN KEY (`siteID`)       REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_rec_presenter` FOREIGN KEY (`presenterID`)  REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_rec_uploader`  FOREIGN KEY (`uploadedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblRecordingTopic` (
    `topicID`    INT          NOT NULL AUTO_INCREMENT,
    `siteID`     INT          NOT NULL DEFAULT 1,
    `topic`      VARCHAR(100) NOT NULL,
    `useCount`   INT          NOT NULL DEFAULT 0,
    PRIMARY KEY (`topicID`),
    UNIQUE KEY `uq_rt_site_topic` (`siteID`, `topic`),
    CONSTRAINT `fk_rt_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblRecordingPlay` (
    `playID`      INT      NOT NULL AUTO_INCREMENT,
    `recordingID` INT      NOT NULL,
    `userID`      INT      DEFAULT NULL,
    `playedAt`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `ipHash`      CHAR(64) DEFAULT NULL COMMENT 'Salted fingerprint of the network address a play came from, made by AddressFingerprint::of() since #1019 (before that an UNSALTED SHA-256 of the raw address). Emptied after privacy.networkAddressDays (D-178; migration 295)',
    PRIMARY KEY (`playID`),
    KEY `idx_rp_recording` (`recordingID`, `playedAt`),
    CONSTRAINT `fk_rp_recording` FOREIGN KEY (`recordingID`) REFERENCES `tblRecording`(`recordingID`) ON DELETE CASCADE,
    CONSTRAINT `fk_rp_user`      FOREIGN KEY (`userID`)      REFERENCES `tblUsers`(`userID`)       ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('recordings',         'recordings/index.php',   1),
    ('recordings/view',    'recordings/view.php',    1),
    ('recordings/manage',  'recordings/manage.php',  1),
    ('recordings/upload',  'recordings/upload.php',  1),
    ('recordings/save',    'recordings/save.php',    1),
    ('recordings/delete',  'recordings/delete.php',  1),
    ('recordings/stream',  'recordings/stream.php',  1),
    ('recordings.rss',     'recordings/feed.php',    1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ── recordings/podcast + recordings/podcast-media (public podcast feed) ──
-- Both PUBLIC (isProtected=0) — gated internally by recordings.podcast_token
-- (Portal\Core\Recordings::podcastToken()), NOT by a session. That token is
-- deliberately RUNTIME data (lazily generated on first use, encrypted at
-- rest) and is NOT seeded here or by any migration — these route seeds are
-- the only full_schema.sql edits this feature makes. podcast-media.php is
-- the self-hosted-file enclosure endpoint the feed's <enclosure> URLs point
-- at for filePath-only episodes (recordings/stream stays isProtected=1 and
-- is untouched — podcast-media re-authenticates via the same podcast token
-- instead of a session).
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('recordings/podcast',       'recordings/podcast.php',       0),
    ('recordings/podcast-media', 'recordings/podcast-media.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'recordings.enabled',        '1', '1', 0),
    (NULL, 'recordings.displayName',    'Recordings', 'Recordings', 0),
    (NULL, 'recordings.displayIcon',    'fa-solid fa-microphone-lines', 'fa-solid fa-microphone-lines', 0),
    (NULL, 'recordings.max_upload_mb',  '200', '200', 0),
    (NULL, 'recordings.podcast_author', '', '', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Zoom integration (migration 092, #274)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblZoomAccount` (
    `accountID`            INT          NOT NULL AUTO_INCREMENT,
    `siteID`               INT          NOT NULL DEFAULT 1,
    `userID`               INT          DEFAULT NULL,
    `zoomUserId`           VARCHAR(100) NOT NULL,
    `zoomAccountEmail`     VARCHAR(255) DEFAULT NULL,
    `refreshTokenEnc`      TEXT         NOT NULL COMMENT 'Sealed with the installation''s key (encrypt_setting()); re-sealed when the key is changed (KeyRotation)',
    `accessTokenEnc`       TEXT         DEFAULT NULL COMMENT 'Sealed with the installation''s key (encrypt_setting()); re-sealed when the key is changed (KeyRotation)',
    `accessTokenExpiresAt` DATETIME     DEFAULT NULL,
    `scopes`               VARCHAR(500) DEFAULT NULL,
    `createdAt`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`accountID`),
    UNIQUE KEY `uq_za_site_user` (`siteID`, `userID`),
    CONSTRAINT `fk_za_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_za_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblZoomMeeting` (
    `meetingID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`         INT          NOT NULL DEFAULT 1,
    `eventID`        INT          DEFAULT NULL,
    `accountID`      INT          NOT NULL,
    `zoomMeetingId`  VARCHAR(50)  NOT NULL,
    `joinUrl`        VARCHAR(500) NOT NULL,
    `startUrl`       VARCHAR(1000) DEFAULT NULL,
    `passcode`       VARCHAR(50)  DEFAULT NULL,
    `topic`          VARCHAR(255) DEFAULT NULL,
    `isRecurring`    TINYINT(1)   NOT NULL DEFAULT 0,
    `recordingUrl`   VARCHAR(500) DEFAULT NULL,
    `createdByID`    INT          DEFAULT NULL,
    `createdAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`meetingID`),
    KEY `idx_zm_event`   (`eventID`),
    KEY `idx_zm_zoom_id` (`zoomMeetingId`),
    CONSTRAINT `fk_zm_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_zm_account` FOREIGN KEY (`accountID`)   REFERENCES `tblZoomAccount`(`accountID`) ON DELETE CASCADE,
    CONSTRAINT `fk_zm_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`)         ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/zoom',            'admin/integrations/zoom/index.php',      1),
    ('admin/integrations/zoom/connect',    'admin/integrations/zoom/connect.php',    1),
    ('admin/integrations/zoom/callback',   'admin/integrations/zoom/callback.php',   1),
    ('admin/integrations/zoom/disconnect', 'admin/integrations/zoom/disconnect.php', 1),
    ('admin/integrations/zoom/save',       'admin/integrations/zoom/save.php',       1),
    ('admin/integrations/zoom/webhook',    'admin/integrations/zoom/webhook.php',    0),
    ('account/integrations/zoom',          'account/integrations/zoom.php',          1),
    ('calendar/zoom-create',               'calendar/zoom-create.php',               1),
    ('calendar/zoom-remove',               'calendar/zoom-remove.php',               1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'zoom.enabled',         '0', '0', 0),
    (NULL, 'zoom.displayName',     'Zoom', 'Zoom', 0),
    (NULL, 'zoom.displayIcon',     'fa-solid fa-video', 'fa-solid fa-video', 0),
    (NULL, 'zoom.mode',            'org', 'org', 0),
    (NULL, 'zoom.clientID',        '', '', 0),
    (NULL, 'zoom.clientSecret',    '', '', 1),
    (NULL, 'zoom.webhookSecret',   '', '', 1)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Microsoft Teams online meetings for events (migration 344). Each person
-- connects their own Microsoft account; there is no organisation-wide one.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblTeamsAccount` (
    `accountID`            INT          NOT NULL AUTO_INCREMENT,
    `siteID`               INT          NOT NULL DEFAULT 1,
    `userID`               INT          NOT NULL COMMENT 'The person whose Microsoft account this is; there is no organisation-wide Teams account',
    `teamsUserId`          VARCHAR(100) NOT NULL COMMENT 'Microsoft''s own identifier for the account',
    `teamsAccountEmail`    VARCHAR(255) DEFAULT NULL COMMENT 'The Microsoft account''s e-mail or sign-in name',
    `refreshTokenEnc`      TEXT         NOT NULL COMMENT 'Sealed with SecretSettings::seal()',
    `accessTokenEnc`       TEXT         DEFAULT NULL COMMENT 'Sealed with SecretSettings::seal()',
    `accessTokenExpiresAt` DATETIME     DEFAULT NULL COMMENT 'A moment, in UTC',
    `scopes`               VARCHAR(500) DEFAULT NULL,
    `createdAt`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`accountID`),
    UNIQUE KEY `uq_ta_site_user` (`siteID`, `userID`),
    KEY `idx_ta_user` (`userID`),
    CONSTRAINT `fk_ta_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_ta_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblTeamsMeeting` (
    `meetingID`      INT           NOT NULL AUTO_INCREMENT,
    `siteID`         INT           NOT NULL DEFAULT 1,
    `eventID`        INT           DEFAULT NULL,
    `accountID`      INT           NOT NULL,
    `teamsMeetingId` VARCHAR(255)  NOT NULL COMMENT 'Microsoft Graph''s identifier for the meeting',
    `joinUrl`        VARCHAR(1000) NOT NULL,
    `subject`        VARCHAR(255)  DEFAULT NULL,
    `createdByID`    INT           DEFAULT NULL,
    `createdAt`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`meetingID`),
    UNIQUE KEY `uq_tm_event` (`eventID`),
    KEY `idx_tm_account` (`accountID`),
    CONSTRAINT `fk_tm_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_tm_account` FOREIGN KEY (`accountID`)   REFERENCES `tblTeamsAccount`(`accountID`) ON DELETE CASCADE,
    CONSTRAINT `fk_tm_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`)          ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/teams',              'admin/integrations/teams/index.php',      1),
    ('account/integrations/teams',            'account/integrations/teams/index.php',    1),
    ('account/integrations/teams/connect',    'account/integrations/teams/connect.php',  1),
    ('account/integrations/teams/callback',   'account/integrations/teams/callback.php', 1),
    ('account/integrations/teams/disconnect', 'account/integrations/teams/disconnect.php', 1),
    ('calendar/teams-create',                 'calendar/teams-create.php',               1),
    ('calendar/teams-remove',                 'calendar/teams-remove.php',               1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'teams.enabled',     '0', '0', 0),
    (NULL, 'teams.displayName', 'Microsoft Teams', 'Microsoft Teams', 0),
    (NULL, 'teams.displayIcon', 'fa-brands fa-microsoft', 'fa-brands fa-microsoft', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('344_teams_meetings.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- Settings auto-suggest lookup switch (migration 370).
INSERT INTO `tblMigrations` (`filename`) VALUES ('370_settings_suggest.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- 🔑 Sign-in groups → roles (migration 360). Microsoft group ids (carried in the
--    sign-in token) are mapped to portal roles, per organisation. OFF by default.
--    `tblSsoGroupRoleMap` is what an administrator wrote; `tblSsoGroupRoleGrant`
--    is the portal's own memory of which role holdings it handed out (state
--    'applied') or would hand out / take away in preview ('would_add',
--    'would_remove'), so a role an administrator gave by hand is never touched.
CREATE TABLE IF NOT EXISTS `tblSsoGroupRoleMap` (
    `mapID`       INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL,
    `provider`    VARCHAR(20)  NOT NULL DEFAULT 'ms365' COMMENT 'Which sign-in the group comes from: ms365 today (google is not built)',
    `groupRef`    VARCHAR(128) NOT NULL COMMENT 'The provider''s own id for the group (a Microsoft group object id), lower case',
    `groupLabel`  VARCHAR(150) DEFAULT NULL COMMENT 'A name the administrator typed to remember it by; never read by the sign-in',
    `roleKey`     VARCHAR(50)  NOT NULL COMMENT 'The role this group gives (tblRoles.roleKey in the same organisation)',
    `createdByID` INT          DEFAULT NULL,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`mapID`),
    UNIQUE KEY `uq_ssomap` (`siteID`, `provider`, `groupRef`, `roleKey`),
    KEY `idx_ssomap_creator` (`createdByID`),
    CONSTRAINT `fk_ssomap_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ssomap_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblSsoGroupRoleGrant` (
    `grantID`  INT         NOT NULL AUTO_INCREMENT,
    `siteID`   INT         NOT NULL,
    `userID`   INT         NOT NULL,
    `roleID`   INT         NOT NULL,
    `provider` VARCHAR(20) NOT NULL DEFAULT 'ms365',
    `state`    VARCHAR(12) NOT NULL DEFAULT 'applied' COMMENT 'applied | would_add | would_remove',
    `seenAt`   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the portal last saw this, on the database clock',
    PRIMARY KEY (`grantID`),
    UNIQUE KEY `uq_ssograntstate` (`siteID`, `userID`, `roleID`, `provider`, `state`),
    KEY `idx_ssogrant_user` (`userID`),
    KEY `idx_ssogrant_role` (`roleID`),
    CONSTRAINT `fk_ssogrant_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ssogrant_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ssogrant_role` FOREIGN KEY (`roleID`) REFERENCES `tblRoles`(`roleID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/sso-groups',         'admin/integrations/sso-groups/index.php',    1),
    ('admin/integrations/sso-groups/save',    'admin/integrations/sso-groups/save.php',     1),
    ('admin/integrations/sso-guide/microsoft', 'admin/integrations/sso-guide/microsoft.php', 1),
    ('admin/integrations/sso-guide/google',   'admin/integrations/sso-guide/google.php',    1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- (No installation-wide rows for auth.ssoGroups.mode / absentMeansNone: each organisation's own row is the only one read.)

INSERT INTO `tblMigrations` (`filename`) VALUES ('360_sso_group_roles.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- =============================================================================
-- Chat alerts (migration 380): notices posted into a team chat channel.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblChatAlertChannel` (
    `channelID`     INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `channelLabel`  VARCHAR(100) NOT NULL COMMENT 'What the administrator calls this channel, for the admin page only',
    `service`       VARCHAR(20)  NOT NULL COMMENT 'teams, slack or googlechat',
    `webhookSealed` TEXT         NOT NULL COMMENT 'The incoming webhook address, sealed with SecretSettings::seal(); a secret',
    `eventKeys`     VARCHAR(500) NOT NULL DEFAULT '' COMMENT 'Comma list of ChatAlerts::EVENTS keys this channel is told about',
    `isActive`      TINYINT(1)   NOT NULL DEFAULT 1,
    `lastResult`    VARCHAR(20)  DEFAULT NULL COMMENT 'One word from ChatAlerts::RESULT_WORDS',
    `lastAttemptAt` DATETIME     DEFAULT NULL COMMENT 'A moment, in UTC',
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`channelID`),
    KEY `idx_cac_site` (`siteID`, `isActive`),
    CONSTRAINT `fk_cac_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/chat-alerts',      'admin/integrations/chat-alerts/index.php', 1),
    ('admin/integrations/chat-alerts/save', 'admin/integrations/chat-alerts/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'chatAlerts.enabled',     '0', '0', 0),
    (NULL, 'chatAlerts.displayName', 'Chat alerts', 'Chat alerts', 0),
    (NULL, 'chatAlerts.displayIcon', 'fa-solid fa-comment-dots', 'fa-solid fa-comment-dots', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('380_chat_alerts.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- Chat alerts retry (migration 482): notices kept for another try.
CREATE TABLE IF NOT EXISTS `tblChatAlertRetry` (
    `retryID`       INT         NOT NULL AUTO_INCREMENT,
    `channelID`     INT         NOT NULL,
    `eventKey`      VARCHAR(40) NOT NULL COMMENT 'A key of ChatAlerts::EVENTS',
    `kindWord`      VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'One of the fixed kind words, or empty',
    `countValue`    INT         DEFAULT NULL COMMENT 'A whole number for notices that say how many',
    `attemptCount`  INT         NOT NULL DEFAULT 1 COMMENT 'Tries made so far',
    `nextRetryAt`   DATETIME    NOT NULL COMMENT 'A moment, in UTC',
    `createdAt`     DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'A moment, in UTC',
    PRIMARY KEY (`retryID`),
    KEY `idx_car_due` (`nextRetryAt`),
    KEY `idx_car_channel` (`channelID`),
    CONSTRAINT `fk_car_channel` FOREIGN KEY (`channelID`) REFERENCES `tblChatAlertChannel`(`channelID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblMigrations` (`filename`) VALUES ('485_chat_alert_retry.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- WhatsApp public messages (migration 483): written, approved by a person, then copied by hand.

CREATE TABLE IF NOT EXISTS `tblWhatsAppPublicPost` (
    `postID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `bodyText`      VARCHAR(1000) NOT NULL COMMENT 'The organisation\'s own public message, as written for a WhatsApp community or channel; checked by a person before anybody may copy it',
    `status`        VARCHAR(12)  NOT NULL DEFAULT 'pending' COMMENT 'pending, approved, rejected or withdrawn',
    `requestedByID` INT          DEFAULT NULL,
    `decidedByID`   INT          DEFAULT NULL,
    `decidedAt`     DATETIME     DEFAULT NULL COMMENT 'A moment, in UTC',
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`postID`),
    KEY `idx_wapp_site` (`siteID`, `status`),
    CONSTRAINT `fk_wapp_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_wapp_requester` FOREIGN KEY (`requestedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_wapp_decider` FOREIGN KEY (`decidedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/whatsapp-public',      'admin/integrations/whatsapp-public/index.php', 1),
    ('admin/integrations/whatsapp-public/save', 'admin/integrations/whatsapp-public/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'whatsapp.selfApprove', '0', '0', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('486_whatsapp_public_posts.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

CREATE TABLE IF NOT EXISTS `tblMailercloudSetup` (
    `siteID`       INT          NOT NULL,
    `isActive`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = the portal may send opted-in members to Mailercloud. Ships 0.',
    `apiKeySealed` TEXT         DEFAULT NULL COMMENT 'The organisation\'s Mailercloud key, scrambled by SecretSettings; never shown back',
    `listId`       VARCHAR(60)  NOT NULL DEFAULT '' COMMENT 'The Mailercloud list opted-in members go to',
    `lastResult`   VARCHAR(20)  NOT NULL DEFAULT '' COMMENT 'One word from Mailercloud::RESULT_WORDS',
    `lastRunAt`    DATETIME     DEFAULT NULL COMMENT 'A moment, in UTC',
    `updatedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`siteID`),
    CONSTRAINT `fk_mcsetup_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblMailercloudMember` (
    `memberRowID`  INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL,
    `userID`       INT          NOT NULL,
    `emailSent`    VARCHAR(255) NOT NULL COMMENT 'The address that was sent to Mailercloud, kept so that exact contact can be removed',
    `sentAt`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'A moment, in UTC',
    PRIMARY KEY (`memberRowID`),
    UNIQUE KEY `uq_mcmember_site_user` (`siteID`, `userID`),
    CONSTRAINT `fk_mcmember_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_mcmember_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/mailercloud',      'admin/integrations/mailercloud/index.php', 1),
    ('admin/integrations/mailercloud/save', 'admin/integrations/mailercloud/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('487_mailercloud_list_sync.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- =============================================================================
-- Newsletter (migration 093, #269)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblNewsletter` (
    `newsletterID`  INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `title`         VARCHAR(255) NOT NULL,
    `slug`          VARCHAR(200) DEFAULT NULL,
    `subject`       VARCHAR(255) DEFAULT NULL,
    `segmentID`     INT          DEFAULT NULL,
    `status`        ENUM('draft','scheduled','sending','sent','cancelled') NOT NULL DEFAULT 'draft',
    `scheduledFor`  DATETIME     DEFAULT NULL,
    `sentAt`        DATETIME     DEFAULT NULL,
    `sentCount`     INT          NOT NULL DEFAULT 0,
    `createdByID`   INT          DEFAULT NULL,
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`newsletterID`),
    KEY `idx_nl_site_status` (`siteID`, `status`),
    CONSTRAINT `fk_nl_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_nl_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblNewsletterContent` (
    `contentID`     INT          NOT NULL AUTO_INCREMENT,
    `newsletterID`  INT          NOT NULL,
    `blockType`     ENUM('text','image','heading','divider','cta','announcements','events','prayers','sermon') NOT NULL DEFAULT 'text',
    `position`      INT          NOT NULL DEFAULT 0,
    `payload`       TEXT         DEFAULT NULL,
    PRIMARY KEY (`contentID`),
    KEY `idx_nlc_newsletter_pos` (`newsletterID`, `position`),
    CONSTRAINT `fk_nlc_newsletter` FOREIGN KEY (`newsletterID`) REFERENCES `tblNewsletter`(`newsletterID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblNewsletterSegment` (
    `segmentID`  INT          NOT NULL AUTO_INCREMENT,
    `siteID`     INT          NOT NULL DEFAULT 1,
    `name`       VARCHAR(255) NOT NULL,
    `ruleJson`   TEXT         DEFAULT NULL,
    `createdAt`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`segmentID`),
    KEY `idx_ns_site` (`siteID`),
    CONSTRAINT `fk_ns_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblNewsletterRecipient` (
    `recipientID`   INT      NOT NULL AUTO_INCREMENT,
    `newsletterID`  INT      NOT NULL,
    `userID`        INT      NOT NULL,
    `emailAddress`  VARCHAR(255) NOT NULL,
    `unsubToken`    CHAR(40) NOT NULL,
    `deliveredAt`   DATETIME DEFAULT NULL,
    `openedAt`      DATETIME DEFAULT NULL,
    `clickedAt`     DATETIME DEFAULT NULL,
    `errorMsg`      VARCHAR(255) DEFAULT NULL,
    PRIMARY KEY (`recipientID`),
    UNIQUE KEY `uq_nlr_token` (`unsubToken`),
    KEY `idx_nlr_newsletter` (`newsletterID`),
    KEY `idx_nlr_user` (`userID`),
    CONSTRAINT `fk_nlr_newsletter` FOREIGN KEY (`newsletterID`) REFERENCES `tblNewsletter`(`newsletterID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nlr_user`       FOREIGN KEY (`userID`)       REFERENCES `tblUsers`(`userID`)           ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblNewsletterSubscription` (
    `subscriptionID` INT          NOT NULL AUTO_INCREMENT,
    `siteID`         INT          NOT NULL DEFAULT 1,
    `userID`         INT          NOT NULL,
    `optedIn`        TINYINT(1)   NOT NULL DEFAULT 1,
    `unsubToken`     CHAR(40)     NOT NULL,
    `updatedAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`subscriptionID`),
    UNIQUE KEY `uq_nls_site_user` (`siteID`, `userID`),
    UNIQUE KEY `uq_nls_token`     (`unsubToken`),
    CONSTRAINT `fk_nls_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_nls_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('newsletter',                'newsletter/index.php',             1),
    ('newsletter/new',            'newsletter/edit.php',              1),
    ('newsletter/edit',           'newsletter/edit.php',              1),
    ('newsletter/save',           'newsletter/save.php',              1),
    ('newsletter/block-save',     'newsletter/block-save.php',        1),
    ('newsletter/block-delete',   'newsletter/block-delete.php',      1),
    ('newsletter/preview',        'newsletter/preview.php',           1),
    ('newsletter/recipients',     'newsletter/recipients.php',        1),
    ('newsletter/send',           'newsletter/send.php',              1),
    ('newsletter/segments',       'newsletter/segments.php',          1),
    ('newsletter/segments/save',  'newsletter/segments-save.php',     1),
    ('newsletter/track/open',     'newsletter/track-open.php',        0),
    ('newsletter/track/click',    'newsletter/track-click.php',       0),
    -- NOTE: migration 093 originally pointed this at the newsletter-only
    -- page, which hid the real notification preferences page. Corrected
    -- here and by migration 186 — see that file for the full story.
    ('account/notifications',     'auth/account/notifications.php',   1),
    ('unsubscribe',               'newsletter/unsubscribe.php',       0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'newsletter.enabled',         '0', '0', 0),
    (NULL, 'newsletter.displayName',     'Newsletter', 'Newsletter', 0),
    (NULL, 'newsletter.displayIcon',     'fa-solid fa-envelope-open-text', 'fa-solid fa-envelope-open-text', 0),
    (NULL, 'newsletter.provider',        'internal', 'internal', 0),
    (NULL, 'newsletter.fromName',        '', '', 0),
    (NULL, 'newsletter.fromAddress',     '', '', 0),
    (NULL, 'newsletter.trackOpens',      '0', '0', 0),
    (NULL, 'newsletter.trackClicks',     '0', '0', 0),
    (NULL, 'newsletter.batchPerHour',    '100', '100', 0),
    (NULL, 'newsletter.mailermatt.apiKey',  '', '', 1),
    (NULL, 'newsletter.mailermatt.baseUrl', '', '', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Giving / contributions log (migration 094, #266)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblGivingCategory` (
    `categoryID`  INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL DEFAULT 1,
    `name`        VARCHAR(255) NOT NULL,
    `description` VARCHAR(500) DEFAULT NULL,
    `isActive`    TINYINT(1)   NOT NULL DEFAULT 1,
    `defaultFund` VARCHAR(100) DEFAULT NULL,
    `sortOrder`   INT          NOT NULL DEFAULT 0,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`categoryID`),
    KEY `idx_gc_site` (`siteID`),
    CONSTRAINT `fk_gc_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 151_giving_pledge_campaigns.sql (#299) — placed BEFORE tblGivingEntry
-- so fk_ge_campaign / fk_ge_pledge (added inline on tblGivingEntry below)
-- resolve top-down against these two tables. full_schema.sql runs its CREATEs
-- via multi_query in file order, so a forward FK reference would fail on a
-- fresh install — don't move these back down into the "migrations 105+"
-- appended section further below.
CREATE TABLE IF NOT EXISTS `tblPledgeCampaigns` (
    `campaignID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`          INT          NOT NULL DEFAULT 1,
    `name`            VARCHAR(255) NOT NULL,
    `description`     TEXT         DEFAULT NULL,
    `goalAmountPence` INT          NOT NULL COMMENT 'Integer minor units — house pence convention (#266)',
    `currency`        CHAR(3)      NOT NULL COMMENT 'ISO 4217 code: the organisation''s currency when the row was made (#966). No default: every writer names it. Empty = none chosen',
    `startDate`       DATE         NOT NULL,
    `endDate`         DATE         DEFAULT NULL COMMENT 'NULL = open-ended',
    `isActive`        TINYINT(1)   NOT NULL DEFAULT 1,
    `createdByID`     INT          DEFAULT NULL,
    `createdAt`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`campaignID`),
    KEY `idx_plc_site_active` (`siteID`, `isActive`),
    CONSTRAINT `fk_plc_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_plc_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Giving pledge campaigns (#299) — goal thermometer + pledge tracking';

CREATE TABLE IF NOT EXISTS `tblPledges` (
    `pledgeID`        INT        NOT NULL AUTO_INCREMENT,
    `siteID`          INT        NOT NULL DEFAULT 1,
    `campaignID`      INT        NOT NULL,
    `userID`          INT        NOT NULL COMMENT 'The pledger — always a logged-in member',
    `amountPence`     INT        NOT NULL COMMENT 'Per-instalment amount (weekly/monthly); total amount for one-off',
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings',
    `paymentSchedule` ENUM('one-off','weekly','monthly') NOT NULL DEFAULT 'monthly',
    `status`          ENUM('open','completed','cancelled') NOT NULL DEFAULT 'open',
    `createdAt`       DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`       DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`pledgeID`),
    UNIQUE KEY `uq_pl_campaign_user` (`campaignID`, `userID`),
    KEY `idx_pl_site` (`siteID`),
    KEY `idx_pl_user_status` (`userID`, `status`),
    CONSTRAINT `fk_pl_site`     FOREIGN KEY (`siteID`)     REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_pl_campaign` FOREIGN KEY (`campaignID`) REFERENCES `tblPledgeCampaigns`(`campaignID`) ON DELETE CASCADE,
    CONSTRAINT `fk_pl_user`     FOREIGN KEY (`userID`)     REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Member pledges to campaigns (#299) — one row per member per campaign (UNIQUE upsert)';

CREATE TABLE IF NOT EXISTS `tblGivingEntry` (
    `entryID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1,
    `donorID`      INT          DEFAULT NULL,
    `donorName`    VARCHAR(255) DEFAULT NULL,
    `categoryID`   INT          NOT NULL,
    `amountPence`  INT          NOT NULL,
    `currency`     CHAR(3)      NOT NULL COMMENT 'ISO 4217 code: the organisation''s currency when the row was made (#966). No default: every writer names it. Empty = none chosen',
    `donatedAt`    DATE         NOT NULL,
    `method`       ENUM('cash','cheque','bank-transfer','card','standing-order','other') NOT NULL DEFAULT 'cash',
    `reference`    VARCHAR(100) DEFAULT NULL,
    `notes`        TEXT         DEFAULT NULL,
    `recordedByID` INT          DEFAULT NULL,
    `campaignID`   INT          DEFAULT NULL COMMENT 'Pledge campaign this gift counts toward -- 151 (#299)',
    `pledgeID`     INT          DEFAULT NULL COMMENT 'Specific pledge this gift fulfils; implies campaignID -- 151 (#299)',
    `refundedAt`   DATETIME     DEFAULT NULL COMMENT 'When the online payment behind this gift was refunded in full. A refunded gift is kept, and left out of statements, the Gift Aid claim file and totals.',
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`entryID`),
    KEY `idx_ge_site_date`      (`siteID`, `donatedAt`),
    KEY `idx_ge_donor_date`     (`donorID`, `donatedAt`),
    KEY `idx_ge_category_date`  (`categoryID`, `donatedAt`),
    KEY `idx_ge_campaign_date`  (`campaignID`, `donatedAt`),
    KEY `idx_ge_pledge`         (`pledgeID`),
    CONSTRAINT `fk_ge_site`     FOREIGN KEY (`siteID`)       REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_ge_donor`    FOREIGN KEY (`donorID`)      REFERENCES `tblUsers`(`userID`)         ON DELETE SET NULL,
    CONSTRAINT `fk_ge_category` FOREIGN KEY (`categoryID`)   REFERENCES `tblGivingCategory`(`categoryID`),
    CONSTRAINT `fk_ge_recorder` FOREIGN KEY (`recordedByID`) REFERENCES `tblUsers`(`userID`)         ON DELETE SET NULL,
    CONSTRAINT `fk_ge_campaign` FOREIGN KEY (`campaignID`)   REFERENCES `tblPledgeCampaigns`(`campaignID`) ON DELETE SET NULL,
    CONSTRAINT `fk_ge_pledge`   FOREIGN KEY (`pledgeID`)     REFERENCES `tblPledges`(`pledgeID`)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblGiftAidDeclaration` (
    `declarationID` INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `donorID`       INT          NOT NULL,
    `status`        ENUM('active','lapsed','withdrawn') NOT NULL DEFAULT 'active',
    `validFrom`     DATE         NOT NULL,
    `validTo`       DATE         DEFAULT NULL,
    `address`       VARCHAR(500) DEFAULT NULL,
    `postcode`      VARCHAR(20)  DEFAULT NULL,
    `acceptedAt`    DATETIME     DEFAULT NULL,
    `acceptedIP`    VARCHAR(45)  DEFAULT NULL,
    `signaturePath` VARCHAR(255) DEFAULT NULL,
    `notes`         TEXT         DEFAULT NULL,
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`declarationID`),
    KEY `idx_gad_site_donor` (`siteID`, `donorID`),
    CONSTRAINT `fk_gad_site`  FOREIGN KEY (`siteID`)  REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_gad_donor` FOREIGN KEY (`donorID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 172_giving_bulk_statements.sql (gap #4, #440) — bulk year-end
-- statements dedupe/audit log. See that migration's header for the full
-- column-by-column rationale.
CREATE TABLE IF NOT EXISTS `tblGivingStatementLog` (
    `logID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1,
    `donorID`      INT          NOT NULL,
    `periodKey`    VARCHAR(30)  NOT NULL COMMENT 'fromDate_toDate — Giving::statementPeriodKey()',
    `fromDate`     DATE         NOT NULL,
    `toDate`       DATE         NOT NULL,
    `totalPence`   INT          NOT NULL DEFAULT 0,
    `giftAidPence` INT          NOT NULL DEFAULT 0,
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings. * = the statement covers several currencies (totals 0; the document lists each)',
    `pdfPath`      VARCHAR(500) DEFAULT NULL COMMENT 'NULL until generated',
    `queuedAt`     DATETIME     DEFAULT NULL COMMENT 'Set when treasurer starts an email run; cron sweeps queued rows',
    `emailedAt`    DATETIME     DEFAULT NULL COMMENT 'Dedupe fence: re-runs skip rows with this set',
    `emailedTo`    VARCHAR(255) DEFAULT NULL COMMENT 'Address actually mailed (audit)',
    `errorMsg`     VARCHAR(255) DEFAULT NULL,
    `createdByID`  INT          DEFAULT NULL,
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`logID`),
    UNIQUE KEY `uq_gsl_site_donor_period` (`siteID`, `donorID`, `periodKey`),
    KEY `idx_gsl_site_period` (`siteID`, `periodKey`),
    KEY `idx_gsl_queue` (`queuedAt`, `emailedAt`),
    CONSTRAINT `fk_gsl_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_gsl_donor`   FOREIGN KEY (`donorID`)     REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_gsl_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Giving — bulk year-end statement generate/email log + dedupe (gap #4, #440)';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('giving',                     'giving/index.php',               1),
    ('giving/give',                'giving/give.php',                1),
    ('giving/manage',              'giving/manage.php',              1),
    ('giving/entry-save',          'giving/entry-save.php',          1),
    ('giving/entry-delete',        'giving/entry-delete.php',        1),
    ('giving/categories',          'giving/categories.php',          1),
    ('giving/cat-save',            'giving/cat-save.php',            1),
    ('giving/gift-aid',            'giving/gift-aid.php',            1),
    ('giving/gad-save',            'giving/gad-save.php',            1),
    ('giving/my-statement',        'giving/my-statement.php',        1),
    ('giving/reports',             'giving/reports.php',             1),
    ('giving/hmrc-export',         'giving/hmrc-export.php',         1),
    ('giving/statements',          'giving/statements.php',          1),
    ('giving/statements-generate', 'giving/statements-generate.php', 1),
    ('giving/statements-email',    'giving/statements-email.php',    1),
    ('giving/statements-download', 'giving/statements-download.php', 1),
    ('cron/giving-statements',     'cron/giving-statements.php',     0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'giving.enabled',     '0', '0', 0),
    (NULL, 'giving.displayName', 'Giving', 'Giving', 0),
    (NULL, 'giving.displayIcon', 'fa-solid fa-hand-holding-dollar', 'fa-solid fa-hand-holding-dollar', 0),
    -- giving.currency is no longer seeded (#966, D-133): one currency per organisation,
    -- `org.currency`, replaces it. See web/_core/Currency.php.
    (NULL, 'giving.charityName', '', '', 0),
    (NULL, 'giving.charityNumber','', '', 0),
    (NULL, 'giving.hmrcRef',     '', '', 0),
    (NULL, 'giving.statements.batchPerRun',  '25', '25', 0),
    (NULL, 'giving.statements.emailSubject', 'Your {year} giving statement', 'Your {year} giving statement', 0),
    (NULL, 'giving.cron_token',              '', '', 1)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- SMS notifications (migration 095, #272)
-- =============================================================================
-- Migration 219 (#610) added `heldUseBy`, `claimedAt` and `idx_sms_held`, for
-- a text held because the person is in their quiet hours. The two new
-- columns are moments in UTC; `createdAt` and `sentAt` are the database
-- server's own clock, as they always were. A text is held as status
-- 'queued' with 'quiet-hours' in `errorMsg` and a use-by moment; see
-- web/_core/Sms.php for what moves it on.

CREATE TABLE IF NOT EXISTS `tblSmsMessage` (
    `messageID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`           INT          NOT NULL DEFAULT 1,
    `recipientUserID`  INT          DEFAULT NULL,
    `recipientNumber`  VARCHAR(20)  NOT NULL,
    `body`             VARCHAR(800) NOT NULL,
    `category`         VARCHAR(50)  NOT NULL DEFAULT 'general',
    `status`           ENUM('queued','sent','delivered','failed') NOT NULL DEFAULT 'queued',
    `provider`         VARCHAR(30)  NOT NULL DEFAULT 'twilio',
    `providerRef`      VARCHAR(100) DEFAULT NULL,
    `costCurrency`   CHAR(3)      DEFAULT NULL COMMENT 'The currency this charge was made in: the outside company''s own currency as three capital letters, for example USD (D-173). Empty together with the amount when no cost was recorded',
    `costMillionths` BIGINT       DEFAULT NULL COMMENT 'What the outside company charged, in millionths of one unit of the currency in costCurrency (1,000,000 = one whole dollar, pound or euro), worked out by Portal\\Core\\ProviderSpend and never a floating-point number. Empty means no cost was recorded (a free local route, or a row from before migration 302)',
    `errorMsg`         VARCHAR(255) DEFAULT NULL,
    `sentAt`           DATETIME     DEFAULT NULL,
    `createdAt`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `heldUseBy`        DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): a text HELD for quiet hours is never sent at or after it. Empty for a text that was never held, and for one held before migration 219, which is never sent. (createdAt and sentAt beside it are the database server''s own clock, not UTC.)',
    `claimedAt`        DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): when a run of the scheduled job took this HELD text to hand it to the provider. Filled in once, in one statement, so two runs cannot both send it. Empty for a text that was never held or never taken.',
    PRIMARY KEY (`messageID`),
    KEY `idx_sms_site_date` (`siteID`, `createdAt`),
    KEY `idx_sms_user`      (`recipientUserID`),
    KEY `idx_sms_held`      (`status`, `heldUseBy`),
    CONSTRAINT `fk_sms_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_sms_user` FOREIGN KEY (`recipientUserID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblUserSmsPreference` (
    `preferenceID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`              INT          NOT NULL DEFAULT 1,
    `userID`              INT          NOT NULL,
    `phoneNumber`         VARCHAR(20)  NOT NULL,
    `isVerified`          TINYINT(1)   NOT NULL DEFAULT 0,
    `verificationCode`    VARCHAR(10)  DEFAULT NULL,
    `verificationExpires` DATETIME     DEFAULT NULL,
    `categories`          VARCHAR(255) NOT NULL DEFAULT 'critical_alerts',
    `updatedAt`           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`preferenceID`),
    UNIQUE KEY `uq_sp_site_user` (`siteID`, `userID`),
    CONSTRAINT `fk_usp_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_sp_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/sms',          'admin/sms/index.php',    1),
    ('admin/sms/save',     'admin/sms/save.php',     1),
    ('admin/sms/send',     'admin/sms/send.php',     1),
    ('account/sms',        'account/sms.php',        1),
    ('account/sms/verify', 'account/sms-verify.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'sms.enabled',          '0', '0', 0),
    (NULL, 'sms.displayName',      'SMS', 'SMS', 0),
    (NULL, 'sms.displayIcon',      'fa-solid fa-comment-sms', 'fa-solid fa-comment-sms', 0),
    (NULL, 'sms.provider',         'twilio', 'twilio', 0),
    (NULL, 'sms.dailyCap',         '100', '100', 0),
    (NULL, 'sms.fromNumber',       '', '', 0),
    (NULL, 'sms.twilio.sid',       '', '', 0),
    (NULL, 'sms.twilio.token',     '', '', 1),
    (NULL, 'sms.messagebird.apiKey','', '', 1),
    (NULL, 'sms.aws.accessKey',    '', '', 0),
    (NULL, 'sms.aws.secret',       '', '', 1),
    (NULL, 'sms.aws.region',       'eu-west-1', 'eu-west-1', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Project fundraising (migration 096, #267)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblProject` (
    `projectID`         INT          NOT NULL AUTO_INCREMENT,
    `siteID`            INT          NOT NULL DEFAULT 1,
    `slug`              VARCHAR(200) NOT NULL,
    `title`             VARCHAR(255) NOT NULL,
    `description`       TEXT         DEFAULT NULL,
    `targetAmountPence` INT          NOT NULL,
    `currency`          CHAR(3)      NOT NULL COMMENT 'ISO 4217 code: the organisation''s currency when the row was made (#966). No default: every writer names it. Empty = none chosen',
    `startedAt`         DATE         DEFAULT NULL,
    `endsAt`            DATE         DEFAULT NULL,
    `status`            ENUM('planning','active','funded','completed','cancelled') NOT NULL DEFAULT 'planning',
    `coverImagePath`    VARCHAR(255) DEFAULT NULL,
    `isPublic`          TINYINT(1)   NOT NULL DEFAULT 1,
    `createdByID`       INT          DEFAULT NULL,
    `createdAt`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`projectID`),
    UNIQUE KEY `uq_p_site_slug` (`siteID`, `slug`),
    KEY `idx_p_status` (`status`),
    CONSTRAINT `fk_p_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_p_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblProjectPledge` (
    `pledgeID`     INT          NOT NULL AUTO_INCREMENT,
    `projectID`    INT          NOT NULL,
    `donorID`      INT          DEFAULT NULL,
    `donorName`    VARCHAR(255) DEFAULT NULL,
    `donorEmail`   VARCHAR(255) DEFAULT NULL,
    `amountPence`  INT          NOT NULL,
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings',
    `pledgedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `fulfilledAt`  DATETIME     DEFAULT NULL,
    `givingEntryID` INT         DEFAULT NULL,
    `isAnonymous`  TINYINT(1)   NOT NULL DEFAULT 0,
    `message`      VARCHAR(500) DEFAULT NULL,
    `cancelledAt`  DATETIME     DEFAULT NULL COMMENT 'When an administrator cancelled this pledge. NULL means it stands. A cancelled pledge is kept, and left out of totals and lists.',
    `cancelledByID` INT         DEFAULT NULL COMMENT 'The administrator who cancelled it.',
    PRIMARY KEY (`pledgeID`),
    KEY `idx_pp_project` (`projectID`),
    KEY `idx_pp_donor`   (`donorID`),
    CONSTRAINT `fk_pp_project` FOREIGN KEY (`projectID`) REFERENCES `tblProject`(`projectID`) ON DELETE CASCADE,
    CONSTRAINT `fk_pp_donor`   FOREIGN KEY (`donorID`)   REFERENCES `tblUsers`(`userID`)     ON DELETE SET NULL,
    CONSTRAINT `fk_pp_cancelled_by` FOREIGN KEY (`cancelledByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblProjectUpdate` (
    `updateID`   INT      NOT NULL AUTO_INCREMENT,
    `projectID`  INT      NOT NULL,
    `postedByID` INT      DEFAULT NULL,
    `postedAt`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `content`    TEXT     NOT NULL,
    PRIMARY KEY (`updateID`),
    KEY `idx_pu_project_date` (`projectID`, `postedAt`),
    CONSTRAINT `fk_pu_project` FOREIGN KEY (`projectID`)  REFERENCES `tblProject`(`projectID`) ON DELETE CASCADE,
    CONSTRAINT `fk_pu_poster`  FOREIGN KEY (`postedByID`) REFERENCES `tblUsers`(`userID`)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('projects',              'projects/index.php',         0),
    ('projects/view',         'projects/view.php',          0),
    ('projects/pledge',       'projects/pledge.php',        0),
    ('projects/manage',       'projects/manage.php',        1),
    ('projects/manage-save',  'projects/manage-save.php',   1),
    ('projects/update-post',  'projects/update-post.php',   1),
    ('projects/fulfil',       'projects/fulfil.php',        1),
    ('projects/my-pledges',   'projects/my-pledges.php',    1),
    ('projects/contributors', 'projects/contributors.php',  0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'projects.enabled',     '1', '1', 0),
    (NULL, 'projects.displayName', 'Projects', 'Projects', 0),
    (NULL, 'projects.displayIcon', 'fa-solid fa-bullseye', 'fa-solid fa-bullseye', 0)
    -- projects.currency is no longer seeded (#966): see `org.currency`.
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Payment processor (migration 097, #268)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblPaymentMethod` (
    `methodID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`          INT          NOT NULL DEFAULT 1,
    `userID`          INT          NOT NULL,
    `provider`        ENUM('stripe','paypal','gocardless') NOT NULL,
    `customerRef`     VARCHAR(100) DEFAULT NULL,
    `methodRef`       VARCHAR(100) NOT NULL,
    `label`           VARCHAR(100) DEFAULT NULL,
    `isDefault`       TINYINT(1)   NOT NULL DEFAULT 0,
    `createdAt`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`methodID`),
    UNIQUE KEY `uq_pm_method` (`provider`, `methodRef`),
    KEY `idx_pm_user`   (`userID`),
    CONSTRAINT `fk_pm_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_pm_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblPayment` (
    `paymentID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`           INT          NOT NULL DEFAULT 1,
    `userID`           INT          DEFAULT NULL,
    `provider`         ENUM('stripe','paypal','gocardless') NOT NULL,
    `providerRef`      VARCHAR(100) NOT NULL,
    `idempotencyKey`   VARCHAR(80)  DEFAULT NULL,
    `amountPence`      INT          NOT NULL,
    `feePence`         INT          DEFAULT NULL,
    `currency`         CHAR(3)      NOT NULL COMMENT 'ISO 4217 code: the organisation''s currency when the row was made (#966). No default: every writer names it. Empty = none chosen',
    `status`           ENUM('pending','succeeded','failed','refunded') NOT NULL DEFAULT 'pending',
    `purpose`          ENUM('giving','pledge','membership','other') NOT NULL DEFAULT 'other',
    `purposeRef`       VARCHAR(100) DEFAULT NULL,
    `isRecurring`      TINYINT(1)   NOT NULL DEFAULT 0,
    `errorMsg`         VARCHAR(255) DEFAULT NULL,
    `occurredAt`       DATETIME     DEFAULT NULL,
    `createdAt`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`paymentID`),
    UNIQUE KEY `uq_pay_provider_ref` (`provider`, `providerRef`),
    KEY `idx_pay_site_date` (`siteID`, `createdAt`),
    KEY `idx_pay_user`      (`userID`),
    KEY `idx_pay_purpose`   (`purpose`, `purposeRef`),
    CONSTRAINT `fk_pay_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_pay_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblWebhookEvent` (
    `eventID`     INT          NOT NULL AUTO_INCREMENT,
    `provider`    VARCHAR(30)  NOT NULL,
    `eventType`   VARCHAR(100) NOT NULL,
    `providerRef` VARCHAR(100) DEFAULT NULL,
    `payload`     MEDIUMTEXT   DEFAULT NULL,
    `verified`    TINYINT(1)   NOT NULL DEFAULT 0,
    `handledAt`   DATETIME     DEFAULT NULL,
    `errorMsg`    VARCHAR(255) DEFAULT NULL,
    `receivedAt`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`eventID`),
    UNIQUE KEY `uq_we_provider_ref` (`provider`, `providerRef`),
    KEY `idx_we_received` (`receivedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('payments',                      'payments/index.php',           1),
    ('payments/save',                 'payments/save.php',            1),
    ('payments/refund',               'payments/refund.php',          1),
    ('payments/checkout',             'payments/checkout.php',        1),
    ('payments/return',               'payments/return.php',          1),
    ('payments/webhook',              'payments/webhook.php',         0),
    ('account/payment-methods',       'account/payment-methods.php',  1),
    ('account/payment-methods/delete','account/pm-delete.php',        1),
    ('account/recurring',             'account/recurring.php',        1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'payments.enabled',           '0', '0', 0),
    (NULL, 'payments.displayName',       'Payments', 'Payments', 0),
    (NULL, 'payments.displayIcon',       'fa-solid fa-credit-card', 'fa-solid fa-credit-card', 0),
    (NULL, 'payments.provider',          'stripe', 'stripe', 0),
    (NULL, 'payments.test_mode',         '1', '1', 0),
    -- payments.currency is no longer seeded (#966): a payment is taken in the
    -- organisation's currency, `org.currency`.
    (NULL, 'payments.stripe.publishable','', '', 0),
    (NULL, 'payments.stripe.secret',     '', '', 1),
    (NULL, 'payments.stripe.webhookSecret','', '', 1),
    -- 🟡 PayPal (migration 167, gap #1) — clientId isSensitive is `1` here
    -- (a fresh install starts blank, so no decrypt_setting()-on-plaintext
    -- hazard); migration 167's predicate-guarded UPDATE brings an
    -- already-deployed site holding a plaintext value up to the same state
    -- once its value is re-saved via the admin UI.
    (NULL, 'payments.paypal.clientId',   '', '', 1),
    (NULL, 'payments.paypal.secret',     '', '', 1),
    (NULL, 'payments.paypal.webhookId',  '', '', 0),
    (NULL, 'payments.paypal.mode',       'sandbox', 'sandbox', 0),
    (NULL, 'payments.gocardless.token',  '', '', 1),
    (NULL, 'payments.gocardless.webhookSecret','', '', 1)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Transcription (migration 098, #276)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblTranscript` (
    `transcriptID` INT          NOT NULL AUTO_INCREMENT,
    `recordingID`  INT          NOT NULL,
    `provider`     VARCHAR(30)  NOT NULL DEFAULT 'openai',
    `status`       ENUM('queued','processing','completed','failed') NOT NULL DEFAULT 'queued',
    `language`     VARCHAR(10)  DEFAULT NULL,
    `fullText`     MEDIUMTEXT   DEFAULT NULL,
    `jsonSegments` MEDIUMTEXT   DEFAULT NULL,
    `durationSec`  INT          DEFAULT NULL,
    `costCurrency`   CHAR(3)      DEFAULT NULL COMMENT 'The currency this charge was made in: the outside company''s own currency as three capital letters, for example USD (D-173). Empty together with the amount when no cost was recorded',
    `costMillionths` BIGINT       DEFAULT NULL COMMENT 'What the outside company charged, in millionths of one unit of the currency in costCurrency (1,000,000 = one whole dollar, pound or euro), worked out by Portal\\Core\\ProviderSpend and never a floating-point number. Empty means no cost was recorded (a free local route, or a row from before migration 302)',
    `errorMsg`     VARCHAR(255) DEFAULT NULL,
    `queuedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- ⏱️ When this recording was handed to the transcription company, on
    --    the SERVER'S OWN CLOCK to match the two columns either side of
    --    it. NULL means it never was. It exists so a job that is genuinely
    --    running can be told from one the host killed mid-call: refusing to
    --    re-queue anything `processing` stops a double bill, and without a
    --    start time that refusal would wedge a killed row for ever.
    --    See migration 229.
    -- The COLUMN COMMENT below is not decoration: migration 229 adds this
    -- column WITH it, so leaving it off here gave an upgraded database a
    -- comment and a fresh install none, and the two must agree. Measured on a
    -- real upgrade path rather than reasoned about, and the end-to-end harness
    -- cannot see it: `dump_inventory()` reads table, column, type, nullability,
    -- default and extra, and not COLUMN_COMMENT.
    `startedAt`    DATETIME     DEFAULT NULL COMMENT 'When this recording was handed to the transcription company, on the SERVER\'S OWN CLOCK to match queuedAt and generatedAt. NULL means it never was. Compared only against NOW() on the same clock, to tell a job that is genuinely running from one the host killed mid-call.',
    `generatedAt`  DATETIME     DEFAULT NULL,
    PRIMARY KEY (`transcriptID`),
    UNIQUE KEY `uq_t_recording` (`recordingID`),
    KEY `idx_t_status` (`status`),
    CONSTRAINT `fk_t_recording` FOREIGN KEY (`recordingID`) REFERENCES `tblRecording`(`recordingID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblTranscriptSearch` (
    `searchID`     INT      NOT NULL AUTO_INCREMENT,
    `transcriptID` INT      NOT NULL,
    `recordingID`  INT      NOT NULL,
    `siteID`       INT      NOT NULL DEFAULT 1,
    `body`         MEDIUMTEXT NOT NULL,
    PRIMARY KEY (`searchID`),
    UNIQUE KEY `uq_ts_transcript` (`transcriptID`),
    KEY `idx_ts_site` (`siteID`),
    FULLTEXT KEY `ft_ts_body` (`body`),
    CONSTRAINT `fk_ts_transcript` FOREIGN KEY (`transcriptID`) REFERENCES `tblTranscript`(`transcriptID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/transcription',       'admin/transcription/index.php',  1),
    ('admin/transcription/save',  'admin/transcription/save.php',   1),
    ('admin/transcription/run',   'admin/transcription/run.php',    1),
    ('recordings/search',         'recordings/search.php',          1),
    ('recordings/transcript',     'recordings/transcript.php',      1),
    ('recordings/transcribe',     'recordings/transcribe.php',      1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'transcription.enabled',         '0', '0', 0),
    (NULL, 'transcription.displayName',     'Transcription', 'Transcription', 0),
    (NULL, 'transcription.displayIcon',     'fa-solid fa-closed-captioning', 'fa-solid fa-closed-captioning', 0),
    (NULL, 'transcription.provider',        'openai', 'openai', 0),
    (NULL, 'transcription.language',        'en', 'en', 0),
    (NULL, 'transcription.batchSize',       '5', '5', 0),
    -- 💳 A LIMIT, so the installation's value CAPS an organisation's and is
    --    never simply overridden by it (#668, owner 29 October 2026). ONE
    --    API key below pays for every organisation on the installation, so
    --    the two administrators may be different people. Read only through
    --    ProviderSpend::whyRefused() since #993 (it replaced the old
    --    Transcription::capFrom()), in hundredths of the currency of the level
    --    that stores it. Migration 229.
    (NULL, 'transcription.monthCapPence',   '5000', '5000', 0),
    -- 🎙️ How long a transcript is kept, in days (#714). A transcript is the
    --    VERBATIM words of a recording, and nothing removed one before: the
    --    only route was the cascade from the recording, and an erasure never
    --    deletes a recording. 0 would mean "for ever" and is deliberately not
    --    the default. A LIMIT, so the installation's value caps an
    --    organisation's (#668); worked out only by
    --    Portal\Core\TranscriptRetention. Migration 239.
    (NULL, 'transcription.retentionDays',   '365', '365', 0),
    (NULL, 'transcription.openai.apiKey',   '', '', 1),
    (NULL, 'transcription.openai.model',    'whisper-1', 'whisper-1', 0),
    (NULL, 'transcription.assemblyai.apiKey','', '', 1),
    -- 🖥️ The local route's program and model file (#1172, migration 307). Both ship
    --    EMPTY, so the route is off until a global administrator names them: the old
    --    '/usr/local/bin/whisper' never worked (the program is whisper-cli, and it
    --    needs a model file). Only Admin, Transcription changes them.
    (NULL, 'transcription.local.binPath',   '', '', 0),
    (NULL, 'transcription.local.modelPath', '', '', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Translation (migration 099, #278)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblContentTranslation` (
    `translationID`     INT          NOT NULL AUTO_INCREMENT,
    `sourceTable`       VARCHAR(64)  NOT NULL,
    `sourceID`          INT          NOT NULL,
    `sourceField`       VARCHAR(64)  NOT NULL DEFAULT 'body',
    `sourceLanguage`    VARCHAR(10)  NOT NULL,
    `targetLanguage`    VARCHAR(10)  NOT NULL,
    `translatedContent` MEDIUMTEXT   NOT NULL,
    `sourceHash`        CHAR(64)     DEFAULT NULL
                        COMMENT 'SHA-256 of the exact original words this translation was made from (#799, migration 256). A cached row is served only while this matches the words in the source row now, so an edited original is translated afresh. NULL means the words are unknown (a row cached before migration 256), and such a row is never served.',
    `provider`          VARCHAR(30)  NOT NULL DEFAULT 'anthropic',
    `qualityScore`      TINYINT      DEFAULT NULL,
    `costCurrency`   CHAR(3)      DEFAULT NULL COMMENT 'The currency this charge was made in: the outside company''s own currency as three capital letters, for example USD (D-173). Empty together with the amount when no cost was recorded',
    `costMillionths` BIGINT       DEFAULT NULL COMMENT 'What the outside company charged, in millionths of one unit of the currency in costCurrency (1,000,000 = one whole dollar, pound or euro), worked out by Portal\\Core\\ProviderSpend and never a floating-point number. Empty means no cost was recorded (a free local route, or a row from before migration 302)',
    `siteID`            INT          DEFAULT NULL
                        COMMENT 'The organisation whose content this was, so a monthly budget can be told apart from another organisation''s (#765, migration 250). NULL means the source row has gone and it cannot be attributed without guessing, which would move money between two parties'' budgets. No foreign key on purpose: a cascade would delete the spending record when an organisation is removed, and what an installation was charged should outlive the organisation that caused it.',
    `translatedAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`translationID`),
    UNIQUE KEY `uq_ct_lookup` (`sourceTable`, `sourceID`, `sourceField`, `targetLanguage`),
    KEY `idx_ct_dated` (`translatedAt`),
    KEY `idx_ct_site_dated` (`siteID`, `translatedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblUserTranslationPref` (
    `userID`        INT        NOT NULL,
    `autoTranslate` TINYINT(1) NOT NULL DEFAULT 0,
    `updatedAt`     DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`userID`),
    CONSTRAINT `fk_utp_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 🛂 Outside services (#778, migration 255; the owner's decisions D-058, D-072,
-- D-073). What a member's browser may tell an OUTSIDE COMPANY about them: a
-- Gravatar picture (a scramble of the e-mail address Gravatar matches to the
-- person), the photo a sign-in provider left on its own servers, and a map of a
-- member's home drawn from OpenStreetMap. The answer is the STRICTEST of the
-- installation's value below, the value of EVERY organisation the member belongs
-- to (its own row, when it has one), and the member's own choice in the table
-- below. `Portal\Core\OutsideServices` is the one place it is worked out.
--
-- Values: 'no' (not allowed), 'off' (allowed, off until a member switches it
-- on), 'on' (allowed, on until a member switches it off); anything else counts
-- as 'no'. All three ship 'off': nothing is sent about anybody until they
-- choose it themselves, and the recoverable direction is a silhouette.
-- For `memberMap` a level is 'no' or 'off' ONLY (D-072: a member's map appears
-- only once that member has switched it on); a stored 'on' reads as 'off'.
-- Changed only on /admin/settings/outside-services; the general settings editor
-- refuses these keys (OutsideServices::lockedInGeneralEditor()).
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'privacy.outside.gravatar',      'off', 'off', 0),
    (NULL, 'privacy.outside.providerPhoto', 'off', 'off', 0),
    (NULL, 'privacy.outside.memberMap',     'off', 'off', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- A member's own choice per outside service. One row per service, written and
-- deleted one at a time — never a rebuilt list (#667). No row means "follow my
-- organisations". Erased with the person (personal-data-catalogue.php) and in
-- their own data download.
CREATE TABLE IF NOT EXISTS `tblUserOutsideServicePref` (
    `userID`     INT                NOT NULL COMMENT 'The member whose choice this is',
    `serviceKey` VARCHAR(40)        NOT NULL COMMENT 'Which outside service: a key of OutsideServices::SERVICES (gravatar, providerPhoto, memberMap)',
    `choice`     ENUM('on', 'off')  NOT NULL COMMENT 'The member''s own choice. It can only tighten what their organisations allow: on is refused where they do not allow the service at all, and ignored by the reader if they stop allowing it later',
    `updatedAt`  DATETIME           NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT 'A moment, on the database server''s clock: when the choice was last changed',
    PRIMARY KEY (`userID`, `serviceKey`),
    CONSTRAINT `fk_uosp_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='A member''s own choice about each outside service (#778). Written only by Portal\\Core\\OutsideServices; also read by the member''s own data download (auth/account/data-export.php) and deleted by an erasure (GdprEraser).';

-- The two pages: an administrator's (the installation's and the organisation's
-- values) and a member's own. All four protected; each page checks again who
-- may use it.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/settings/outside-services',      'admin/settings/outside-services/index.php', 1),
    ('admin/settings/outside-services/save', 'admin/settings/outside-services/save.php',  1),
    ('account/outside-services',             'auth/account/outside-services.php',         1),
    ('account/outside-services-save',        'auth/account/outside-services-save.php',    1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- Translation requests and reported spend, per organisation per month (#762,
-- migration 254). Both monthly limits are counted HERE, at the moment a request
-- is made, and not from `tblContentTranslation` above: that table is a cache
-- with one row per piece and language, so it can count pieces but never
-- requests. See the migration's header and `Translation::monthUsage()`.
-- No foreign key on purpose, for migration 250's reason: what an installation
-- was charged should outlive the organisation that caused it.
CREATE TABLE IF NOT EXISTS `tblTranslationUsage` (
    `siteID`        INT  NOT NULL COMMENT 'The organisation whose members asked for these translations. Never empty: a key with an empty part does not hold (#487), and a row nobody owns would count against nobody',
    `monthStartUtc` DATE NOT NULL COMMENT 'The first day of the calendar month, IN UTC, that these requests were made in',
    `calls`         INT  NOT NULL DEFAULT 0 COMMENT 'How many requests were sent to the translation company this month, counted just BEFORE each is sent, whether or not an answer then came back (#762). A request never sent, because no key is set or the provider is unknown, is not counted',
    PRIMARY KEY (`siteID`, `monthStartUtc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Translation requests per organisation per month (#762). The money side moved to tblProviderSpend (#993, migration 302). Read and written only by Portal\\Core\\Translation.';

-- ── Spending with outside companies, in each company's own currency (#993, D-173; migration 302) ──
CREATE TABLE IF NOT EXISTS `tblProviderSpend` (
    `siteID`         INT         NOT NULL COMMENT 'The organisation whose members caused the charge. No foreign key on purpose: what an installation was charged outlives the organisation that caused it (as tblTranslationUsage)',
    `monthStartUtc`  DATE        NOT NULL COMMENT 'The first day of the calendar month, IN UTC, the charge falls in: a calendar date, not a moment',
    `service`        VARCHAR(20) NOT NULL COMMENT 'Which kind of outside company: ai, translation, transcription or sms',
    `costCurrency`   CHAR(3)     NOT NULL COMMENT 'The currency the outside company charges in, as three capital letters, for example USD. Never the organisation''s own currency: two currencies are never added together (D-173)',
    `costMillionths` BIGINT      NOT NULL DEFAULT 0 COMMENT 'What was charged this month, in millionths of one unit of costCurrency (1,000,000 = one whole dollar, pound or euro). Whole numbers only, never a floating-point number',
    PRIMARY KEY (`siteID`, `monthStartUtc`, `service`, `costCurrency`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Spending with outside companies, per organisation, month, service and currency (#993, D-173). Holds no personal data and is not emptied by an erasure. Read and written only by Portal\\Core\\ProviderSpend.';

-- ── Exchange rates (#993, D-173, D-192; migration 301) ──────────────────────
-- Three tables, read and written only by Portal\\Core\\ExchangeRates. None
-- holds anything about a person: who typed a rate goes to the activity log, not
-- here. No column is called exactly `currency`, on purpose: tools/currency-
-- selftest.php (B4) treats every table with that column as an organisation's
-- money and relabels its old rows with the organisation's currency.
CREATE TABLE IF NOT EXISTS `tblExchangeRate` (
    `rateCurrency` CHAR(3)        NOT NULL COMMENT 'The currency, as its three capital letters, for example USD',
    `perEuro`      DECIMAL(20,10) NOT NULL COMMENT 'How much of this currency one euro buys, exactly as the European Central Bank wrote it (kept as text on the way in, never as a floating-point number)',
    `rateDate`     DATE           NOT NULL COMMENT 'The day the European Central Bank published this rate: a calendar date, not a moment',
    `fetchedAtUtc` DATETIME       NOT NULL COMMENT 'The moment the portal stored it, in UTC (UTC_TIMESTAMP())',
    PRIMARY KEY (`rateCurrency`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='The latest daily exchange rates from the European Central Bank, one row per currency (#993, D-192). Written only by Portal\\Core\\ExchangeRates.';

CREATE TABLE IF NOT EXISTS `tblExchangeRateFetch` (
    `fetchID`        TINYINT     NOT NULL COMMENT 'Always 1: there is one row, holding the state of the daily fetch',
    `lastAttemptUtc` DATETIME             DEFAULT NULL COMMENT 'The moment the portal last tried to fetch the rates, in UTC, whether or not it worked',
    `lastSuccessUtc` DATETIME             DEFAULT NULL COMMENT 'The moment the portal last fetched the rates successfully, in UTC',
    `lastProblem`    VARCHAR(40) NOT NULL DEFAULT '' COMMENT 'One fixed word saying why the last attempt failed (http, capped, unreadable, no-xml, refused, unreachable, future-date, not-saved, test-blocked; each is explained by ExchangeRates::problemWords()), or empty when it worked. Never the reply itself',
    PRIMARY KEY (`fetchID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='The state of the daily exchange-rate fetch: one row (#993).';
INSERT INTO `tblExchangeRateFetch` (`fetchID`, `lastAttemptUtc`, `lastSuccessUtc`, `lastProblem`) VALUES (1, NULL, NULL, '')
ON DUPLICATE KEY UPDATE `fetchID` = `fetchID`;

CREATE TABLE IF NOT EXISTS `tblExchangeRateEntered` (
    `enteredID`    INT            NOT NULL AUTO_INCREMENT,
    `siteID`       INT                     DEFAULT NULL COMMENT 'The organisation that typed this rate, or empty for the installation. No foreign key on purpose: a removed organisation\'s rows are cleared by nothing today, which is harmless',
    `siteScope`    INT AS (COALESCE(`siteID`, -1)) VIRTUAL COMMENT 'Worked out by the database: the organisation number, or -1 for the installation, so the unique key below binds installation rows too (#487). VIRTUAL, not STORED, as tblSettings.siteScope',
    `fromCurrency` CHAR(3)        NOT NULL COMMENT 'The currency being converted from',
    `toCurrency`   CHAR(3)        NOT NULL COMMENT 'The currency being converted to: 1 of the from-currency is this many of the to-currency',
    `rate`         DECIMAL(20,10) NOT NULL COMMENT 'The rate an administrator typed, as exact digits',
    `asOf`         DATE           NOT NULL COMMENT 'The day the administrator says the rate is from: a calendar date',
    `enteredAtUtc` DATETIME       NOT NULL COMMENT 'The moment it was saved, in UTC',
    PRIMARY KEY (`enteredID`),
    UNIQUE KEY `uq_er_pair` (`siteScope`, `fromCurrency`, `toCurrency`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Exchange rates typed by an administrator, used when the fetched ones are missing or stale (#993, D-192). Holds no personal data: who typed one is in the activity log.';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'exchangeRates.fetch', '1', '1', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/exchange-rates',      'admin/exchange-rates/index.php', 1),
    ('admin/exchange-rates/save', 'admin/exchange-rates/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/translation',      'admin/translation/index.php',  1),
    ('admin/translation/save', 'admin/translation/save.php',   1),
    -- api/translate removed by migration 158 (#373 fold-in): dead tblRoutes
    -- config, ApiRouter never consults tblRoutes for api/* paths.
    ('account/translation',    'account/translation.php',      1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'translation.enabled',          '0', '0', 0),
    (NULL, 'translation.displayName',      'Translation', 'Translation', 0),
    (NULL, 'translation.displayIcon',      'fa-solid fa-language', 'fa-solid fa-language', 0),
    (NULL, 'translation.provider',         'anthropic', 'anthropic', 0),
    (NULL, 'translation.monthCapPence',    '5000', '5000', 0),
    -- #762, migration 254: the limit on the NUMBER of requests, which still
    -- works when a provider reports no cost. 0 means no limit.
    (NULL, 'translation.monthCallCap',     '1000', '1000', 0),
    (NULL, 'translation.anthropic.apiKey', '', '', 1),
    (NULL, 'translation.anthropic.model',  'claude-haiku-4-5-20251001', 'claude-haiku-4-5-20251001', 0),
    (NULL, 'translation.openai.apiKey',    '', '', 1),
    (NULL, 'translation.openai.model',     'gpt-4o-mini', 'gpt-4o-mini', 0),
    (NULL, 'translation.google.apiKey',    '', '', 1),
    (NULL, 'translation.deepl.apiKey',     '', '', 1),
    (NULL, 'translation.libre.baseUrl',    'https://libretranslate.com', 'https://libretranslate.com', 0),
    (NULL, 'translation.libre.apiKey',     '', '', 1)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- AI-assisted drafting (migration 100, #277)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblAiPrompt` (
    `promptID`       INT          NOT NULL AUTO_INCREMENT,
    `siteID`         INT          NOT NULL DEFAULT 1,
    `kind`           VARCHAR(50)  NOT NULL,
    `promptTemplate` MEDIUMTEXT   NOT NULL,
    `isActive`       TINYINT(1)   NOT NULL DEFAULT 1,
    `updatedAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`promptID`),
    UNIQUE KEY `uq_ap_site_kind` (`siteID`, `kind`),
    CONSTRAINT `fk_ap_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblAiUsage` (
    `usageID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1,
    `userID`       INT          DEFAULT NULL,
    `promptKind`   VARCHAR(50)  NOT NULL,
    `provider`     VARCHAR(30)  NOT NULL,
    `inputTokens`  INT          NOT NULL DEFAULT 0,
    `outputTokens` INT          NOT NULL DEFAULT 0,
    `costCurrency`   CHAR(3)      DEFAULT NULL COMMENT 'The currency this charge was made in: the outside company''s own currency as three capital letters, for example USD (D-173). Empty together with the amount when no cost was recorded',
    `costMillionths` BIGINT       DEFAULT NULL COMMENT 'What the outside company charged, in millionths of one unit of the currency in costCurrency (1,000,000 = one whole dollar, pound or euro), worked out by Portal\\Core\\ProviderSpend and never a floating-point number. Empty means no cost was recorded (a free local route, or a row from before migration 302)',
    `inputSample`  MEDIUMTEXT   DEFAULT NULL,
    `outputSample` MEDIUMTEXT   DEFAULT NULL,
    `occurredAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`usageID`),
    KEY `idx_au_site_date` (`siteID`, `occurredAt`),
    KEY `idx_au_user`      (`userID`),
    CONSTRAINT `fk_au_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_au_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/ai-assist',         'admin/ai-assist/index.php',  1),
    ('admin/ai-assist/save',    'admin/ai-assist/save.php',   1),
    ('admin/ai-assist/prompt',  'admin/ai-assist/prompt.php', 1)
    -- api/ai-assist/improve removed by migration 158 (#373 fold-in): dead
    -- tblRoutes config, ApiRouter never consults tblRoutes for api/* paths.
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'ai_assist.enabled',            '0', '0', 0),
    (NULL, 'ai_assist.displayName',        'AI Assist', 'AI Assist', 0),
    (NULL, 'ai_assist.displayIcon',        'fa-solid fa-wand-magic-sparkles', 'fa-solid fa-wand-magic-sparkles', 0),
    (NULL, 'ai_assist.provider',           'anthropic', 'anthropic', 0),
    (NULL, 'ai_assist.monthCapPence',      '5000', '5000', 0),
    (NULL, 'ai_assist.userDailyCap',       '20', '20', 0),
    (NULL, 'ai_assist.audience',           'congregation', 'congregation', 0),
    (NULL, 'ai_assist.anthropic.apiKey',   '', '', 1),
    (NULL, 'ai_assist.anthropic.model',    'claude-haiku-4-5-20251001', 'claude-haiku-4-5-20251001', 0),
    (NULL, 'ai_assist.openai.apiKey',      '', '', 1),
    (NULL, 'ai_assist.openai.model',       'gpt-4o-mini', 'gpt-4o-mini', 0),
    (NULL, 'ai_assist.local.baseUrl',      'http://localhost:11434', 'http://localhost:11434', 0),
    (NULL, 'ai_assist.local.model',        'llama3.2', 'llama3.2', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- GDPR erasure (migration 101, #235)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblErasureRequest` (
    `requestID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`           INT          NOT NULL DEFAULT 1,
    `userID`           INT          DEFAULT NULL,
    `subjectEmail`     VARCHAR(255) NOT NULL,
    `subjectName`      VARCHAR(255) DEFAULT NULL,
    `confirmToken`     CHAR(64)     DEFAULT NULL,
    `status`           ENUM('pending_confirmation','pending_review','processing','completed','cancelled','failed') NOT NULL DEFAULT 'pending_confirmation',
    `requestedAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `confirmedAt`      DATETIME     DEFAULT NULL,
    `dueBy`            DATETIME     NOT NULL,
    `processedAt`      DATETIME     DEFAULT NULL,
    `processedByID`    INT          DEFAULT NULL,
    `claimedAt`        DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC, not a time on the server clock: when a run of this request was started, refreshed while the run is still going. Written and compared with UTC_TIMESTAMP() only. Empty means no run is going.',
    `reasonRetained`   TEXT         DEFAULT NULL,
    `notes`            TEXT         DEFAULT NULL,
    `replacedEmail`    VARCHAR(255) DEFAULT NULL COMMENT 'The address the account held when the erasure replaced it with a made-up one, kept so a later run of the same request can still search the send log and the mail queue by it (the account row no longer holds it, and the address may have changed after the request was filed). Written by the erasure''s account step; emptied with the rest of the person''s details when the request closes (#1064 round 11)',
    `subjectKind`      ENUM('account','visitor_address') NOT NULL DEFAULT 'account' COMMENT 'Whose erasure this is. account: a person with an account, found through userID (every request filed before #964, and every request a member files). visitor_address: an e-mail address, filed by an administrator to reach the event suggestions and anonymous-form prayer requests sent with it, whether or not the address also belongs to an account (#964, D-140; #1009, D-176); it reaches only this organisation''s event suggestions, anonymous-form prayer requests and approval e-mails for that address, and nothing found through an account',
    PRIMARY KEY (`requestID`),
    KEY `idx_er_user` (`userID`),
    KEY `idx_er_status` (`status`),
    KEY `idx_er_due`    (`dueBy`),
    CONSTRAINT `fk_er_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblErasureAudit` (
    `auditID`     INT          NOT NULL AUTO_INCREMENT,
    `requestID`   INT          NOT NULL,
    `action`      VARCHAR(50)  NOT NULL,
    `tableName`   VARCHAR(64)  NOT NULL,
    `recordKey`   VARCHAR(255) DEFAULT NULL,
    `details`     TEXT         DEFAULT NULL,
    `chainHash`   CHAR(64)     NOT NULL,
    `loggedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`auditID`),
    KEY `idx_ea_request` (`requestID`),
    CONSTRAINT `fk_ea_request` FOREIGN KEY (`requestID`) REFERENCES `tblErasureRequest`(`requestID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 209_giving_kept_donors.sql (roll-out package A2b) ───────────────────
-- The name and home address of a donor who has asked to be erased, kept for
-- tax reasons until a keep-until date, then cleared by the retention job.
-- It sits HERE, after the erasure tables and not with the giving tables,
-- because it links to tblErasureRequest and this file runs top to bottom.
-- See that migration's header for why the table exists and what was rejected.
CREATE TABLE IF NOT EXISTS `tblGivingKeptDonors` (
    `keptDonorID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`           INT          NOT NULL COMMENT 'Which organisation these giving records belong to. Each organisation has its own rule for how long the name is kept',
    `donorID`          INT          NOT NULL COMMENT 'The emptied account that the kept gifts, declarations and statements still point at. The account has no name on it; the name is kept on this row, and beside the same number on any pastoral, safeguarding or check-in record the person made (D-113, #703)',
    `erasureRequestID` INT          DEFAULT NULL COMMENT 'The erasure request that made this row. The line written when the name is finally cleared goes on that request''s audit trail, so one report tells the whole story',
    `fullName`         VARCHAR(255) DEFAULT NULL COMMENT 'The donor''s name as it was when they were erased. Emptied by the retention job when the keep-until date has passed. Empty (NULL, never a blank) from the start when no name could be kept: the account had already been emptied, or it held no name (#941)',
    `address`          VARCHAR(500) DEFAULT NULL COMMENT 'Home address when erased: from the newest tax declaration at this organisation, otherwise from the account. Emptied by the retention job with the name',
    `postcode`         VARCHAR(20)  DEFAULT NULL COMMENT 'Postcode when erased, from the same declaration. Emptied by the retention job with the name',
    `scope`            ENUM('receipted','all') NOT NULL COMMENT 'Which gifts kept the name on the day: only those with a tax declaration, receipt or statement (receipted), or every gift (all). Kept for the record; changing the setting later does not change this',
    `lastGiftDate`     DATE         NOT NULL COMMENT 'A DATE ON A CALENDAR, not a moment in time: the day of the donor''s last kept gift. The keep-until date is worked out from this each time it is needed, from the organisation''s settings as they are then; it is never stored',
    `keptGiftCount`    INT          NOT NULL DEFAULT 0 COMMENT 'How many gifts kept the donor''s name when this row was made. For the settings page and the audit lines',
    `createdAt`        DATETIME     NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): when the erasure made this row. Shown only; nothing is worked out from it',
    `clearedAt`        DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(). Empty means the name is still kept. Set when the retention job removes the name; the row itself stays as the record that it happened',
    PRIMARY KEY (`keptDonorID`),
    UNIQUE KEY `uq_gkd_site_donor` (`siteID`, `donorID`),
    KEY `idx_gkd_site_cleared` (`siteID`, `clearedAt`),
    KEY `idx_gkd_donor` (`donorID`),
    KEY `idx_gkd_request` (`erasureRequestID`),
    CONSTRAINT `fk_gkd_site`    FOREIGN KEY (`siteID`)           REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_gkd_donor`   FOREIGN KEY (`donorID`)          REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT,
    CONSTRAINT `fk_gkd_request` FOREIGN KEY (`erasureRequestID`) REFERENCES `tblErasureRequest`(`requestID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='The name and home address of a donor who asked to be erased, kept for tax reasons until a keep-until date (roll-out package A2b)';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('account/my-data',           'account/my-data.php',           1),
    ('account/erasure-request',   'account/erasure-request.php',   1),
    ('account/erasure-confirm',   'account/erasure-confirm.php',   0),
    ('admin/erasure-requests',    'admin/erasure/index.php',       1),
    ('admin/erasure-requests/process', 'admin/erasure/process.php', 1),
    ('admin/erasure-requests/report',  'admin/erasure/report.php',  1),
    ('privacy/policy',            'privacy/policy.php',            0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'privacy.allowAccountDelete', 'true', 'true', 0),
    (NULL, 'privacy.erasureContact',     '', '', 0),
    (NULL, 'privacy.financialRetentionYears', '6', '6', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Photos (migration 102, #236)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblPhotoAlbum` (
    `albumID`     INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL DEFAULT 1,
    `name`        VARCHAR(255) NOT NULL,
    `slug`        VARCHAR(200) NOT NULL,
    `description` TEXT         DEFAULT NULL,
    `visibility`  ENUM('public','volunteers','staff','admin_only') NOT NULL DEFAULT 'staff',
    `coverPhotoID` INT         DEFAULT NULL,
    `createdByID` INT          DEFAULT NULL,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`albumID`),
    UNIQUE KEY `uq_pa_site_slug` (`siteID`, `slug`),
    CONSTRAINT `fk_pa_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_pa_user` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `tblPhoto` (
    `photoID`           INT          NOT NULL AUTO_INCREMENT,
    `siteID`            INT          NOT NULL DEFAULT 1,
    `albumID`           INT          DEFAULT NULL,
    `uploadedByUserID`  INT          DEFAULT NULL,
    `filePath`          VARCHAR(255) NOT NULL,
    `originalFilename`  VARCHAR(255) DEFAULT NULL,
    `mimeType`          VARCHAR(60)  DEFAULT NULL,
    `fileSize`          INT          DEFAULT NULL,
    `widthPx`           INT          DEFAULT NULL,
    `heightPx`          INT          DEFAULT NULL,
    `caption`           TEXT         DEFAULT NULL,
    `visibility`        ENUM('public','volunteers','staff','admin_only','inherit') NOT NULL DEFAULT 'inherit',
    `status`            ENUM('pending_approval','approved','rejected') NOT NULL DEFAULT 'pending_approval',
    `moderatedByID`     INT          DEFAULT NULL,
    `moderatedAt`       DATETIME     DEFAULT NULL,
    `rejectionReason`   VARCHAR(500) DEFAULT NULL,
    `takenAt`           DATETIME     DEFAULT NULL,
    `createdAt`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`photoID`),
    KEY `idx_ph_site_status` (`siteID`, `status`),
    KEY `idx_ph_album`       (`albumID`),
    KEY `idx_ph_uploader`    (`uploadedByUserID`),
    CONSTRAINT `fk_ph_site`     FOREIGN KEY (`siteID`)           REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_ph_album`    FOREIGN KEY (`albumID`)          REFERENCES `tblPhotoAlbum`(`albumID`) ON DELETE SET NULL,
    CONSTRAINT `fk_ph_uploader` FOREIGN KEY (`uploadedByUserID`) REFERENCES `tblUsers`(`userID`)       ON DELETE SET NULL,
    CONSTRAINT `fk_ph_moderator` FOREIGN KEY (`moderatedByID`)   REFERENCES `tblUsers`(`userID`)       ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('photos',                'photos/index.php',          0),
    ('photos/album',          'photos/album.php',          0),
    ('photos/view',           'photos/view.php',           0),
    ('photos/serve',          'photos/serve.php',          0),
    ('photos/serve-raw',      'photos/serve-raw.php',      1),
    ('photos/upload',         'photos/upload.php',         1),
    ('admin/photos/queue',    'admin/photos/queue.php',    1),
    ('admin/photos/moderate', 'admin/photos/moderate.php', 1),
    ('admin/photos/albums',   'admin/photos/albums.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'photos.enabled',         '1', '1', 0),
    (NULL, 'photos.displayName',     'Photos', 'Photos', 0),
    (NULL, 'photos.displayIcon',     'fa-solid fa-images', 'fa-solid fa-images', 0),
    (NULL, 'photos.maxUploadMb',     '15', '15', 0),
    (NULL, 'photos.defaultVisibility','staff', 'staff', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Off-site backup sync log (migration 103, #249)
-- =============================================================================

CREATE TABLE IF NOT EXISTS `tblOffsiteSyncLog` (
    `logID`       INT          NOT NULL AUTO_INCREMENT,
    `runAt`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `triggeredBy` VARCHAR(50)  NOT NULL DEFAULT 'cron',
    `destination` VARCHAR(50)  NOT NULL,
    `snapshotName` VARCHAR(255) DEFAULT NULL,
    `bundleSize`  BIGINT       DEFAULT NULL,
    `durationSec` INT          DEFAULT NULL,
    `status`      ENUM('success','failed','skipped') NOT NULL,
    `errorMsg`    VARCHAR(500) DEFAULT NULL,
    `output`      MEDIUMTEXT   DEFAULT NULL,
    PRIMARY KEY (`logID`),
    KEY `idx_osl_run` (`runAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/maintenance/offsite-backup',     'admin/maintenance/offsite-backup.php',     1),
    ('admin/maintenance/offsite-backup/run', 'admin/maintenance/offsite-backup-run.php', 1),
    -- 📥 A backup as one encrypted file, and back again (migration 228).
    --    Both refuse anybody who is not a GLOBAL administrator in their own
    --    handler: a backup holds every organisation's data, not only one's own.
    ('admin/maintenance/backup/download',    'admin/maintenance/backup-download.php',    1),
    ('admin/maintenance/backup/import',      'admin/maintenance/backup-import.php',      1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'backup.offsite.enabled',     '0', '0', 0),
    (NULL, 'backup.offsite.destination', 'rclone', 'rclone', 0),
    (NULL, 'backup.offsite.rcloneRemote', '', '', 0),
    (NULL, 'backup.offsite.keepWeekly',  '8', '8', 0),
    (NULL, 'backup.offsite.keepMonthly', '12', '12', 0),
    (NULL, 'backup.offsite.alertEmail',  '', '', 0),
    -- ⏰ How often a backup is taken by itself, and how many are kept
    --    (migration 228). Installation-wide and must stay so: one database
    --    serves every organisation, so a backup is installation-wide by nature.
    --    There is nothing here for an organisation to lower, which is why these
    --    are NOT limit-type settings in the sense of #668.
    --
    --    DAILY BY DEFAULT because a scheduled backup only happens once the
    --    customer points their hosting company's scheduler at /cron/backup-run.
    --    Until they do, this changes nothing; "off" would mean somebody who DID
    --    wire it up got nothing, and was then e-mailed by the freshness alert
    --    about backups that were never going to be taken. Read in ONE place,
    --    cron/backup-run.php.
    (NULL, 'backup.schedule.frequency', 'daily', 'daily', 0),
    (NULL, 'backup.schedule.keep',      '7',     '7',     0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Disaster-recovery in-portal route (migration 104, #250)
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('help/disaster-recovery', 'help/disaster-recovery.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- =============================================================================
-- External error monitoring (migration 105, #143)
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/monitoring',      'admin/integrations/monitoring/index.php', 1),
    ('admin/integrations/monitoring/save', 'admin/integrations/monitoring/save.php',  1),
    ('admin/integrations/monitoring/test', 'admin/integrations/monitoring/test.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'monitoring.enabled',     '0', '0', 0),
    (NULL, 'monitoring.sentryDsn',   '',  '',  1),
    (NULL, 'monitoring.environment', '',  '',  0),
    (NULL, 'monitoring.sampleRate',  '1.0', '1.0', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Migration 106: REST API write-side CRUD endpoints (#157)
-- =============================================================================
-- Originally also registered informational tblRoutes rows for these
-- endpoints, but ApiRouter::dispatch() actually routes by URL pattern
-- (`api/{appName}/{action}`) → `{appName}/api/{action}.php` and NEVER
-- consults tblRoutes for api/* paths (see .claude/CLAUDE.md → "ApiRouter
-- routing trap") — those 10 rows were dead config, removed by migration 158
-- (#373 fold-in dead-route cleanup). The api.*.enabled settings flags below
-- are the real (and only) gate these endpoints need, so they stay.

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    -- Mirror the existing per-action enabled-flag convention from v1.0.
    -- Defaults to enabled — admins can turn individual endpoints off via
    -- /admin/settings if they don't want the API surface exposed.
    (NULL, 'api.announcements.create.enabled',     'true', 'true', 0),
    (NULL, 'api.announcements.update.enabled',     'true', 'true', 0),
    (NULL, 'api.announcements.delete.enabled',     'true', 'true', 0),
    (NULL, 'api.tasks.create.enabled',             'true', 'true', 0),
    (NULL, 'api.tasks.complete.enabled',           'true', 'true', 0),
    (NULL, 'api.tasks.delete.enabled',             'true', 'true', 0),
    (NULL, 'api.prayer-requests.create.enabled',   'true', 'true', 0),
    (NULL, 'api.prayer-requests.moderate.enabled', 'true', 'true', 0),
    (NULL, 'api.leadership.assign.enabled',        'true', 'true', 0),
    (NULL, 'api.leadership.unassign.enabled',      'true', 'true', 0),
    -- 🌐 Content translation's one endpoint (#485, #761, migration 248). This
    --    row only says the address exists. Whether anything is translated is
    --    `translation.enabled`, which ships '0' and is asked on every request.
    (NULL, 'api.translation.content.enabled',      'true', 'true', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Migration 107: Offline queue user-inspector route (#233)
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('account/offline-queue', 'account/offline-queue.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);


-- =============================================================================
-- Legacy seed backfill (#364 audit): rows from migrations 007 / 021 / 022 / 033
-- that were never ported into this file. Fresh installs only received them via
-- the installer's migration-replay safety net (#218).
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    -- from 007_admin_routes.sql
    ('admin',                  'admin/index.php',          1),
    ('admin/errors',           'admin/errors/index.php',   1),
    ('admin/activity',         'admin/activity/index.php', 1),
    ('admin/users',            'admin/users/index.php',    1),
    ('admin/users/save',       'admin/users/save.php',     1),
    ('admin/settings',         'settings/index.php',       1),
    -- from 022_expense_withdrawal.sql
    ('expenses/withdraw/save', 'expenses/withdraw/save.php', 1),
    -- from 033_reports.sql
    ('admin/reports',          'admin/reports/index.php',  1),
    ('admin/reports/data',     'admin/reports/data.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- from 021_display_format_settings.sql (#69)
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'display.dateFormat',     'j M Y',     'j M Y',     0),
    (NULL, 'display.timeFormat',     'H:i',       'H:i',       0),
    (NULL, 'display.dateTimeFormat', 'j M Y H:i', 'j M Y H:i', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Migration 110: Easy-wins bundle (#300 / #301 / #311)
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('account/my-prayer-list',    'account/my-prayer-list.php',    1),
    ('service-plans/live',        'service-plans/live.php',        1),
    ('service-plans/confidence',  'service-plans/confidence.php',  1),
    ('service-plans/live-toggle', 'service-plans/live-toggle.php', 1),
    ('recordings/notes-edit',     'recordings/notes-edit.php',     1),
    ('recordings/notes-save',     'recordings/notes-save.php',     1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- =============================================================================
-- Migration 111: COP easy wins — web push, webhooks, countdown widget
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    -- The countdown widget's two addresses (widget/countdown.json and
    -- widget/countdown) are deliberately ABSENT: #493 P4b removed them with
    -- the widget itself (migration 264, D-084). The door's own script,
    -- /w/{name}/door.js, is the countdown now.
    -- api/push/subscribe + api/push/unsubscribe removed by migration 158
    -- (#373 fold-in): dead tblRoutes config, ApiRouter never consults
    -- tblRoutes for api/* paths; the handlers remain parked pending #322.
    ('admin/integrations/webhooks',        'admin/integrations/webhooks/index.php', 1),
    ('admin/integrations/webhooks/save',   'admin/integrations/webhooks/save.php',  1),
    ('admin/integrations/webhooks/delete', 'admin/integrations/webhooks/delete.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'push.vapidPublicKey',  '',      '',      0),
    (NULL, 'push.vapidPrivateKey', '',      '',      1),
    (NULL, 'push.contact',         '',      '',      0),
    (NULL, 'push.enabled',         'false', 'false', 0),
    (NULL, 'webhooks.enabled',     'true',  'true',  0),
    (NULL, 'webhooks.timeout',     '10',    '10',    0),
    (NULL, 'webhooks.maxRetries',  '5',     '5',     0),
    -- 🧾 How long a webhook's payload is kept, in days (#713). 0 would mean
    --    "for ever" and is deliberately NOT the default: these payloads carry a
    --    donor's name and postal address on the way in, and a child's name or a
    --    prayer-request subject on the way out, and nothing else ever removed
    --    them. Capped by the installation and readable only through
    --    `Portal\Core\WebhookRetention`.
    (NULL, 'webhooks.payload.retentionDays', '90', '90', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- ── from 166_webhook_retry.sql (#324 v1.1) ──────────────────────────────
-- webhooks.cron_token seeded EMPTY (isSensitive=1) -- same "admin must set
-- a real token" convention as assets.cron_token/reminders.cron_token; an
-- empty stored token ALWAYS 403s cron/webhook-retry.php.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'webhooks.cron_token', '', '', 1)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('cron/webhook-retry', 'cron/webhook-retry.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- =============================================================================
-- Migration 112: Events Calendar easy wins (#326 / #331 / #334 / #337 / #339)
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('calendar/submit',           'calendar/submit.php',           0),
    ('calendar/submit-save',      'calendar/submit-save.php',      0),
    ('admin/calendar/moderation', 'admin/calendar/moderation.php', 1),
    ('admin/calendar/moderate',   'admin/calendar/moderate.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);
-- 'calendar/views/photo' used to be seeded in the statement above as an
-- address of its own. The file was written as a piece of the calendar page,
-- expecting the events to be fetched already, so opened directly it crashed
-- with a server error. Migration 196 deletes the address from existing
-- installations (#501). Nothing includes the file today: 'photo' is not in
-- calendar/index.php's $validViews list. That is left to the calendar app's
-- owner, who should either add 'photo' to the list or delete the file.

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'calendar.publicSubmit.enabled',         'true', 'true', 0),
    (NULL, 'calendar.publicSubmit.allowAnonymous',  'true', 'true', 0),
    (NULL, 'calendar.publicSubmit.requireCaptcha',  'true', 'true', 0),
    (NULL, 'calendar.publicSubmit.notifySubmitter', 'true', 'true', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Migrations 114-121: event coordinator / volunteering / attendance grid /
-- crews / jobs / broadcast / multi-orgs / RSVP tokens — routes only
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    -- 114_event_coordinator_role.sql
    ('calendar/my-events',                'calendar/my-events.php',                1),
    ('admin/calendar/coordinators',       'admin/calendar/coordinators.php',      1),
    ('admin/calendar/coordinators/save',  'admin/calendar/coordinators-save.php', 1),
    -- 115_volunteer_resource_portal.sql
    ('account/my-volunteering',           'account/my-volunteering.php',          1),
    -- 116_multi_day_attendance_grid.sql
    ('calendar/event/attendance',         'calendar/event-attendance.php',        1),
    ('calendar/event/attendance/mark',    'calendar/event-attendance-mark.php',   1),
    -- 117_event_crews.sql
    ('calendar/event/crews',              'calendar/event-crews.php',             1),
    ('calendar/event/crews/save',         'calendar/event-crews-save.php',        1),
    -- 118_event_jobs.sql
    ('calendar/event/jobs',               'calendar/event-jobs.php',              1),
    ('calendar/event/jobs/save',          'calendar/event-jobs-save.php',         1),
    -- 119_event_broadcast.sql
    ('calendar/event/broadcast',          'calendar/event-broadcast.php',         1),
    ('calendar/event/broadcast/send',     'calendar/event-broadcast-send.php',    1),
    -- 120_event_multiple_orgs.sql
    ('admin/calendar/event-orgs',         'admin/calendar/event-orgs.php',        1),
    ('admin/calendar/event-orgs/save',    'admin/calendar/event-orgs-save.php',   1),
    -- 121_event_rsvp_tokens.sql
    ('calendar/rsvp-by-link',             'calendar/rsvp-by-link.php',            0),
    ('calendar/event/invites',            'calendar/event-invites.php',           1),
    ('calendar/event/invites/send',       'calendar/event-invites-send.php',      1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- =============================================================================
-- Migrations 122-129: reminders / public landing / registrations / DBS /
-- auto-build / widgets / occurrence overrides / external feeds
-- =============================================================================

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    -- 122_event_reminders.sql (#329)
    (NULL, 'reminders.enabled',                          '1',  '1',  0),
    (NULL, 'reminders.cron_token',                       '',   '',   1),
    -- 123_event_public_landing.sql (#346)
    (NULL, 'public_landing.show_qr',                     '1',  '1',  0),
    (NULL, 'public_landing.show_countdown',              '1',  '1',  0),
    -- 125_dbs_safeguarding.sql
    (NULL, 'safeguarding.dbs_required_for_coordinators', '0',  '0',  0),
    (NULL, 'safeguarding.dbs_renewal_warning_days',      '90', '90', 0),
    -- 129_external_calendar_feeds.sql (#327)
    (NULL, 'feeds.cron_token',                           '',   '',   1)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    -- 122_event_reminders.sql
    ('cron/event-reminders',             'cron/event-reminders.php',             0),
    ('admin/calendar/reminders',         'admin/calendar/reminders.php',         1),
    -- 124_event_registrations.sql (#347)
    ('calendar/event/register',          'calendar/event-register.php',          0),
    ('calendar/event/register/save',     'calendar/event-register-save.php',     0),
    ('admin/calendar/registrations',     'admin/calendar/registrations.php',     1),
    ('admin/calendar/registrations/act', 'admin/calendar/registrations-act.php', 1),
    -- 125_dbs_safeguarding.sql
    ('admin/safeguarding/dbs',           'admin/safeguarding/dbs.php',           1),
    ('admin/safeguarding/dbs/save',      'admin/safeguarding/dbs-save.php',      1),
    ('account/safeguarding',             'account/safeguarding.php',             1),
    -- 126_event_auto_build.sql
    ('calendar/event/crews/auto-build',  'calendar/event-crews-auto-build.php',  1),
    ('calendar/event/jobs/auto-assign',  'calendar/event-jobs-auto-assign.php',  1),
    -- 127_embeddable_widgets.sql
    -- 128_event_occurrence_overrides.sql
    ('calendar/event/overrides',         'calendar/event-overrides.php',         1),
    -- 129_external_calendar_feeds.sql
    ('admin/calendar/feeds',             'admin/calendar/feeds.php',             1),
    ('admin/calendar/feeds/save',        'admin/calendar/feeds-save.php',        1),
    ('cron/import-feeds',                'cron/import-feeds.php',                0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- =============================================================================
-- Migrations 130-136: anonymous attendance / decision moments / salvation
-- cards / livestream analytics / denominational reports / songs / kids
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    -- 130_anonymous_attendance.sql
    ('attend',                        'calendar/anon-checkin.php',        0),
    ('attend/save',                   'calendar/anon-checkin-save.php',   0),
    -- 131_decision_moments.sql
    ('calendar/event/decisions',      'calendar/event-decisions.php',     1),
    ('calendar/event/decisions/bump', 'calendar/event-decisions-bump.php', 1),
    -- 132_salvation_cards.sql
    ('decision-card',                 'salvation/card.php',               0),
    ('decision-card/save',            'salvation/card-save.php',          0),
    ('admin/decision-cards',          'admin/salvation/cards.php',        1),
    ('admin/decision-cards/act',      'admin/salvation/cards-act.php',    1),
    -- 133_livestream_analytics.sql (#318) — api/livestream/ping removed by
    -- migration 158 (#373 fold-in): dead tblRoutes config, superseded by
    -- migration 144's relocation to _apps/livestream/api/ping.php (which
    -- ApiRouter reaches directly by convention path, no tblRoutes needed).
    -- 134_denominational_reports.sql
    ('admin/reports/denominational',  'admin/reports/denominational.php', 1),
    -- 135_song_library.sql (#309)
    ('worship/songs',                 'worship/songs.php',                1),
    ('worship/song',                  'worship/song.php',                 1),
    ('worship/songs/save',            'worship/songs-save.php',           1),
    -- 136_kid_checkin.sql
    ('kids/profiles',                 'kids/profiles.php',                1),
    ('kids/profiles/save',            'kids/profiles-save.php',           1),
    ('kids/checkin',                  'kids/checkin.php',                 1),
    ('kids/checkin/do',               'kids/checkin-do.php',              1),
    ('kids/checkout',                 'kids/checkout.php',                1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    -- 135_song_library.sql
    (NULL, 'worship.ccli_account_number', '', '', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- =============================================================================
-- Migrations 137-144: worship plans / presenter / phase 3 / host console /
-- API keys / discipleship / live chat / push prompts
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    -- 137_worship_service_plans.sql
    ('worship/plans',                          'worship/plans.php',                       1),
    ('worship/plan',                           'worship/plan.php',                        1),
    ('worship/plan/save',                      'worship/plan-save.php',                   1),
    -- 138_worship_present_state.sql (#308)
    ('worship/present',                        'worship/present.php',                     1),
    ('worship/display',                        'worship/display.php',                     0),
    -- api/worship/state + api/worship/advance removed by migration 158
    -- (#373/#0.2 fold-in): dead tblRoutes config (ApiRouter never consults
    -- tblRoutes for api/* paths) that also pointed at handlers relocated to
    -- the reachable convention path _apps/worship/api/{state,advance}.php.
    -- 139_worship_phase3.sql
    ('worship/plan/reorder',                   'worship/plan-reorder.php',                1),
    ('worship/plan/link',                      'worship/plan-link.php',                   1), -- migration 173
    ('admin/reports/ccli',                     'admin/reports/ccli.php',                  1),
    -- 140_host_console.sql (#317)
    ('admin/host-console',                     'admin/host-console/index.php',            1),
    ('admin/host-console/event',               'admin/host-console/event.php',            1),
    -- 141_api_keys.sql (#323)
    ('admin/integrations/api-keys',            'admin/integrations/api-keys.php',         1),
    ('admin/integrations/api-keys/save',       'admin/integrations/api-keys-save.php',    1),
    ('admin/integrations/api-keys/revoke',     'admin/integrations/api-keys-revoke.php',  1),
    ('admin/integrations/api-keys/rotate',     'admin/integrations/api-keys-rotate.php',  1),
    -- 142_discipleship_pathways.sql (#303)
    ('admin/discipleship/pathways',            'admin/discipleship/pathways.php',         1),
    ('admin/discipleship/pathways/new',        'admin/discipleship/pathway-form.php',     1),
    ('admin/discipleship/pathways/edit',       'admin/discipleship/pathway-form.php',     1),
    ('admin/discipleship/pathways/save',       'admin/discipleship/pathway-save.php',     1),
    ('admin/discipleship/pathways/delete',     'admin/discipleship/pathway-delete.php',   1),
    ('admin/discipleship/pathways/step/save',  'admin/discipleship/step-save.php',        1),
    ('admin/discipleship/pathways/step/delete','admin/discipleship/step-delete.php',      1),
    -- 143_cop_live_chat.sql (#313)
    ('admin/live/chat',                        'admin/live/chat.php',                     1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    -- 139_worship_phase3.sql — NOTE: value is a literal regex; the SQL below
    -- stores the 10 characters  /\n\s*\n/  (backslash-escapes, copy EXACTLY)
    (NULL, 'worship.song_verse_separator',      '/\\n\\s*\\n/', '/\\n\\s*\\n/', 0),
    -- 142_discipleship_pathways.sql
    (NULL, 'discipleship.enabled',              'true', 'true', 0),
    -- 143_cop_live_chat.sql
    (NULL, 'chat.enabled',                      'false', 'false', 0),
    (NULL, 'chat.autoApprove',                  'false', 'false', 0),
    (NULL, 'chat.maxBodyChars',                 '500',   '500',   0),
    (NULL, 'chat.maxMsgsPerWindow',             '5',     '5',     0),
    (NULL, 'chat.windowSeconds',                '60',    '60',    0),
    (NULL, 'chat.profanityList',                '',      '',      0),
    (NULL, 'api.livechat.send.enabled',         'true',  'true',  0),
    (NULL, 'api.livechat.list.enabled',         'true',  'true',  0),
    (NULL, 'api.livechat.moderate.enabled',     'true',  'true',  0),
    -- 144_host_push_prompts.sql
    (NULL, 'api.livechat.prompts.enabled',        'true', 'true', 0),
    (NULL, 'api.livechat.prompt-publish.enabled', 'true', 'true', 0),
    (NULL, 'api.livestream.ping.enabled',         'true', 'true', 0),
    (NULL, 'chat.promptDefaultExpirySecs',        '300',  '300',  0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);


-- =============================================================================
-- Migration 145: Community Noticeboard — poster wall (#360)
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard', 'noticeboard/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'noticeboard.enabled',            'true',                  'true',                  0),
    (NULL, 'noticeboard.displayName',        'Noticeboard',           'Noticeboard',           0),
    (NULL, 'noticeboard.displayIcon',        'fa-solid fa-thumbtack', 'fa-solid fa-thumbtack', 0),
    (NULL, 'noticeboard.brandColor',         '#caa063',               '#caa063',               0),
    (NULL, 'api.noticeboard.list.enabled',   'true',                  'true',                  0),
    (NULL, 'api.noticeboard.save.enabled',   'true',                  'true',                  0),
    (NULL, 'api.noticeboard.qr.enabled',     'true',                  'true',                  0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);


-- =============================================================================
-- Migration 147: REST API v1 write surface — schema + primitives (#323 Phase 2 B1)
-- =============================================================================

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'api.attendance.create.enabled',    'true',    'true',    0),
    (NULL, 'api.attendance.update.enabled',    'true',    'true',    0),
    (NULL, 'api.attendance.delete.enabled',    'true',    'true',    0),
    (NULL, 'api.documents.create.enabled',     'true',    'true',    0),
    (NULL, 'api.documents.update.enabled',     'true',    'true',    0),
    (NULL, 'api.documents.delete.enabled',     'true',    'true',    0),
    (NULL, 'api.expenses.create.enabled',      'true',    'true',    0),
    (NULL, 'api.expenses.update.enabled',      'true',    'true',    0),
    (NULL, 'api.expenses.delete.enabled',      'true',    'true',    0),
    (NULL, 'api.users.create.enabled',         'false',   'false',   0),
    (NULL, 'api.users.update.enabled',         'false',   'false',   0),
    (NULL, 'api.rateLimit.perKey.maxRequests', '300',     '300',     0),
    (NULL, 'api.rateLimit.perKey.windowMinutes','5',      '5',       0),
    (NULL, 'api.keys.rotationGraceHours',      '24',      '24',      0),
    (NULL, 'documents.api.maxUploadBytes',     '10485760','10485760',0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);


-- =============================================================================
-- Migration 148: Prayer chain — assignment residuals (#311)
-- =============================================================================
-- partnerNote / partnerLastPrayedAt columns are ported inline into the
-- tblPrayerRequests CREATE TABLE above (SECTION with "matches migration 039").

-- 🛡️ Seed the prayer_team role if not already present (matches migration 148;
-- App::hasRole() + api/moderate.php both reference this exact roleKey).
INSERT INTO `tblRoles` (`roleKey`, `roleName`)
    SELECT 'prayer_team', 'Prayer Team'
    WHERE NOT EXISTS (SELECT 1 FROM `tblRoles` WHERE `roleKey` = 'prayer_team');

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'prayer-requests.autoAssign',     'false', 'false', 0),
    (NULL, 'prayer-requests.notifyOnAssign', 'true',  'true',  0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('account/my-prayer-list/save', 'account/my-prayer-list-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);


-- =============================================================================
-- Migration 149: Noticeboard — real media upload pipeline (#363)
-- =============================================================================
-- tblNoticeboardUploads CREATE is ported inline into the migration-ported
-- table section below (banner "-- ── from 149_noticeboard_upload.sql ──").

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/media', 'noticeboard/media.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'api.noticeboard.upload.enabled', 'true',     'true',     0),
    (NULL, 'noticeboard.upload.maxBytes',    '15728640', '15728640', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);


-- =============================================================================
-- Migration 150: Giving — two-person offering count session (#299 sub-feature 1)
-- =============================================================================
-- tblCountSessions / tblCountEnvelopes CREATEs are ported inline into the
-- migration-ported table section below (banner
-- "-- ── from 150_offering_count_sessions.sql ──").

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('giving/count',         'giving/count/index.php',   1),
    ('giving/count/session', 'giving/count/session.php', 1),
    ('giving/count/save',    'giving/count/save.php',    1),
    ('giving/count/close',   'giving/count/close.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'giving.countRequiresTwoCounters', 'true', 'true', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);


-- =============================================================================
-- Migration 151: Giving — pledge campaigns (#299 sub-feature 2)
-- =============================================================================
-- tblPledgeCampaigns / tblPledges CREATEs, plus the campaignID/pledgeID
-- columns + keys + FKs inline on tblGivingEntry, are ported into the
-- tblGivingEntry section above (banner "-- ── from 151_giving_pledge_campaigns.sql
-- (#299) ──").

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('giving/campaigns',     'giving/campaigns.php',     1),
    ('giving/campaign',      'giving/campaign.php',      1),
    ('giving/campaign-save', 'giving/campaign-save.php', 1),
    ('giving/pledge-save',   'giving/pledge-save.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);


-- =============================================================================
-- Migration 152: Giving — bank reconciliation (#299 sub-feature 3)
-- =============================================================================
-- tblBankImports / tblBankTxns CREATEs are ported inline above (banner
-- "-- ── from 152_bank_reconciliation.sql (#299 sub-feature 3) ──").

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('giving/reconcile',        'giving/reconcile/index.php',  1),
    ('giving/reconcile/import', 'giving/reconcile/import.php', 1),
    ('giving/reconcile/view',   'giving/reconcile/view.php',   1),
    ('giving/reconcile/match',  'giving/reconcile/match.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'giving.reconcile.toleranceDays', '5', '5', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);


-- =============================================================================
-- Migration 153: Discipleship — per-user progress + auto-completion (#303 Phase 2)
-- =============================================================================
-- tblPathwayEnrolments / tblPathwayProgress CREATEs are ported inline above
-- (banner "-- ── from 153_discipleship_progress.sql (#303 Phase 2) ──"); the
-- autoRule / autoRefID columns are folded directly into the tblPathwaySteps
-- CREATE TABLE above (from migration 142) rather than kept as a separate
-- ALTER block, per house convention for schema/seed parity.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('discipleship',                          'discipleship/index.php',                 1),
    ('discipleship/view',                     'discipleship/view.php',                  1),
    ('admin/discipleship/progress',           'admin/discipleship/progress.php',        1),
    ('admin/discipleship/progress/pathway',   'admin/discipleship/progress-pathway.php',1),
    ('admin/discipleship/progress/member',    'admin/discipleship/progress-member.php', 1),
    ('admin/discipleship/enrol',              'admin/discipleship/enrol-save.php',      1),
    ('admin/discipleship/progress/mark',      'admin/discipleship/progress-mark.php',   1),
    ('cron/discipleship-sweep',               'cron/discipleship-sweep.php',             0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'discipleship.displayName', 'Discipleship',      'Discipleship',      0),
    (NULL, 'discipleship.displayIcon', 'fa-solid fa-route', 'fa-solid fa-route', 0),
    (NULL, 'discipleship.brandColor',  '#a855f7',           '#a855f7',           0),
    (NULL, 'discipleship.cron_token',  '',                  '',                  1)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);


-- =============================================================================
-- Migration 154: Service-plan confidence-monitor messages (#300 v2)
-- =============================================================================
-- tblServicePlanMessages CREATE is ported inline in the "Tables added in
-- numbered migrations 105+" section below (banner "-- ── from
-- 154_service_plan_messages.sql (#300 v2) ──"). Plain `service-plans/*`
-- page routes — NOT under `api/*` — so no `api.*.enabled` seed; the
-- feature inherits the existing `service_plans.enabled` app gate.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('service-plans/live-message', 'service-plans/live-message.php', 1),
    ('service-plans/message-poll', 'service-plans/message-poll.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);


-- =============================================================================
-- Migration 155: Event Team Hub — Phase 1 (#386)
-- =============================================================================
-- tblEventHubResources / tblEventHubVideos CREATEs are ported inline into
-- the migration-ported table section below (banner "-- ── from
-- 155_event_team_hub.sql (#386) ──"). Video handling in Phase 1 is
-- external references only (paste a YouTube/Vimeo URL or a Cloudflare
-- Stream UID) with signed-URL playback via `Portal\Core\VideoEmbed`; the
-- Cloudflare management API, direct-upload endpoints, upload JS, and
-- `$cspConnectExtra` are out of scope (Phase 1.5 follow-up). Only the
-- routes whose handler files ship in this migration are seeded — no
-- `api.*` flags needed (plain `tblRoutes` page routes, not `api/*`).

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('calendar/event/hub',                        'calendar/event-hub.php',                          1),
    ('calendar/event/hub/save',                    'calendar/event-hub-save.php',                     1),
    ('admin/integrations/cloudflare-stream',       'admin/integrations/cloudflare-stream/index.php',  1),
    ('admin/integrations/cloudflare-stream/save',  'admin/integrations/cloudflare-stream/save.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ── from 156_event_team_hub_upload.sql (#386 Phase 1.5) ──────────────────────
-- Direct-upload mint / status-poll / per-video Stream-settings page routes.
-- Routes-only migration: the tblEventHubVideos upload-lifecycle columns and
-- every cfstream.* setting already shipped in 155 above; 156 only adds the 3
-- routes whose handler files ship alongside it.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('calendar/event/hub/upload-url',     'calendar/event-hub-upload-url.php',     1),
    ('calendar/event/hub/video-status',   'calendar/event-hub-video-status.php',   1),
    ('calendar/event/hub/video-settings', 'calendar/event-hub-video-settings.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`) VALUES
    ('cfstream.enabled',                  'false', 0, 'false'),
    ('cfstream.accountID',                '',      0, ''),
    ('cfstream.customerCode',             '',      0, ''),
    ('cfstream.apiToken',                 '',      1, ''),
    ('cfstream.signingKeyID',             '',      0, ''),
    ('cfstream.signingKeyPem',            '',      1, ''),
    ('cfstream.tokenTtlSeconds',          '21600', 0, '21600'),
    ('cfstream.maxUploadDurationSeconds', '3600',  0, '3600'),
    ('cfstream.uploadMintPerHour',        '20',    0, '20'),
    ('cfstream.defaultRequireSignedUrls', 'true',  0, 'true'),
    ('cfstream.allowedOrigins',           '',      0, '')
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- ── from 157_eventhub_api.sql (#387) ──────────────────────────────────────────
-- Enable flags for the two new Event Team Hub REST API read endpoints
-- (`_apps/calendar/api/hub-resources.php` / `hub-videos.php`, projectBookIT
-- Phase 3 integration). Settings-only — no schema, no tblRoutes (`api/*`
-- paths never consult tblRoutes, see .claude/CLAUDE.md → "ApiRouter routing
-- trap").
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'api.calendar.hub-resources.enabled', 'true', 'true', 0),
    (NULL, 'api.calendar.hub-videos.enabled',    'true', 'true', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- ── from 158_worship_api_route_cleanup.sql (#373 / #308 / #255 / #386) ────────
-- (1) Enable flags for the relocated worship live-sync endpoints
-- (`_apps/worship/api/{state,advance}.php` — moved from the unreachable
-- legacy `_apps/api/worship-{state,advance}.php`, precedent: migration 144's
-- livestream/ping relocation). (2) AppRegistry enable flags for
-- worship/salvation/kids — trap: `AppRegistry::isEnabled()` returns FALSE
-- when the setting is missing, and these three had none before being
-- registered this session, so they MUST be seeded 'true' to stay on
-- (noticeboard.enabled already seeded — migration 145, not repeated). The
-- matching dead-route DELETE (19 `api/*` tblRoutes rows removed from the
-- seed blocks above) needs no full_schema counterpart — a fresh install
-- never inserts them in the first place. (3) Cloudflare Stream "Test
-- connection" page route — plain tblRoutes row (not api/*), mirrors the two
-- sibling rows already seeded by migration 155 above.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'api.worship.state.enabled',   'true', 'true', 0),
    (NULL, 'api.worship.advance.enabled', 'true', 'true', 0),
    (NULL, 'worship.enabled',             'true', 'true', 0),
    (NULL, 'salvation.enabled',           'true', 'true', 0),
    (NULL, 'kids.enabled',                'true', 'true', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/cloudflare-stream/test', 'admin/integrations/cloudflare-stream/test.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ── from 163_tours_api_route_fix.sql (gap fix D2) ──────────────────────────
-- Enable flags for the tour-playback endpoints, relocated from the
-- unreachable legacy `_apps/api/tours/{active,complete}.php` to the
-- convention path `_apps/tours/api/{active,complete}.php` in this same
-- change (same bug class as the migration-158 worship live-sync fix above —
-- ApiRouter never consults tblRoutes for api/* paths). A fresh install must
-- see these flags 'true' or /admin/tours' tours would 403 for everyone.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'api.tours.active.enabled',   'true', 'true', 0),
    (NULL, 'api.tours.complete.enabled', 'true', 'true', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- ── from 164_kids_care_prayer_gap_fixes.sql (C1-C4 data-governance fixes) ──
-- Only C1 (Kids check-in/out terminal had no role gate) needs a seed row —
-- the `kids_team` role, so an admin has something to grant at /admin/users
-- once the PHP-side gate (App::isAdmin() || App::hasRole('kids_team')) is
-- in place. WHERE NOT EXISTS idiom matches migrations 148 (prayer_team) /
-- 159 (asset_manager). C2 (parent self-service edit/deactivate), C3
-- (GdprEraser care-table catalogue entries) and C4 (praise/kind filtering)
-- are pure-PHP fixes against already-existing columns/indexes — nothing to
-- fold in here for those three.
INSERT INTO `tblRoles` (`roleKey`, `roleName`)
    SELECT 'kids_team', 'Kids Team'
    WHERE NOT EXISTS (SELECT 1 FROM `tblRoles` WHERE `roleKey` = 'kids_team');


-- =============================================================================
-- Tables added in numbered migrations 105+ — appended for fresh-install parity.
-- Maintained automatically; do NOT hand-edit duplicates. See the same
-- definitions in web/_sql/{105..144}_*.sql for the source of truth + comments.
-- =============================================================================

-- ── from 110_easy_wins_bundle.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblRecordingNote` (
    `noteID`        INT          NOT NULL AUTO_INCREMENT,
    `recordingID`   INT          NOT NULL,
    `format`        ENUM('markdown','pdf','fill_in_blanks') NOT NULL DEFAULT 'markdown',
    `body`          MEDIUMTEXT   DEFAULT NULL
                    COMMENT 'Markdown source (when format=markdown)',
    `documentPath`  VARCHAR(255) DEFAULT NULL
                    COMMENT 'Path under _uploads/recording-notes/ (when format=pdf, v2)',
    `publishedAt`   DATETIME     DEFAULT NULL
                    COMMENT 'NULL = unpublished draft (only the author + admins see it)',
    `createdByID`   INT          DEFAULT NULL,
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`noteID`),
    KEY `idx_rn_recording` (`recordingID`),
    CONSTRAINT `fk_rn_recording` FOREIGN KEY (`recordingID`) REFERENCES `tblRecording`(`recordingID`) ON DELETE CASCADE,
    CONSTRAINT `fk_rn_user`      FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`)       ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 111_cop_easy_wins.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblPushSubscriptions` (
    `subID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1,
    `userID`       INT          DEFAULT NULL
                   COMMENT 'NULL = anonymous device subscription',
    `endpoint`     VARCHAR(500) NOT NULL
                   COMMENT 'Push service URL from PushSubscription.endpoint',
    `p256dhKey`    VARCHAR(255) NOT NULL
                   COMMENT 'Subscriber public key (base64url)',
    `authKey`      VARCHAR(255) NOT NULL
                   COMMENT 'Auth secret (base64url)',
    `userAgent`    VARCHAR(255) DEFAULT NULL,
    -- Per-channel opt-in. Channels: 'livestream' (we are live), 'reminders'
    -- (upcoming service in 1h), 'announcements'. JSON array of channel keys.
    `channels`     VARCHAR(500) NOT NULL DEFAULT '["livestream","reminders"]',
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `lastUsedAt`   DATETIME     DEFAULT NULL,
    `isActive`     TINYINT(1)   NOT NULL DEFAULT 1,
    -- ── from 177_web_push_sender.sql ── dead-subscription pruning (RFC 8030 §7.3)
    `failCount`      TINYINT UNSIGNED NOT NULL DEFAULT 0
                     COMMENT 'Consecutive transient (429/5xx/timeout) failures; >= 8 deactivates the subscription',
    `lastFailureAt`  DATETIME DEFAULT NULL COMMENT 'Timestamp of the most recent transient send failure',
    `lastHttpStatus` SMALLINT DEFAULT NULL COMMENT 'Last push-service HTTP response code (201/404/410/429/5xx) — diagnostics on the admin page',
    PRIMARY KEY (`subID`),
    UNIQUE KEY `uq_ps_endpoint` (`endpoint`(255)),
    KEY `idx_ps_user`   (`userID`),
    KEY `idx_ps_site`   (`siteID`, `isActive`),
    CONSTRAINT `fk_ps_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_ps_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 111_cop_easy_wins.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblWebhooks` (
    `webhookID`     INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `name`          VARCHAR(100) NOT NULL,
    -- Comma-separated event keys the webhook subscribes to. Wildcard 'all'
    -- subscribes to every event. Pattern: 'app.action' (e.g.
    -- 'prayer-requests.created', 'expenses.approved', 'livestream.started').
    `eventTypes`    VARCHAR(500) NOT NULL DEFAULT 'all',
    `targetUrl`     VARCHAR(500) NOT NULL,
    -- HMAC-SHA256 signing secret. Receiver verifies via X-Webhook-Signature
    -- header (hex of HMAC over the request body).
    `signingSecret` VARCHAR(255) NOT NULL,
    `isActive`     TINYINT(1)   NOT NULL DEFAULT 1,
    `createdByID`  INT          DEFAULT NULL,
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `lastDeliveryAt` DATETIME    DEFAULT NULL,
    PRIMARY KEY (`webhookID`),
    KEY `idx_wh_site_active` (`siteID`, `isActive`),
    CONSTRAINT `fk_wh_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_wh_user` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 111_cop_easy_wins.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblWebhookDeliveries` (
    `deliveryID`    BIGINT       NOT NULL AUTO_INCREMENT,
    `webhookID`     INT          NOT NULL,
    `eventType`     VARCHAR(100) NOT NULL,
    `payload`       MEDIUMTEXT   NOT NULL COMMENT 'JSON event payload as sent',
    `payloadHash`   CHAR(64)     DEFAULT NULL COMMENT 'sha256 of payload (for replay dedupe)',
    `status`        ENUM('pending','delivered','failed','dead') NOT NULL DEFAULT 'pending',
    `attemptCount`  INT          NOT NULL DEFAULT 0,
    `lastAttemptAt` DATETIME     DEFAULT NULL,
    `nextRetryAt`   DATETIME     DEFAULT NULL COMMENT 'Earliest time the async retry worker may re-attempt this delivery (exponential backoff, migration 166, #324 v1.1)',
    `responseCode`  INT          DEFAULT NULL,
    `responseSnippet` VARCHAR(500) DEFAULT NULL COMMENT 'Why a delivery did not succeed: ONE word from SafeFetch::POST_REASONS (refused, not-allowed, too-slow, unreachable, http-status, no-curl); NULL when delivered, and also once the payload clear-out (#713) has emptied a failed row past the payload period, so NULL alone does not mean delivered. Never the receiver reply and never the address (#615). Rows written before #615 may hold up to 500 characters of a reply until the payload clear-out (#713) empties them',
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`deliveryID`),
    KEY `idx_wd_webhook`  (`webhookID`, `status`),
    KEY `idx_wd_pending`  (`status`, `lastAttemptAt`),
    KEY `idx_wd_retry`    (`status`, `nextRetryAt`),
    CONSTRAINT `fk_wd_webhook` FOREIGN KEY (`webhookID`) REFERENCES `tblWebhooks`(`webhookID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 114_event_coordinator_role.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblEventCoordinators` (
    `coordinatorID` INT          NOT NULL AUTO_INCREMENT,
    `eventID`       INT          NOT NULL,
    `userID`        INT          NOT NULL,
    `grantedByID`   INT          DEFAULT NULL COMMENT 'Admin who granted (NULL = system / migration)',
    `grantedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `revokedAt`     DATETIME     DEFAULT NULL COMMENT 'Soft-revoke for audit; non-NULL = inactive',
    -- v1 = full edit for the assigned event. Bitfield / JSON permissions
    -- would be the natural v1.1 extension if we ever want read-only
    -- coordinators (e.g. checked-in volunteers viewing the briefing only).
    `permissions`   VARCHAR(50)  NOT NULL DEFAULT 'full',
    PRIMARY KEY (`coordinatorID`),
    UNIQUE KEY `uq_ec_event_user` (`eventID`, `userID`),
    KEY `idx_ec_user_active` (`userID`, `revokedAt`),
    CONSTRAINT `fk_ec_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ec_user`  FOREIGN KEY (`userID`)  REFERENCES `tblUsers`(`userID`)  ON DELETE CASCADE,
    CONSTRAINT `fk_ec_grantor` FOREIGN KEY (`grantedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 116_multi_day_attendance_grid.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblEventAttendance` (
    `attendanceID` INT      NOT NULL AUTO_INCREMENT,
    `eventID`      INT      NOT NULL,
    `userID`       INT      DEFAULT NULL COMMENT 'NULL for walk-in (anonymous) attendees',
    `walkinName`   VARCHAR(120) DEFAULT NULL COMMENT 'Display name when userID IS NULL',
    `dayDate`      DATE     NOT NULL COMMENT 'Which day of the event this check-in represents',
    `markedByID`   INT      DEFAULT NULL COMMENT 'Coordinator / admin who clicked the cell',
    `markedAt`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `notes`        VARCHAR(255) DEFAULT NULL,
    -- 🧮 Worked out by the database so the rule below can name ONE ROW PER
    --    PERSON, which neither column can do on its own (224). `u:` and `w:`
    --    keep the two kinds apart, so member 12 never collides with a walk-in
    --    called "12".
    --
    --    IT IS NULL ON PURPOSE when the person is not known at all. An erased
    --    member's row keeps its attendance and loses its name
    --    (`fk_attend_user` is ON DELETE SET NULL and `GdprEraser` anonymises
    --    rather than deletes, so the aggregate survives), which leaves several
    --    rows identical in every column. Because this part of the key is NULL
    --    for exactly those rows, and a NULL is never equal to another,
    --    identified people are held to one row each while anonymised rows are
    --    left alone. A rule that collapsed them would delete the counts
    --    erasure exists to preserve. "NULL" is meant exactly: an EMPTY NAME
    --    (`walkinName = ''`) works out to `w:`, which is not NULL, so those
    --    rows DO count as duplicates of each other.
    --
    --    THE WIDTH IS TIED TO `walkinName`: 'w:' plus 120 characters is 122.
    --    Widening `walkinName` means widening this column in the same change,
    --    or a long name is truncated and two people could be made to collide.
    --
    --    VIRTUAL, not STORED: `fk_attend_event` is ON DELETE CASCADE and MySQL
    --    refuses a STORED generated column on such a table (ERROR 1215) —
    --    the same reason migration 222 gave for `siteScope`.
    `attendeeRef`  VARCHAR(140) AS (COALESCE(CONCAT('u:', `userID`), CONCAT('w:', `walkinName`))) VIRTUAL
                   COMMENT 'Worked out by the database: u: and the member number, or w: and the walk-in name. Left empty when the person is not known at all, so anonymised rows are never treated as duplicates of one another.',
    PRIMARY KEY (`attendanceID`),
    -- ⚠ There used to be a `uq_attendance_unique` on
    --   (eventID, userID, walkinName, dayDate). It REFUSED NOTHING and never
    --   could: no row ever fills in both `userID` and `walkinName`, so every
    --   row had an empty part and an empty part makes a unique key stand aside.
    --   Meanwhile the "mark present" page wrote with INSERT IGNORE and a
    --   comment claiming it was "idempotent via unique key", so a second press
    --   of the button added a SECOND ROW instead of being ignored.
    --
    --   NOTHING SHOWN TO A USER WAS WRONG, and an earlier version of this
    --   comment said it was. The grid keys its display by person and day and
    --   lists walk-ins with SELECT DISTINCT, and the two Discipleship joins
    --   feed an INSERT IGNORE whose key has no empty part, so nothing
    --   double-counted. The cost was a table that disagreed with itself, a
    --   duplicated "who marked this" trail, and a figure that WOULD be wrong
    --   as soon as anything counted rows instead of distinct people.
    --   Migration 224 removed that key rather than leaving it, because a key
    --   called "unique" that enforces nothing is what convinced everybody the
    --   duplicates were impossible. Do not reinstate it.
    --
    --   ⚠ A NOTE ON WALK-INS, so nobody "fixes" it later: a walk-in is now
    --   unique BY NAME for an event and day, and `utf8mb4_general_ci` ignores
    --   capitals and trailing spaces, so "Dave" and "dave" are one person
    --   here. Two different people of the same name at one event cannot both
    --   be recorded. That is what the old key was reaching for by naming
    --   `walkinName` at all, and the grid already listed walk-ins with
    --   `SELECT DISTINCT walkinName`, so the second was invisible anyway.
    UNIQUE KEY `uq_attendance_person` (`eventID`, `dayDate`, `attendeeRef`),
    KEY `idx_attendance_event_day` (`eventID`, `dayDate`),
    KEY `idx_attendance_user`      (`userID`),
    CONSTRAINT `fk_attend_event`  FOREIGN KEY (`eventID`)    REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_attend_user`   FOREIGN KEY (`userID`)     REFERENCES `tblUsers`(`userID`)  ON DELETE SET NULL,
    CONSTRAINT `fk_attend_marker` FOREIGN KEY (`markedByID`) REFERENCES `tblUsers`(`userID`)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 117_event_crews.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblEventCrews` (
    `crewID`            INT          NOT NULL AUTO_INCREMENT,
    `eventID`           INT          NOT NULL,
    `name`              VARCHAR(80)  NOT NULL,
    `color`             VARCHAR(20)  NOT NULL DEFAULT '#5e6ad2'
                        COMMENT 'CSS colour for crew chip rendering',
    `gradesAccepted`    VARCHAR(100) DEFAULT NULL
                        COMMENT 'Comma-separated grade list (e.g. "P,K,1,2,3") — purely advisory in v1',
    `sortOrder`         INT          NOT NULL DEFAULT 0,
    `createdAt`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`crewID`),
    KEY `idx_crew_event_sort` (`eventID`, `sortOrder`),
    CONSTRAINT `fk_crew_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 117_event_crews.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblEventCrewMembers` (
    `membershipID`  INT          NOT NULL AUTO_INCREMENT,
    `crewID`        INT          NOT NULL,
    `userID`        INT          DEFAULT NULL
                    COMMENT 'NULL for non-portal-user external participants',
    `externalName`  VARCHAR(120) DEFAULT NULL,
    `role`          ENUM('participant','leader') NOT NULL DEFAULT 'participant',
    `sortOrder`     INT          NOT NULL DEFAULT 0,
    `addedAt`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`membershipID`),
    KEY `idx_crewmember_crew` (`crewID`, `role`, `sortOrder`),
    KEY `idx_crewmember_user` (`userID`),
    CONSTRAINT `fk_crewmember_crew` FOREIGN KEY (`crewID`) REFERENCES `tblEventCrews`(`crewID`) ON DELETE CASCADE,
    CONSTRAINT `fk_crewmember_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 118_event_jobs.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblEventJobs` (
    `jobID`           INT          NOT NULL AUTO_INCREMENT,
    `eventID`         INT          NOT NULL,
    `name`            VARCHAR(120) NOT NULL,
    `description`     TEXT         DEFAULT NULL,
    `capacityNeeded`  INT          NOT NULL DEFAULT 1,
    `sortOrder`       INT          NOT NULL DEFAULT 0,
    `createdAt`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`jobID`),
    KEY `idx_job_event_sort` (`eventID`, `sortOrder`),
    CONSTRAINT `fk_job_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 118_event_jobs.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblEventJobAssignments` (
    `assignmentID`  INT          NOT NULL AUTO_INCREMENT,
    `jobID`         INT          NOT NULL,
    `userID`        INT          DEFAULT NULL COMMENT 'NULL for external volunteers',
    `externalName`  VARCHAR(120) DEFAULT NULL,
    `assignedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`assignmentID`),
    KEY `idx_jobassign_job`  (`jobID`),
    KEY `idx_jobassign_user` (`userID`),
    CONSTRAINT `fk_jobassign_job`  FOREIGN KEY (`jobID`)  REFERENCES `tblEventJobs`(`jobID`)   ON DELETE CASCADE,
    CONSTRAINT `fk_jobassign_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 119_event_broadcast.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblEventBroadcasts` (
    `broadcastID`   INT          NOT NULL AUTO_INCREMENT,
    `eventID`       INT          NOT NULL,
    `sentByID`      INT          DEFAULT NULL,
    `segment`       VARCHAR(60)  NOT NULL COMMENT 'all-rsvps / all-volunteers / crew:<id> / job:<id>',
    `subject`       VARCHAR(255) NOT NULL,
    `body`          MEDIUMTEXT   NOT NULL,
    `recipientCount` INT         NOT NULL DEFAULT 0,
    `sentAt`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `sentAtUtc`     DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): when the broadcast was recorded, which is BEFORE its first message goes. A second press of Send within ten minutes is recognised by it. Empty for rows from before migration 216. (sentAt beside it is the database server''s own clock, not UTC.)',
    PRIMARY KEY (`broadcastID`),
    KEY `idx_broadcast_event` (`eventID`, `sentAt`),
    CONSTRAINT `fk_broadcast_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_broadcast_user`  FOREIGN KEY (`sentByID`) REFERENCES `tblUsers`(`userID`)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 120_event_multiple_orgs.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblEventOrgs` (
    `eventOrgID`  INT          NOT NULL AUTO_INCREMENT,
    `eventID`     INT          NOT NULL,
    `orgName`     VARCHAR(255) NOT NULL,
    `orgUrl`      VARCHAR(500) DEFAULT NULL,
    `isPrimary`   TINYINT(1)   NOT NULL DEFAULT 1
                  COMMENT '1 = primary co-organiser (shown prominently); 0 = partner',
    `sortOrder`   INT          NOT NULL DEFAULT 0,
    `addedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`eventOrgID`),
    KEY `idx_eorg_event_primary` (`eventID`, `isPrimary`, `sortOrder`),
    CONSTRAINT `fk_eorg_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 121_event_rsvp_tokens.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblEventRSVPInvites` (
    `inviteID`     INT          NOT NULL AUTO_INCREMENT,
    `eventID`      INT          NOT NULL,
    `email`        VARCHAR(255) NOT NULL,
    `displayName`  VARCHAR(120) DEFAULT NULL,
    `token`        VARCHAR(64)  NOT NULL,
    `createdByID`  INT          DEFAULT NULL,
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `expiresAt`    DATETIME     NOT NULL,
    `usedAt`       DATETIME     DEFAULT NULL,
    `response`     ENUM('going','maybe','declined') DEFAULT NULL,
    PRIMARY KEY (`inviteID`),
    UNIQUE KEY `uq_invite_token` (`token`),
    UNIQUE KEY `uq_invite_event_email` (`eventID`, `email`),
    KEY `idx_invite_event` (`eventID`),
    CONSTRAINT `fk_rsvpinvite_event`   FOREIGN KEY (`eventID`)     REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_rsvpinvite_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 122_event_reminders.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblEventReminderLog` (
    `reminderID`      INT NOT NULL AUTO_INCREMENT,
    `eventID`         INT NOT NULL,
    `reminderType`    ENUM('24h','1h','day') NOT NULL,
    `recipientCount`  INT NOT NULL DEFAULT 0,
    `sentAt`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`reminderID`),
    UNIQUE KEY `uq_reminder` (`eventID`, `reminderType`),
    KEY `idx_reminder_sent` (`sentAt`),
    CONSTRAINT `fk_reminder_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 124_event_registrations.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblEventRegistrations` (
    `registrationID`         INT          NOT NULL AUTO_INCREMENT,
    `eventID`                INT          NOT NULL,
    -- Participant
    `fullName`               VARCHAR(120) NOT NULL,
    `dateOfBirth`            DATE         DEFAULT NULL,
    `grade`                  VARCHAR(10)  DEFAULT NULL COMMENT 'P / K / 1 / 2 / ... / 12 / Y13',
    `gender`                 ENUM('male','female','other','prefer-not') DEFAULT NULL,
    `shirtSize`              ENUM('YS','YM','YL','XS','S','M','L','XL','XXL') DEFAULT NULL,
    -- Health / safety
    `allergies`              VARCHAR(500) DEFAULT NULL,
    `medicalNotes`           VARCHAR(1000) DEFAULT NULL,
    -- Parent / guardian (where applicable)
    `parentName`             VARCHAR(120) DEFAULT NULL,
    `parentPhone`            VARCHAR(40)  DEFAULT NULL,
    `parentEmail`            VARCHAR(255) DEFAULT NULL,
    -- Consent + emergency
    `photoConsent`           TINYINT(1)   NOT NULL DEFAULT 0,
    `emergencyContactName`   VARCHAR(120) DEFAULT NULL,
    `emergencyContactPhone`  VARCHAR(40)  DEFAULT NULL,
    -- Lifecycle
    `status`                 ENUM('pending','approved','rejected','waitlisted') NOT NULL DEFAULT 'pending',
    `notes`                  VARCHAR(500) DEFAULT NULL COMMENT 'Internal moderation notes',
    `source`                 VARCHAR(40)  NOT NULL DEFAULT 'public-form',

    -- 🔗 The account of whoever submitted this, when they were signed in
    -- (#479 — added by migration 191).
    --
    -- Before this existed, the table held no link to anybody's account at all.
    -- That mattered because of how a "delete everything you hold about me"
    -- request works: the portal looks for rows belonging to that person's
    -- account. A table with no such link cannot be searched that way. So this —
    -- by some distance the most sensitive table in the portal, holding a
    -- child's name, date of birth, allergies and medical notes beside a
    -- parent's telephone number and email — was the one table an erasure
    -- request could never reach.
    --
    -- Deliberately allowed to be empty, and that is not an oversight. Anybody
    -- may register a child without an account; a parent must not have to create
    -- one to bring their child to a holiday club. Those registrations are
    -- covered by the time limit instead — see registrationRetentionDays on
    -- tblEvents, and the clear-out on the Retention page.
    `submittedByUserID`      INT          DEFAULT NULL COMMENT 'The account of whoever submitted this, when they were signed in. Empty is normal and allowed: anybody may register a child without an account.',

    -- 👤 WHO THE REGISTRATION IS FOR, which is not the same question as who
    -- typed it in (#492 part 3 — added by migration 246).
    --
    -- `submittedByUserID` above records whoever was signed in when the form was
    -- sent. Nothing tested their relationship to the person being registered,
    -- and a volunteer may well enter one at a desk, over the telephone or from
    -- a paper form. Because an erasure DELETES a registration found through the
    -- submitter — rightly, because it holds a child's name, date of birth,
    -- allergies and medical notes — erasing that volunteer took the child's
    -- registration with them, and that child's family had asked for nothing.
    --
    -- So the two facts are now recorded separately: this column says whose
    -- record it is. An erasure deletes a registration found through THIS
    -- column and merely detaches the submitter from one found through the
    -- other. The shape is `tblCareCase.personUserID`'s (#709): the subject of
    -- a record and the people who worked on it are different columns.
    --
    -- Empty is normal and allowed, for two different reasons. Anybody may
    -- register somebody without an account at all; and where a signed-in
    -- person says the registration is for somebody else, there is no account
    -- to put here, because the person being registered is named by `fullName`
    -- and may well have no account either. An empty value is the safe
    -- direction: the row stays, and the time limit
    -- (`registrationRetentionDays` on `tblEvents`) reaches it in the ordinary
    -- way.
    --
    -- No foreign key, deliberately, matching `submittedByUserID` above. Adding
    -- one would make migration 246 refuse on any database where
    -- `submittedByUserID` already holds the number of an account that has
    -- since been deleted — which it can, because that column has no foreign
    -- key either, and the migration copies it into this one.
    `registeredForUserID`    INT          DEFAULT NULL COMMENT 'The account of the person this registration is FOR, where they have one and it is known. Not the same as submittedByUserID: a volunteer may enter a registration for somebody else. Empty is normal and allowed (#492 part 3).',
    `createdAt`              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `reviewedByID`           INT          DEFAULT NULL,
    `reviewedAt`             DATETIME     DEFAULT NULL,
    PRIMARY KEY (`registrationID`),
    KEY `idx_reg_event_status` (`eventID`, `status`, `createdAt`),
    KEY `idx_reg_parent_email` (`parentEmail`),
  -- So an erasure request can find one person's registrations quickly rather
  -- than reading every row in the table (#479 — added by migration 191).
  KEY `idx_registration_submitted_by` (`submittedByUserID`),
  -- And the same for the person the registration is FOR, which is the column
  -- an erasure deletes on (#492 part 3 — added by migration 246).
  KEY `idx_registration_registered_for` (`registeredForUserID`),
    CONSTRAINT `fk_reg_event`    FOREIGN KEY (`eventID`)     REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_reg_reviewer` FOREIGN KEY (`reviewedByID`) REFERENCES `tblUsers`(`userID`)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 125_dbs_safeguarding.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblDbsChecks` (
    `dbsCheckID`     INT          NOT NULL AUTO_INCREMENT,
    `userID`         INT          NOT NULL,
    `dbsType`        ENUM('basic','standard','enhanced','enhanced-barred') NOT NULL,
    `referenceNumber` VARCHAR(60) DEFAULT NULL COMMENT 'DBS certificate reference',
    `issuedDate`     DATE         NOT NULL,
    `expiresAt`      DATE         NOT NULL COMMENT 'Most orgs renew every 3 years',
    `status`         ENUM('valid','expired','revoked') NOT NULL DEFAULT 'valid',
    `recordedByID`   INT          DEFAULT NULL,
    `recordedByName` VARCHAR(255) DEFAULT NULL COMMENT 'The name of whoever recorded the check, written when it is recorded. KEPT when that person is erased, by decision D-016 of the owner (#703, migration 272)',
    `recordedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `notes`          VARCHAR(500) DEFAULT NULL,
    PRIMARY KEY (`dbsCheckID`),
    KEY `idx_dbs_user_status`   (`userID`, `status`, `expiresAt`),
    KEY `idx_dbs_expiring_soon` (`expiresAt`, `status`),
    CONSTRAINT `fk_dbs_user`     FOREIGN KEY (`userID`)       REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_dbs_recorder` FOREIGN KEY (`recordedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 128_event_occurrence_overrides.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblEventOccurrenceOverrides` (
    `overrideID`        INT          NOT NULL AUTO_INCREMENT,
    `eventID`           INT          NOT NULL,
    `occurrenceDate`    DATE         NOT NULL COMMENT 'Original scheduled date being overridden',
    `isCancelled`       TINYINT(1)   NOT NULL DEFAULT 0,
    `overrideName`      VARCHAR(255) DEFAULT NULL COMMENT 'NULL = inherit series name',
    `overrideStartTime` TIME         DEFAULT NULL COMMENT 'NULL = inherit series time',
    `overrideEndTime`   TIME         DEFAULT NULL,
    `overrideLocation`  VARCHAR(255) DEFAULT NULL,
    -- 📍 from 180_location_geocoding.sql (#456) — hand-entered only, NULL = inherit parent event
    `overrideGeoLat`    DECIMAL(10,7) DEFAULT NULL COMMENT 'NULL = inherit parent event coords',
    `overrideGeoLng`    DECIMAL(10,7) DEFAULT NULL COMMENT 'NULL = inherit parent event coords',
    `overrideW3W`       VARCHAR(100)  DEFAULT NULL COMMENT 'what3words override — NULL = inherit',
    `notes`             VARCHAR(1000) DEFAULT NULL,
    `createdByID`       INT          DEFAULT NULL,
    `createdAt`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`overrideID`),
    UNIQUE KEY `uq_override_event_date` (`eventID`, `occurrenceDate`),
    CONSTRAINT `fk_override_event`   FOREIGN KEY (`eventID`)     REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_override_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 129_external_calendar_feeds.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblExternalFeeds` (
    `feedID`          INT          NOT NULL AUTO_INCREMENT,
    `siteID`          INT          NOT NULL,
    `name`            VARCHAR(120) NOT NULL,
    `url`             VARCHAR(2000) NOT NULL,
    `fetchEveryMins`  INT          NOT NULL DEFAULT 360 COMMENT 'How often to refetch (default 6h)',
    -- Placed here, and not further down with the rest of the #514 block, so
    -- that a fresh install ends with the columns in the SAME ORDER a database
    -- upgraded through migration 205 does (that migration adds it `AFTER
    -- fetchEveryMins`). Order does not change behaviour, but two paths that
    -- produce two different orders make every later comparison of the two
    -- harder than it needs to be.
    `timezone`            VARCHAR(64)  DEFAULT NULL COMMENT 'Zone for times with no zone; empty = the organisation''s',
    `categoryID`      INT          DEFAULT NULL COMMENT 'Auto-assign imported events to this category',
    -- 👁️ The calendar's own setting (#514 — added by migration 204). The
    -- default is the narrow one on purpose; the "add a calendar" form
    -- writes 'public' until the calendar pages let an administrator choose.
    `audienceLevel`   ENUM('public','members','groups') NOT NULL DEFAULT 'members' COMMENT 'The calendar''s own setting (D7).',
    `websiteOptIn`    TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'D4: also show on the public website; only meaningful at public.',
    -- 🔑 "Don't show via API" (#514 part P7, migration 206; owner decision of
    -- 24 September 2026). Unticked by default: API keys then receive exactly
    -- what a signed-out visitor sees. Ticked, API keys receive none of this
    -- calendar's events. It can only narrow, so any one source ticking it wins.
    `apiOptOut`       TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = API keys never receive this calendar''s events ("don''t show via API"). 0 (the default, owner 24 September 2026) = keys receive exactly what a signed-out visitor sees. Any source opting out wins.',
    -- ⏰ When to refresh, who is refreshing, and what happened last time
    -- (#514 — added by migration 205). Every DATETIME in this block is a UTC
    -- MOMENT compared with UTC_TIMESTAMP(), never an event time, so the
    -- portal's wall-clock rule for event times does not apply to any of them.
    -- `refreshLeaseUntil` has an END rather than being a plain "busy" flag
    -- because a flag set by a request that is then killed stays set for ever
    -- and the calendar never refreshes again; an end means the worst case is
    -- a ten-minute wait. `lastFetchMessage` NEVER contains the address: some
    -- of these addresses are secret links that let anybody holding one read
    -- the whole diary, and a message is shown on a page and copied into
    -- support e-mails. (`timezone` belongs to this block too; it is written
    -- higher up, beside `fetchEveryMins`, to keep the column order the same
    -- as an upgraded database's.)
    `isActive`        TINYINT(1)   NOT NULL DEFAULT 1,
    `lastFetchedAt`   DATETIME     DEFAULT NULL,
    `nextFetchAt`         DATETIME     DEFAULT NULL COMMENT 'UTC moment the next scheduled refresh is due',
    `refreshLeaseUntil`   DATETIME     DEFAULT NULL COMMENT 'UTC; a refresh in progress owns the calendar until then',
    `consecutiveFailures` INT          NOT NULL DEFAULT 0 COMMENT 'Refreshes that have failed in a row; each one doubles the wait before the next try',
    `lastFetchOk`         TINYINT(1)   DEFAULT NULL COMMENT '1 = the last refresh worked, 0 = it did not, empty = never tried',
    `lastFetchStatus` VARCHAR(255) DEFAULT NULL,
    `lastFetchMessage`    VARCHAR(500) DEFAULT NULL COMMENT 'Plain English, never the address',
    `lastContentHash`     CHAR(64)     DEFAULT NULL COMMENT 'SHA-256 of the file downloaded last time',
    `lastCompleteAt`      DATETIME     DEFAULT NULL COMMENT 'UTC moment of the last download that was read and written away without failing; a capped download counts, because this only bounds how long the "nothing has changed" shortcut is trusted',
    `lastRunCapped`       TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = the last download held more dates than the portal takes from one calendar',
    `lastImportCount` INT          NOT NULL DEFAULT 0,
    `createdByID`     INT          DEFAULT NULL,
    `updatedByID`         INT          DEFAULT NULL COMMENT 'Who last changed this calendar''s settings; emptied, never cascaded, if that account is removed',
    `createdAt`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`           DATETIME     DEFAULT NULL COMMENT 'When the settings were last changed',
    -- 🎉 Public holidays (migration 513, D-288, D-290): a holiday source is one more
    -- row of this table, so the importer keeps doing the writing and removing.
    -- Placed last so a fresh install has the same column order an upgraded
    -- database has.
    `holidaySource`       ENUM('uk-official','official-address','data-service','general-list') DEFAULT NULL COMMENT 'NULL = an ordinary calendar; otherwise this row is the organisation''s public-holiday source (D-288)',
    `holidayCountry`      CHAR(2)      DEFAULT NULL COMMENT 'Public holidays: the country chosen (two capital letters)',
    `holidayRegion`       VARCHAR(40)  DEFAULT NULL COMMENT 'Public holidays: the nation or region chosen, or empty',
    `holidayMapping`      TEXT         DEFAULT NULL COMMENT 'Public holidays, described data service only: where in its answer the date and the name are (JSON)',
    `holidayImportedFor`  CHAR(64)     DEFAULT NULL COMMENT 'Public holidays: fingerprint of source, place and address at the last complete import',
    `holidaySlot`         TINYINT GENERATED ALWAYS AS (IF(`holidaySource` IS NULL, NULL, 1)) VIRTUAL COMMENT 'Worked out: 1 for a holiday source, empty otherwise; with siteID it keeps ONE holiday source per organisation',
    `litcalNation`        VARCHAR(2)   DEFAULT NULL COMMENT 'NULL = not a liturgical calendar; otherwise the national calendar chosen (D-299)',
    `litcalLocale`        VARCHAR(10)  DEFAULT NULL COMMENT 'Liturgical calendar: fr_CA, or empty for the calendar''s own language',
    `litcalDetail`        ENUM('main','feasts') DEFAULT NULL COMMENT 'Liturgical calendar: main days only, or feasts and memorials too',
    `litcalImportedFor`   CHAR(64)     DEFAULT NULL COMMENT 'Liturgical calendar: fingerprint of the choice the last import was made for',
    `litcalSlot`          TINYINT GENERATED ALWAYS AS (IF(`litcalNation` IS NULL, NULL, 1)) VIRTUAL COMMENT 'Worked out: 1 for a liturgical calendar, empty otherwise; with siteID it keeps ONE per organisation',
    PRIMARY KEY (`feedID`),
    KEY `idx_feed_site_active` (`siteID`, `isActive`),
    KEY `idx_feed_due` (`isActive`, `nextFetchAt`),
    UNIQUE KEY `uq_feed_holiday_slot` (`siteID`, `holidaySlot`),
    UNIQUE KEY `uq_feed_litcal_slot` (`siteID`, `litcalSlot`),
    CONSTRAINT `fk_feed_site`    FOREIGN KEY (`siteID`)     REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_feed_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_feed_updater` FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 204_external_calendar_visibility.sql (#514) ─────────────────────────
-- Who may see a "groups"-level outside calendar (and, in a later part of
-- #514, a single-date choice or a rule). feedID is ALWAYS the calendar the
-- list belongs to, so deleting the calendar removes every list it owns.
-- userID is set on "person" rows only, for the account foreign key and for
-- erasure. COLLATE utf8mb4_general_ci is written out on purpose and must
-- stay: on a database created through a hosting panel (default
-- utf8mb4_0900_ai_ci) a table without it would make the visibility rule
-- fail with "ERROR 1267 Illegal mix of collations" where ownerType meets
-- tblEvents.importAudienceType. Migration 204's header explains in full.
CREATE TABLE IF NOT EXISTS `tblExternalAudienceMembers` (
    `audienceMemberID` INT NOT NULL AUTO_INCREMENT,
    `siteID`      INT NOT NULL COMMENT 'The organisation the list belongs to.',
    `feedID`      INT NOT NULL COMMENT 'Always the calendar the list belongs to, so deleting the calendar removes every list.',
    `ownerType`   ENUM('feed','choice','rule') NOT NULL COMMENT 'What owns this list: the calendar itself, a single-date or series choice, or a rule.',
    `ownerID`     INT NOT NULL COMMENT 'feedID, choiceID or ruleID matching ownerType. No foreign key: it points at one of three tables.',
    `kind`        ENUM('person','small_group','leadership_role','role','user_group','department') NOT NULL COMMENT 'What refID names.',
    `refID`       INT NOT NULL COMMENT 'Group, role or department number; for person the user number again.',
    `userID`      INT DEFAULT NULL COMMENT 'person rows only; foreign key for erasure',
    `createdByID` INT DEFAULT NULL COMMENT 'Who added this entry; emptied, never cascaded, if that account is removed.',
    `createdAt`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`audienceMemberID`),
    KEY `idx_extaud_kind_ref` (`kind`, `refID`),
    UNIQUE KEY `uq_extaud_owner_member` (`ownerType`,`ownerID`,`kind`,`refID`),
    KEY `idx_extaud_feed` (`feedID`),
    KEY `idx_extaud_user` (`userID`),
    CONSTRAINT `fk_extaud_feed`    FOREIGN KEY (`feedID`)      REFERENCES `tblExternalFeeds`(`feedID`) ON DELETE CASCADE,
    CONSTRAINT `fk_extaud_user`    FOREIGN KEY (`userID`)      REFERENCES `tblUsers`(`userID`)         ON DELETE CASCADE,
    CONSTRAINT `fk_extaud_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`)         ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Who may see a groups-level outside calendar, single-date choice or rule (#514). Membership is tested live in the visibility rule.';

-- ── from 205_external_calendar_importer.sql (#514, part P6) ──────────────────
-- The importer's own three tables. COLLATE utf8mb4_general_ci is written out
-- on each of them on purpose and must stay: on a database created through a
-- hosting panel (default utf8mb4_0900_ai_ci) a table without it would make a
-- query that compares one of its text columns with a tblEvents column fail
-- outright with "ERROR 1267 Illegal mix of collations". Migration 204's
-- header explains that in full; migration 205 repeats the warning.

-- 🏷️ The category words an outside calendar puts on an event. Stored in
-- lower case because the portal matches them without regard to capital
-- letters, and storing one spelling means the match cannot depend on how the
-- calendar happened to write it. Replaced wholesale on every refresh.
CREATE TABLE IF NOT EXISTS `tblExternalEventTags` (
    `tagID`   INT NOT NULL AUTO_INCREMENT,
    `eventID` INT NOT NULL COMMENT 'The copied-in event this word was on.',
    `tag`     VARCHAR(100) NOT NULL COMMENT 'One category word from the outside calendar, in lower case.',
    PRIMARY KEY (`tagID`),
    UNIQUE KEY `uq_exttag_event_tag` (`eventID`,`tag`),
    CONSTRAINT `fk_exttag_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Category words an outside calendar puts on an event (#514). Replaced wholesale on every refresh.';

-- 🗺️ The map from one of those words to one of the portal's own event
-- categories. An empty categoryID means "known about, and deliberately
-- mapped to nothing", which an administrator page needs to be able to tell
-- apart from "never seen".
CREATE TABLE IF NOT EXISTS `tblExternalCategoryMap` (
    `mapID`             INT NOT NULL AUTO_INCREMENT,
    `siteID`            INT NOT NULL COMMENT 'The organisation the map belongs to.',
    `feedID`            INT NOT NULL COMMENT 'The calendar the map belongs to.',
    `externalCategory`  VARCHAR(100) NOT NULL COMMENT 'The word as it comes from the outside calendar.',
    `categoryID`        INT DEFAULT NULL COMMENT 'The portal category it maps to; empty = deliberately unmapped.',
    PRIMARY KEY (`mapID`),
    UNIQUE KEY `uq_extcatmap_feed_word` (`feedID`,`externalCategory`),
    KEY `idx_extcatmap_site` (`siteID`),
    KEY `idx_extcatmap_category` (`categoryID`),
    CONSTRAINT `fk_extcatmap_feed`     FOREIGN KEY (`feedID`)     REFERENCES `tblExternalFeeds`(`feedID`)     ON DELETE CASCADE,
    CONSTRAINT `fk_extcatmap_category` FOREIGN KEY (`categoryID`) REFERENCES `tblEventCategories`(`categoryID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Maps an outside calendar''s own category words to the portal''s event categories (#514).';

-- 📜 One row per refresh attempt, kept for the newest fifty of each
-- calendar. This is how an administrator finds out that a calendar has
-- quietly been failing for a fortnight; before it, the only record was a
-- single "last status" line that the next attempt overwrote. startedAt and
-- finishedAt are UTC moments, not event times. message is plain English and
-- never contains the address.
CREATE TABLE IF NOT EXISTS `tblExternalFeedRuns` (
    `runID`            INT NOT NULL AUTO_INCREMENT,
    `feedID`           INT NOT NULL,
    `siteID`           INT NOT NULL COMMENT 'Copied from the calendar so a run can be found without a join.',
    `startedAt`        DATETIME NOT NULL COMMENT 'UTC moment the attempt began.',
    `finishedAt`       DATETIME NULL COMMENT 'UTC moment the attempt ended; empty if it never did.',
    `outcome`          ENUM('ok','unchanged','failed','partial') NOT NULL,
    `httpStatus`       INT NULL COMMENT 'What the other server answered, when it answered at all.',
    `message`          VARCHAR(500) NULL COMMENT 'Plain English, never the address.',
    `bytes`            INT NOT NULL DEFAULT 0,
    `eventsSeen`       INT NOT NULL DEFAULT 0,
    `rowsAdded`        INT NOT NULL DEFAULT 0,
    `rowsUpdated`      INT NOT NULL DEFAULT 0,
    `rowsRemoved`      INT NOT NULL DEFAULT 0,
    `rowsSkipped`      INT NOT NULL DEFAULT 0,
    `awaitingApproval` INT NOT NULL DEFAULT 0 COMMENT 'Events left waiting for an administrator to agree to them (part P7).',
    `triggeredBy`      ENUM('schedule','manual') NOT NULL,
    `triggeredByID`    INT NULL COMMENT 'Who pressed Refresh; empty for the scheduled job.',
    PRIMARY KEY (`runID`),
    KEY `idx_extrun_feed_started` (`feedID`,`startedAt`),
    CONSTRAINT `fk_extrun_feed` FOREIGN KEY (`feedID`)        REFERENCES `tblExternalFeeds`(`feedID`) ON DELETE CASCADE,
    CONSTRAINT `fk_extrun_user` FOREIGN KEY (`triggeredByID`) REFERENCES `tblUsers`(`userID`)         ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='One row per refresh attempt of an outside calendar (#514). Only the newest fifty of each calendar are kept.';

-- ── from 206_external_calendar_choices_rules_approvals.sql (#514, part P7) ──
-- The choices, rules and approval rows for events copied in from an outside
-- calendar. Written out here word for word as in migration 206, so a fresh
-- install and an upgraded database end with the same four tables. Read that
-- migration's header before changing anything here, in particular:
--   * COLLATE utf8mb4_general_ci is written out on every table on purpose
--     (load-bearing: a hosting panel's database defaults to a different
--     collation, and the visibility rule then fails with ERROR 1267);
--   * every moment column is UTC and has NO CURRENT_TIMESTAMP default,
--     because nothing sets the session's time zone, so CURRENT_TIMESTAMP
--     would be the server's local time, and "the newest decision wins"
--     compares these columns;
--   * `snapStart` and `snapEnd` are times on a clock in `snapTimezone`, not
--     UTC moments;
--   * `requestedAudienceSummary` holds counts, never names, so "delete my
--     data" is never defeated by a name hidden inside a label.
-- tblEvents is created far above this point, so the approval table's foreign
-- key to it can sit inline (unlike the venue keys tblEvents itself could not
-- carry).

CREATE TABLE IF NOT EXISTS `tblExternalEventChoices` (
    `choiceID`              INT NOT NULL AUTO_INCREMENT COMMENT 'The choice''s own number.',
    `siteID`                INT NOT NULL COMMENT 'The organisation; always the calendar''s own (checked when saved and when read).',
    `feedID`                INT NOT NULL COMMENT 'The calendar the event comes from.',
    `scope`                 ENUM('date','series') NOT NULL COMMENT 'date = this one date; series = every date of the repeating event.',
    `externalUidHash`       BINARY(32) NOT NULL COMMENT 'The event''s identity (SHA-256 of its UID), never an eventID: a choice must survive the row being removed and brought back.',
    `externalRecurrenceKey` VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'Which date, for scope=date. Always empty for scope=series; a series row with a key is ignored.',
    `audienceLevel`         ENUM('public','members','groups','hidden') NOT NULL COMMENT 'Who may see it while the choice applies.',
    `detailLevel`           ENUM('basic','full') NOT NULL DEFAULT 'basic' COMMENT 'basic = title, date and time only, for people outside the calendar''s own audience.',
    `websiteOptIn`          TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = also on the public website feeds; only meaningful at public.',
    `apiOptOut`             TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = API keys never receive the dates this choice covers, whatever the calendar says. It can only narrow: a 0 here never overrides a 1 on the calendar or a rule.',
    `fromDate`              DATE NULL COMMENT 'First day it applies, on the organisation''s clock. A calendar date, not a moment; empty = no start.',
    `toDate`                DATE NULL COMMENT 'Last day it applies, inclusive, on the organisation''s clock; empty = no end.',
    `overridesPrivateMark`  TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = an administrator ticked the warning and chose to show an event the outside calendar marked private.',
    `note`                  VARCHAR(255) NULL COMMENT 'The administrator''s own note. Free text: may name somebody; see the personal-data catalogue.',
    `createdByID`           INT NULL COMMENT 'Who made the choice; emptied, never cascaded, if that account is removed.',
    `createdAt`             DATETIME NOT NULL COMMENT 'UTC moment; always written by the writer (UTC_TIMESTAMP()). No default on purpose: see the header.',
    `updatedByID`           INT NULL COMMENT 'Who last changed it; emptied, never cascaded, if that account is removed.',
    `updatedAt`             DATETIME NULL COMMENT 'UTC moment of the last change.',
    PRIMARY KEY (`choiceID`),
    UNIQUE KEY `uq_extchoice_identity` (`feedID`,`scope`,`externalUidHash`,`externalRecurrenceKey`),
    KEY `idx_extchoice_site` (`siteID`),
    CONSTRAINT `fk_extchoice_feed`    FOREIGN KEY (`feedID`)      REFERENCES `tblExternalFeeds`(`feedID`) ON DELETE CASCADE,
    CONSTRAINT `fk_extchoice_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`)         ON DELETE SET NULL,
    CONSTRAINT `fk_extchoice_updater` FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers`(`userID`)         ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='An administrator''s choice of who sees one date, or every date, of an event copied in from an outside calendar (#514).';

CREATE TABLE IF NOT EXISTS `tblExternalFeedRules` (
    `ruleID`        INT NOT NULL AUTO_INCREMENT COMMENT 'The rule''s own number.',
    `siteID`        INT NOT NULL COMMENT 'The organisation; always the calendar''s own (checked when saved and when read).',
    `feedID`        INT NOT NULL COMMENT 'The calendar whose events the rule looks at.',
    `name`          VARCHAR(120) NOT NULL COMMENT 'The administrator''s own label.',
    `isActive`      TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0 = switched off: the rule does nothing at all, the API box included.',
    `audienceLevel` ENUM('public','members','groups','hidden') NOT NULL COMMENT 'Who may see a matching event. Several matching rules combine to the narrowest.',
    `detailLevel`   ENUM('basic','full') NOT NULL DEFAULT 'basic' COMMENT 'basic = title, date and time only; basic wins if any matching rule says so.',
    `websiteOptIn`  TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = also on the public website feeds. Counts only if EVERY matching rule ticks it.',
    `apiOptOut`     TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = API keys never receive the events this rule matches, whatever the calendar says. It can only narrow: a 0 here never overrides a 1 on the calendar, a choice or another rule.',
    `fromDate`      DATE NULL COMMENT 'First day it applies, on the organisation''s clock. A calendar date, not a moment; empty = no start.',
    `toDate`        DATE NULL COMMENT 'Last day it applies, inclusive, on the organisation''s clock; empty = no end.',
    `createdByID`   INT NULL COMMENT 'Who made the rule; emptied, never cascaded, if that account is removed.',
    `createdAt`     DATETIME NOT NULL COMMENT 'UTC moment; always written by the writer (UTC_TIMESTAMP()). No default on purpose: see the header.',
    `updatedByID`   INT NULL COMMENT 'Who last changed it; emptied, never cascaded, if that account is removed.',
    `updatedAt`     DATETIME NULL COMMENT 'UTC moment of the last change.',
    PRIMARY KEY (`ruleID`),
    KEY `idx_extrule_feed_active` (`feedID`,`isActive`),
    KEY `idx_extrule_site` (`siteID`),
    CONSTRAINT `fk_extrule_feed`    FOREIGN KEY (`feedID`)      REFERENCES `tblExternalFeeds`(`feedID`) ON DELETE CASCADE,
    CONSTRAINT `fk_extrule_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`)         ON DELETE SET NULL,
    CONSTRAINT `fk_extrule_updater` FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers`(`userID`)         ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='An administrator''s rule: who sees every event of one outside calendar that matches a description (#514).';

CREATE TABLE IF NOT EXISTS `tblExternalRuleConditions` (
    `conditionID` INT NOT NULL AUTO_INCREMENT COMMENT 'The condition''s own number.',
    `ruleID`      INT NOT NULL COMMENT 'The rule this condition belongs to.',
    `isException` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = an event matching this is left OUT of the rule.',
    `matchField`  ENUM('category','title','location') NOT NULL COMMENT 'category = one of the event''s own category words; location = locationName.',
    `matchType`   ENUM('equals','contains','word') NOT NULL COMMENT 'Category conditions always compare whole words (equals), whatever this says.',
    `matchValue`  VARCHAR(255) NOT NULL COMMENT 'Compared after lower-casing, removing invisible formatting characters and squeezing spaces.',
    PRIMARY KEY (`conditionID`),
    KEY `idx_extcond_rule` (`ruleID`),
    CONSTRAINT `fk_extcond_rule` FOREIGN KEY (`ruleID`) REFERENCES `tblExternalFeedRules`(`ruleID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='The conditions an outside-calendar rule tests (#514). Owned by the rule, deleted with it.';

CREATE TABLE IF NOT EXISTS `tblExternalEventApprovals` (
    `approvalID`   INT NOT NULL AUTO_INCREMENT COMMENT 'The approval row''s own number.',
    `siteID`       INT NOT NULL COMMENT 'The organisation; always the calendar''s own.',
    `feedID`       INT NOT NULL COMMENT 'The calendar the event comes from.',
    `eventID`      INT NOT NULL COMMENT 'The date waiting for, or having had, a decision.',
    `origin`       ENUM('rule','choice') NOT NULL COMMENT 'What asked for the widening.',
    `originID`     INT NOT NULL COMMENT 'ruleID or choiceID. No foreign key: it points at one of two tables, and the row is kept as history after the rule or choice is deleted.',
    `requestHash`  CHAR(64) NOT NULL COMMENT 'Fingerprint of WHAT was asked for (origin, level, detail, website box, list). A change makes a new request.',
    `contentHash`  CHAR(64) NOT NULL COMMENT 'Fingerprint of what viewers would SEE, dates and times left out on purpose (D14).',
    `status`       ENUM('pending','approved','declined','superseded','withdrawn') NOT NULL COMMENT 'pending = waiting; superseded = replaced by a newer request or content; withdrawn = nothing asks for it any more.',
    `reason`       ENUM('new_match','content_changed','address_changed','choice','series_match') NOT NULL COMMENT 'Why the row exists. series_match = it followed a decision on another date of the same repeating event with the same request and content.',
    `requestedLevel`   ENUM('public','members','groups','hidden') NOT NULL COMMENT 'The level asked for.',
    `requestedDetail`  ENUM('basic','full') NOT NULL COMMENT 'The detail asked for.',
    `requestedWebsite` TINYINT(1) NOT NULL COMMENT '1 = the website box was asked for too.',
    `requestedAudienceSummary` VARCHAR(255) NOT NULL COMMENT 'Counts only, never names (see the table note).',
    `snapTitle`    VARCHAR(255) NOT NULL COMMENT 'The event''s title when the request was last looked at.',
    `snapStart`    DATETIME NOT NULL COMMENT 'Wall-clock time copied from startDateTime, in snapTimezone. NOT a UTC moment.',
    `snapEnd`      DATETIME NULL COMMENT 'Wall-clock time copied from endDateTime, in snapTimezone. NOT a UTC moment.',
    `snapTimezone` VARCHAR(64) NOT NULL COMMENT 'The zone snapStart and snapEnd are written in (the event''s timezone).',
    `snapIsAllDay` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = a whole-day event.',
    `snapCategoryID`  INT NULL COMMENT 'The portal category the event had.',
    `snapDescription` TEXT NULL COMMENT 'Filled only when requestedDetail = full.',
    `snapLocation` VARCHAR(255) NULL COMMENT 'Filled only when requestedDetail = full.',
    `snapUrl`      VARCHAR(500) NULL COMMENT 'Filled only when requestedDetail = full.',
    `decidedByID`  INT NULL COMMENT 'Who approved or declined; emptied, never cascaded, if that account is removed.',
    `decidedAt`    DATETIME NULL COMMENT 'UTC moment; the newest decision on a repeating event is the one later dates follow.',
    `decisionNote` VARCHAR(500) NULL COMMENT 'The decider''s own note, or the portal''s explanation (for example which date this followed).',
    `createdAt`    DATETIME NOT NULL COMMENT 'UTC moment; always written by the writer. No default on purpose: see the header.',
    `updatedAt`    DATETIME NULL COMMENT 'UTC moment of the last change.',
    PRIMARY KEY (`approvalID`),
    KEY `idx_extappr_site_status` (`siteID`,`status`),
    KEY `idx_extappr_event_status` (`eventID`,`status`),
    KEY `idx_extappr_feed_status` (`feedID`,`status`),
    KEY `idx_extappr_request` (`feedID`,`requestHash`,`contentHash`,`status`),
    CONSTRAINT `fk_extappr_feed`    FOREIGN KEY (`feedID`)      REFERENCES `tblExternalFeeds`(`feedID`) ON DELETE CASCADE,
    CONSTRAINT `fk_extappr_event`   FOREIGN KEY (`eventID`)     REFERENCES `tblEvents`(`eventID`)       ON DELETE CASCADE,
    CONSTRAINT `fk_extappr_decider` FOREIGN KEY (`decidedByID`) REFERENCES `tblUsers`(`userID`)         ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='One date of an outside-calendar event waiting for, or having had, an administrator''s agreement to be shown more widely (#514).';

-- ── from 218_external_approval_notices.sql (#514 part 9) ─────────────────────
-- 🔔 Who has been told that imported events are waiting, and when. The
-- scheduled job (web/_core/ImportNotifier.php) sends each administrator one
-- e-mail a day, and one push from each run that finds something newer
-- waiting; this table is its only memory. A person's turn is taken by CHANGING their row in one
-- statement, so two runs at the same moment can never both send.
--
-- TWO KINDS OF TIME, KEPT APART. `emailLocalDate` is a date on the
-- ORGANISATION'S OWN calendar, compared only with today's date on that same
-- calendar. `emailAt` and `pushAt` are moments in UTC, written by the code
-- with UTC_TIMESTAMP(), and compared with nothing.
--
-- `userID` is a real link to the account, on purpose: a request to be
-- forgotten and the copy of "my data" find a person by such a link. (The
-- first plan kept this in tblUserReminderLog, where the number would have
-- sat in a column called `refID` that nothing could find.)
CREATE TABLE IF NOT EXISTS `tblExternalApprovalNotices` (
    `noticeID`  INT NOT NULL AUTO_INCREMENT COMMENT 'The row''s own number.',
    `siteID`    INT NOT NULL COMMENT 'The organisation whose waiting events the person was told about.',
    `userID`    INT NOT NULL COMMENT 'The administrator who was told. The row is about this person and goes with them.',
    `emailLocalDate` DATE NULL COMMENT 'The day of the last daily e-mail claimed for this person: a date on the ORGANISATION''S OWN calendar (its time zone when claimed). NOT a UTC date. Compared only with today''s date on that same calendar.',
    `emailOutcome`   ENUM('claimed','sent','kept','failed') NULL COMMENT 'claimed = a run took the day and had not finished; sent = a mail service accepted it; kept = it is in the mail queue, which sends it later or lets it lapse at its use-by moment (what became of it is in the mail queue and the send log, not here); failed = it did not go and is not kept. One try a day, on purpose.',
    `emailAt`   DATETIME NULL COMMENT 'UTC moment of that claim; always written with UTC_TIMESTAMP(), never a default.',
    `pushUpToApprovalID` INT NOT NULL DEFAULT 0 COMMENT 'The highest waiting approval number this person has been sent a push about. A push goes only for a higher one.',
    `pushAt`    DATETIME NULL COMMENT 'UTC moment of the last push claim; always written with UTC_TIMESTAMP().',
    PRIMARY KEY (`noticeID`),
    UNIQUE KEY `uq_extnotice_site_user` (`siteID`,`userID`),
    KEY `idx_extnotice_user` (`userID`),
    CONSTRAINT `fk_extnotice_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_extnotice_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Who has been told that imported events are waiting for approval, and when: one row for each administrator in each organisation (#514 part 9).';

-- ── from 130_anonymous_attendance.sql, `userAgent` removed by
--    201_drop_checkin_browser_description.sql (#530) — it was written on
--    every check-in and read by nothing, ever; see that migration's own
--    header for the full reasoning. A fresh install never creates the
--    column at all, so there is nothing for migration 201 to drop on a
--    brand-new database — its guard finds the column already absent and
--    runs a harmless no-op, exactly as intended. ──────────────────────────
CREATE TABLE IF NOT EXISTS `tblAnonymousCheckins` (
    `checkinID`     INT NOT NULL AUTO_INCREMENT,
    `eventID`       INT NOT NULL,
    `headcount`     INT NOT NULL DEFAULT 1 COMMENT 'How many people checking in together',
    `source`        ENUM('self','kiosk','qr') NOT NULL DEFAULT 'self',
    `ipHash`        CHAR(64) DEFAULT NULL COMMENT 'SHA-256 of IP for soft-dedup, NOT raw IP',
    `checkedInAt`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`checkinID`),
    KEY `idx_checkin_event` (`eventID`, `checkedInAt`),
    CONSTRAINT `fk_anoncheckin_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 131_decision_moments.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblDecisionMoments` (
    `momentID`     INT NOT NULL AUTO_INCREMENT,
    `eventID`      INT NOT NULL,
    `momentType`   ENUM('first-decision','rededication','baptism-request','membership-interest','prayer-request','other') NOT NULL,
    `count`        INT NOT NULL DEFAULT 0,
    `notes`        VARCHAR(500) DEFAULT NULL,
    `recordedByID` INT DEFAULT NULL,
    `updatedAt`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`momentID`),
    UNIQUE KEY `uq_moment_event_type` (`eventID`, `momentType`),
    CONSTRAINT `fk_moment_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_moment_user`  FOREIGN KEY (`recordedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 132_salvation_cards.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblSalvationCards` (
    `cardID`         INT NOT NULL AUTO_INCREMENT,
    `siteID`         INT NOT NULL,
    `eventID`        INT DEFAULT NULL COMMENT 'Optional event context',
    `fullName`       VARCHAR(120) NOT NULL,
    `email`          VARCHAR(255) DEFAULT NULL,
    `phone`          VARCHAR(40)  DEFAULT NULL,
    `address`        VARCHAR(500) DEFAULT NULL,
    `decision`       ENUM('first-time','rededication','baptism','membership','bible-study','prayer','other') NOT NULL DEFAULT 'first-time',
    `prayerRequest`  VARCHAR(1000) DEFAULT NULL,
    `status`         ENUM('new','assigned','contacted','complete','archived') NOT NULL DEFAULT 'new',
    `assignedToID`   INT DEFAULT NULL,
    `notes`          VARCHAR(2000) DEFAULT NULL COMMENT 'Internal follow-up notes',
    `createdAt`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`cardID`),
    KEY `idx_card_site_status` (`siteID`, `status`, `createdAt`),
    KEY `idx_card_assigned`    (`assignedToID`),
    CONSTRAINT `fk_card_site`     FOREIGN KEY (`siteID`)       REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_card_event`    FOREIGN KEY (`eventID`)      REFERENCES `tblEvents`(`eventID`) ON DELETE SET NULL,
    CONSTRAINT `fk_card_assignee` FOREIGN KEY (`assignedToID`) REFERENCES `tblUsers`(`userID`)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 133_livestream_analytics.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblLivestreamSessions` (
    `sessionID`    INT NOT NULL AUTO_INCREMENT,
    `siteID`       INT NOT NULL,
    `eventID`      INT DEFAULT NULL,
    `sessionToken` CHAR(64) NOT NULL COMMENT 'Random token from the embed player; client-issued',
    `joinedAt`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `lastPingAt`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `leftAt`       DATETIME DEFAULT NULL,
    `userAgent`    VARCHAR(255) DEFAULT NULL,
    `ipCountry`    CHAR(2) DEFAULT NULL,
    PRIMARY KEY (`sessionID`),
    UNIQUE KEY `uq_session_token` (`sessionToken`),
    KEY `idx_session_event`      (`eventID`, `joinedAt`),
    KEY `idx_session_lastping`   (`lastPingAt`),
    CONSTRAINT `fk_lss_site`  FOREIGN KEY (`siteID`)  REFERENCES `tblSites`(`siteID`)   ON DELETE CASCADE,
    CONSTRAINT `fk_lss_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents`(`eventID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 135_song_library.sql ──────────────────────────────────────────
-- 🎵 RELOCATED by migration 178 to just before tblServicePlan/
-- tblServicePlanItem (SECTION 1, near tblHymnals) so tblServicePlanItem's
-- new `songID` FK can fold inline instead of needing an out-of-order ALTER
-- (this file has zero standalone ALTER statements by design — see migration
-- 173's header for the same "FK ordering respected" reasoning). tblSongs
-- itself is unchanged in content at its new location except for the three
-- inline columns migration 178 adds (hymnalCode/hymnNumber/tuneName).

-- ── from 136_kid_checkin.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblKidProfiles` (
    `childID`                INT NOT NULL AUTO_INCREMENT,
    `siteID`                 INT NOT NULL,
    `parentUserID`           INT DEFAULT NULL,
    `fullName`               VARCHAR(120) NOT NULL,
    `dateOfBirth`            DATE DEFAULT NULL,
    `allergies`              VARCHAR(500) DEFAULT NULL,
    `medicalNotes`           VARCHAR(1000) DEFAULT NULL,
    `photoConsent`           TINYINT(1) NOT NULL DEFAULT 0,
    `pickupAuthorisedNames`  VARCHAR(500) DEFAULT NULL COMMENT 'Comma-separated names allowed to collect',
    `isActive`               TINYINT(1) NOT NULL DEFAULT 1,
    `createdAt`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`childID`),
    KEY `idx_kid_site_active` (`siteID`, `isActive`),
    KEY `idx_kid_parent`      (`parentUserID`),
    CONSTRAINT `fk_kid_site`   FOREIGN KEY (`siteID`)       REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_kid_parent` FOREIGN KEY (`parentUserID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 136_kid_checkin.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblKidCheckins` (
    `checkinID`         INT NOT NULL AUTO_INCREMENT,
    `childID`           INT NOT NULL,
    `eventID`           INT DEFAULT NULL,
    `badgeCode`         CHAR(6) NOT NULL COMMENT 'Numeric code shown on parent + child badge',
    `checkedInAt`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `checkedInByID`     INT DEFAULT NULL,
    `checkedInByName`   VARCHAR(255) DEFAULT NULL COMMENT 'The name of the helper who checked the child in, written at check-in. KEPT when that helper is erased, by decision D-111 of the owner (#703, migration 272)',
    `checkedOutAt`      DATETIME DEFAULT NULL,
    `checkedOutByID`    INT DEFAULT NULL,
    `checkedOutByName`  VARCHAR(255) DEFAULT NULL COMMENT 'The name of the helper who checked the child out, written at check-out. KEPT when that helper is erased, by decision D-111 of the owner (#703, migration 272)',
    `pickupName`        VARCHAR(120) DEFAULT NULL,
    PRIMARY KEY (`checkinID`),
    KEY `idx_kc_checked_out_by` (`checkedOutByID`),
    KEY `idx_kc_checked_in_by` (`checkedInByID`),
    KEY `idx_kc_child`     (`childID`, `checkedInAt`),
    KEY `idx_kc_open`      (`checkedOutAt`),
    CONSTRAINT `fk_kc_child` FOREIGN KEY (`childID`) REFERENCES `tblKidProfiles`(`childID`) ON DELETE CASCADE,
    CONSTRAINT `fk_kc_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents`(`eventID`)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 137_worship_service_plans.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblServicePlans` (
    `planID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL,
    `eventID`       INT          DEFAULT NULL COMMENT 'Optional event binding; NULL = re-usable template',
    `runSheetPlanID` INT         DEFAULT NULL COMMENT 'Optional 1:1 link to the programme run-sheet this plan presents — tblServicePlan.planID (gap #6, migration 173)',
    `name`          VARCHAR(120) NOT NULL,
    `notes`         VARCHAR(1000) DEFAULT NULL COMMENT 'Operator-only context notes shown on the editor',
    `isActive`      TINYINT(1)   NOT NULL DEFAULT 1,
    `createdByID`   INT          DEFAULT NULL,
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `displayToken`  CHAR(64)     DEFAULT NULL
                    COMMENT '64-char hex token for the projector display URL — minted lazily (migration 138)',
    PRIMARY KEY (`planID`),
    KEY `idx_plan_site_active` (`siteID`, `isActive`, `updatedAt`),
    KEY `idx_plan_event`       (`eventID`),
    UNIQUE KEY `uq_plan_display_token` (`displayToken`),
    UNIQUE KEY `uq_plans_runsheet`     (`runSheetPlanID`),
    CONSTRAINT `fk_plan_site`      FOREIGN KEY (`siteID`)         REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_plan_event`     FOREIGN KEY (`eventID`)        REFERENCES `tblEvents`(`eventID`) ON DELETE SET NULL,
    CONSTRAINT `fk_plan_creator`   FOREIGN KEY (`createdByID`)    REFERENCES `tblUsers`(`userID`)  ON DELETE SET NULL,
    CONSTRAINT `fk_plans_runsheet` FOREIGN KEY (`runSheetPlanID`) REFERENCES `tblServicePlan`(`planID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 137_worship_service_plans.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblServicePlanItems` (
    `itemID`        INT          NOT NULL AUTO_INCREMENT,
    `planID`        INT          NOT NULL,
    `sortOrder`     INT          NOT NULL DEFAULT 0,
    `itemType`      ENUM('song','text','verse') NOT NULL DEFAULT 'text',
    `songID`        INT          DEFAULT NULL COMMENT 'Required when itemType=song; references tblSongs (#309)',
    `slideTitle`    VARCHAR(255) DEFAULT NULL COMMENT 'For verse: the reference (e.g. "John 3:16"); for text: optional heading',
    `slideBody`     MEDIUMTEXT   DEFAULT NULL COMMENT 'For text/verse: the rendered text. Songs read from tblSongs.lyrics at render time.',
    `slideNotes`    VARCHAR(500) DEFAULT NULL COMMENT 'Operator-only notes; NEVER projected on the display',
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`itemID`),
    KEY `idx_planitem_plan_sort` (`planID`, `sortOrder`),
    KEY `idx_planitem_song`      (`songID`),
    CONSTRAINT `fk_planitem_plan` FOREIGN KEY (`planID`) REFERENCES `tblServicePlans`(`planID`) ON DELETE CASCADE,
    CONSTRAINT `fk_planitem_song` FOREIGN KEY (`songID`) REFERENCES `tblSongs`(`songID`)        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 138_worship_present_state.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblServicePlanState` (
    `planID`            INT          NOT NULL,
    `currentItemID`     INT          DEFAULT NULL,
    `currentSlideIndex` INT          NOT NULL DEFAULT 0
                        COMMENT 'For multi-verse song items: 0-based verse index within the current item (migration 139)',
    `isBlank`           TINYINT(1)   NOT NULL DEFAULT 0
                        COMMENT 'Logo / brand background instead of slide',
    `isBlack`           TINYINT(1)   NOT NULL DEFAULT 0
                        COMMENT 'Solid black — between songs / silence',
    `updatedByID`       INT          DEFAULT NULL,
    `updatedAt`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`planID`),
    KEY `idx_state_updated`   (`updatedAt`),
    CONSTRAINT `fk_state_plan`    FOREIGN KEY (`planID`)      REFERENCES `tblServicePlans`(`planID`) ON DELETE CASCADE,
    CONSTRAINT `fk_state_user`    FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers`(`userID`)        ON DELETE SET NULL,
    CONSTRAINT `fk_state_item`    FOREIGN KEY (`currentItemID`) REFERENCES `tblServicePlanItems`(`itemID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 139_worship_phase3.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblCcliUsage` (
    `usageID`     INT NOT NULL AUTO_INCREMENT,
    `siteID`      INT NOT NULL,
    `songID`      INT NOT NULL,
    `planID`      INT DEFAULT NULL,
    `itemID`      INT DEFAULT NULL,
    `playedAt`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `operatorID`  INT DEFAULT NULL,
    PRIMARY KEY (`usageID`),
    KEY `idx_ccli_site_played` (`siteID`, `playedAt`),
    KEY `idx_ccli_song`        (`songID`, `playedAt`),
    CONSTRAINT `fk_ccli_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ccli_song` FOREIGN KEY (`songID`) REFERENCES `tblSongs`(`songID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ccli_plan` FOREIGN KEY (`planID`) REFERENCES `tblServicePlans`(`planID`) ON DELETE SET NULL,
    CONSTRAINT `fk_ccli_item` FOREIGN KEY (`itemID`) REFERENCES `tblServicePlanItems`(`itemID`) ON DELETE SET NULL,
    CONSTRAINT `fk_ccli_user` FOREIGN KEY (`operatorID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 141_api_keys.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblApiKeys` (
    `keyID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL,
    `name`         VARCHAR(120) NOT NULL COMMENT 'Human-readable label shown in the admin UI',
    `keyHash`      CHAR(64)     NOT NULL COMMENT 'sha256(plaintext) — plaintext is never stored',
    `keyPrefix`    VARCHAR(12)  NOT NULL COMMENT 'Visible prefix for admin identification (e.g. wbms_3f2c)',
    `scopes`       VARCHAR(500) DEFAULT NULL COMMENT 'CSV of scope strings — Phase 2 enforces, Phase 1 stores',
    `expiresAt`    DATETIME     DEFAULT NULL COMMENT 'Optional hard expiry; NULL = no expiry',
    `lastUsedAt`   DATETIME     DEFAULT NULL,
    `lastUsedIP`   VARCHAR(45)  DEFAULT NULL COMMENT 'IPv4 (15 chars) or IPv6 (45 chars max)',
    `isActive`     TINYINT(1)   NOT NULL DEFAULT 1,
    `createdByID`  INT          DEFAULT NULL,
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `revokedAt`    DATETIME     DEFAULT NULL,
    `revokedByID`  INT          DEFAULT NULL,
    `rotatedToID`  INT          DEFAULT NULL COMMENT 'keyID of the replacement key minted by rotate(); old key stays live until expiresAt grace cutoff (#323 Phase 2)',
    PRIMARY KEY (`keyID`),
    UNIQUE KEY `uq_apikey_hash`     (`keyHash`),
    KEY        `idx_apikey_site`    (`siteID`, `isActive`),
    KEY        `idx_apikey_expires` (`expiresAt`),
    CONSTRAINT `fk_apikey_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_apikey_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_apikey_revoker` FOREIGN KEY (`revokedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 142_discipleship_pathways.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblPathways` (
    `pathwayID`    INT           NOT NULL AUTO_INCREMENT,
    `siteID`       INT           NOT NULL,
    `name`         VARCHAR(120)  NOT NULL
                                 COMMENT 'Pathway label shown to admins and (Phase 2+) members',
    `description`  VARCHAR(1000) DEFAULT NULL
                                 COMMENT 'Operator-facing summary of who this pathway is for',
    `isActive`     TINYINT(1)    NOT NULL DEFAULT 1
                                 COMMENT 'Soft-delete flag; inactive pathways hidden from selectors',
    `createdByID`  INT           DEFAULT NULL,
    `createdAt`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`pathwayID`),
    KEY `idx_pathway_site_active` (`siteID`, `isActive`, `updatedAt`),
    CONSTRAINT `fk_pathway_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_pathway_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 142_discipleship_pathways.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblPathwaySteps` (
    `stepID`          INT           NOT NULL AUTO_INCREMENT,
    `pathwayID`       INT           NOT NULL,
    `sortOrder`       INT           NOT NULL DEFAULT 0,
    `name`            VARCHAR(255)  NOT NULL
                                    COMMENT 'Short step title (e.g. "Attend welcome class")',
    `description`     VARCHAR(1000) DEFAULT NULL
                                    COMMENT 'Longer explanation of the step, shown to the member (Phase 2+)',
    `completionHint`  VARCHAR(500)  DEFAULT NULL
                                    COMMENT 'How a coordinator should mark this complete (e.g. "Tick when baptised")',
    `isOptional`      TINYINT(1)    NOT NULL DEFAULT 0
                                    COMMENT 'If 1, completion does not block pathway completion in Phase 2',
    `autoRule`        ENUM('none','attended_event','attended_category','rsvpd_event') NOT NULL DEFAULT 'none'
                                    COMMENT 'Auto-completion rule (added by migration 153)',
    `autoRefID`       INT           DEFAULT NULL
                                    COMMENT 'eventID (attended_event/rsvpd_event) or categoryID (attended_category); polymorphic — validated in PHP, deliberately no FK (added by migration 153)',
    `createdAt`       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`stepID`),
    KEY `idx_pathstep_pathway_sort` (`pathwayID`, `sortOrder`),
    CONSTRAINT `fk_pathstep_pathway` FOREIGN KEY (`pathwayID`) REFERENCES `tblPathways`(`pathwayID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 143_cop_live_chat.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblLiveChatMessages` (
    `messageID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`         INT          NOT NULL,
    `eventID`        INT          NOT NULL,
    `sessionToken`   VARCHAR(64)  NOT NULL COMMENT 'Matches tblLivestreamSessions.sessionToken; anonymous identity',
    `displayName`    VARCHAR(40)  NOT NULL,
    `body`           VARCHAR(500) NOT NULL,
    `senderIP`       VARCHAR(45)  DEFAULT NULL COMMENT 'IPv4 or IPv6 — kept for moderation audit only',
    `status`         ENUM('pending','approved','hidden','flagged') NOT NULL DEFAULT 'pending',
    `flagReason`     VARCHAR(120) DEFAULT NULL COMMENT 'profanity-stub, low-rep, etc.',
    `moderatedByID`  INT          DEFAULT NULL,
    `moderatedAt`    DATETIME     DEFAULT NULL,
    `createdAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`messageID`),
    KEY `idx_chat_event_status`  (`eventID`, `status`, `createdAt`),
    KEY `idx_chat_token`         (`sessionToken`),
    KEY `idx_chat_site`          (`siteID`, `status`, `createdAt`),
    CONSTRAINT `fk_chat_site`      FOREIGN KEY (`siteID`)        REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_chat_event`     FOREIGN KEY (`eventID`)       REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_chat_moderator` FOREIGN KEY (`moderatedByID`) REFERENCES `tblUsers`(`userID`)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 143_cop_live_chat.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblLiveRateLimits` (
    `limitID`       INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL COMMENT 'For per-tenant audit + cleanup scoping',
    `sessionToken`  VARCHAR(64)  DEFAULT NULL,
    `senderFingerprint` CHAR(64) DEFAULT NULL COMMENT 'SHA-256 of the sender address, never the address itself (#712) - LiveChat::senderFingerprint() is the one place it is made. NOT the same as tblLiveChatMessages.senderIP, which stays raw for moderation',
    `eventType`     VARCHAR(40)  NOT NULL COMMENT 'e.g. chat.send',
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`limitID`),
    KEY `idx_ratelimit_token` (`sessionToken`, `eventType`, `createdAt`),
    KEY `idx_ratelimit_fingerprint` (`senderFingerprint`, `eventType`, `createdAt`),
    KEY `idx_ratelimit_site`  (`siteID`, `eventType`, `createdAt`),
    KEY `idx_ratelimit_prune` (`createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── from 144_host_push_prompts.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblLivePrompts` (
    `promptID`     INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL,
    `eventID`      INT          NOT NULL,
    `promptType`   ENUM('decision-call','prayer-request','give-now','announcement') NOT NULL,
    `title`        VARCHAR(120) NOT NULL,
    `body`         VARCHAR(500) DEFAULT NULL,
    `ctaLabel`     VARCHAR(60)  DEFAULT NULL,
    `ctaUrl`       VARCHAR(500) DEFAULT NULL COMMENT 'Server-validated http/https or root-relative; NEVER javascript: data: etc.',
    `publishedAt`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `expiresAt`    DATETIME     NOT NULL COMMENT 'Hard expiry; default 5min from publishedAt',
    `createdByID`  INT          DEFAULT NULL,
    `dismissedAt`  DATETIME     DEFAULT NULL COMMENT 'Coordinator can manually dismiss before expiry',
    PRIMARY KEY (`promptID`),
    KEY `idx_prompt_event_active` (`eventID`, `expiresAt`, `dismissedAt`),
    KEY `idx_prompt_site`         (`siteID`, `publishedAt`),
    CONSTRAINT `fk_prompt_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`)  ON DELETE CASCADE,
    CONSTRAINT `fk_prompt_event`   FOREIGN KEY (`eventID`)     REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_prompt_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


-- ── from 145_noticeboard.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblNoticeboardPosters` (
    `posterID`    INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL DEFAULT 1,
    `title`       VARCHAR(255) NOT NULL,
    `kicker`      VARCHAR(120) NOT NULL DEFAULT '',
    `category`    VARCHAR(40)  NOT NULL DEFAULT 'Other',
    `scheduleType` ENUM('once','weekly','range','rule') NOT NULL DEFAULT 'once',
    `eventDate`   DATE         DEFAULT NULL COMMENT 'For scheduleType=once',
    `weekday`     TINYINT      DEFAULT NULL COMMENT '0=Sun … 6=Sat, for scheduleType=weekly',
    `eventTime`   TIME         DEFAULT NULL,
    `location`    VARCHAR(255) NOT NULL DEFAULT '',
    `link`        VARCHAR(1024) NOT NULL DEFAULT '' COMMENT 'Official event page (opened on second tap)',
    `mediaType`   ENUM('text','image','video','canva') NOT NULL DEFAULT 'text',
    `mediaUrl`    VARCHAR(1024) NOT NULL DEFAULT '' COMMENT 'Image/video URL (mediaType image|video)',
    `canvaUrl`    VARCHAR(1024) NOT NULL DEFAULT '' COMMENT 'Canva embed URL (mediaType canva)',
    `thumbUrl`    VARCHAR(1024) NOT NULL DEFAULT '' COMMENT 'Optional board thumbnail for canva posters',
    `colorIndex`  TINYINT      NOT NULL DEFAULT 0,
    `aspect`      VARCHAR(12)  NOT NULL DEFAULT '4/5',
    `useSerif`    TINYINT(1)   NOT NULL DEFAULT 0,
    `sortOrder`   INT          NOT NULL DEFAULT 0 COMMENT 'Manual override; board otherwise sorts chronologically',
    `showOnWebsite` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'The poster is on the organisation''s PUBLIC WEBSITE only while this is 1 AND today is inside websiteFrom..websiteUntil (D-057, D-078). Starts at 0 on every poster (#493 P2, migration 260); set to 1 only on Noticeboard, Public website, by a person holding website.publish (D-077), judged by PublicWebsite. The board''s own editor never sets it to 1; it clears it when it deletes a poster, so one brought back is off. Decided only by PublicWebsite::posterWhere().',
    `websiteFrom` DATE         DEFAULT NULL COMMENT 'The first DAY the poster may be on the public website (D-078), inclusive. A calendar date on the ORGANISATION''s calendar. NULL = no limit on that side. Narrows showOnWebsite, never widens it.',
    `websiteUntil` DATE        DEFAULT NULL COMMENT 'The last DAY the poster may be on the public website (D-078), inclusive. A calendar date on the ORGANISATION''s calendar. NULL = no limit on that side. Narrows showOnWebsite, never widens it.',
    `isDeleted`   TINYINT(1)   NOT NULL DEFAULT 0,
    `createdByID` INT          DEFAULT NULL,
    `updatedByID` INT          DEFAULT NULL,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `revision`    INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Version of the notice: the board sends the number it last saw with a change or a removal, and every such write adds 1, so a stale tab is refused instead of overwriting somebody. The website tick does not move it (#1162, migration 308).',
    `showOverlay` TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Whether the board draws the title and date over the poster''s picture, video or Canva design (#1162, migration 308).',
    `deletedAt`   DATETIME     DEFAULT NULL COMMENT 'When the notice was taken off the board. A MOMENT IN UTC, written as UTC_TIMESTAMP(). Its picture is kept for 30 days from here. NULL on a notice that is live, or was removed before migration 308 (its picture is then kept).',
    `boardID` INT DEFAULT NULL COMMENT 'The board this notice is on (tblNoticeboards.boardID). NULL means the organisation''s DEFAULT board, on purpose: files arrive before Run migrations, old snapshots and old API callers carry no board, and every writer since writes a real number. Read only through NoticeboardBoards::boardWhere().',
    `isPinned` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'A pinned notice is listed first on its board (#1257).',
    `showFrom` DATE DEFAULT NULL COMMENT 'The first DAY the notice is shown on its board, inclusive. A calendar date on the ORGANISATION''s calendar. NULL = no limit. Managers still see it before then (#1257).',
    `showUntil` DATE DEFAULT NULL COMMENT 'The last DAY the notice is shown on its board, inclusive. A calendar date on the ORGANISATION''s calendar. NULL = no limit (#1257).',
    `sharedOut` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'The board''s managers allow this notice to appear on a combined (aggregate) board. 0 = not shared (#1257, D-268).',
    `isFallback` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'A fallback notice is shown only while the board has no live, in-date, non-fallback notice, so the board is never empty (#1257).',
    `altText` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'A description of the notice''s picture, for people who cannot see it (#1257).',
    `details` TEXT DEFAULT NULL COMMENT 'Longer plain text about the notice, at most a few thousand characters (the limit is applied by NoticeboardPosters::judge). NULL = none (#1257).',
    `isDraft` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'A draft is kept in the manage section and shown on no surface until it is published (#1257).',
    `scheduleRule` LONGTEXT DEFAULT NULL COMMENT 'A repeat or day-range rule as JSON text, judged only by NoticeboardSchedule (#1257, D-269). NULL on every notice made before; never compared as text.',
    `endTime` TIME DEFAULT NULL COMMENT 'WALL-CLOCK reading: when the notice''s event ends, on the organisation''s clock. NULL = no end time (#1257, D-269).',
    `eventID` INT DEFAULT NULL COMMENT 'The calendar event this notice was sent from, or NULL for an ordinary notice. A linked notice takes its title, time, place and cancelled or ended state from the event whenever it is read (#1257, D-278). ON DELETE SET NULL, not CASCADE: the notice row is a board record with its own picture and revision, so deleting an event row must never delete it behind the board''s back; a code sweep removes notices whose event is gone.',
    `isEventCard` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'The notice shows a generated card (name, date, time, place) because the event has no poster or video of its own (#1257, D-278).',
    `isAllDay` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'The notice is for the whole day, so it has no start or end time (#1257, D-269).',
    `suggestedByID` INT DEFAULT NULL COMMENT 'The member who suggested this notice (a suggestion is a draft until a manager approves it). NULL on an ordinary notice, and cleared if that account is erased (#1257, D-274).',
    `suggestState` ENUM('waiting','returned') DEFAULT NULL COMMENT 'waiting = a manager has not decided; returned = sent back to the member with suggestNote. NULL on an ordinary or approved notice (#1257, D-281).',
    `suggestNote` VARCHAR(500) DEFAULT NULL COMMENT 'The manager''s note to the member when a suggestion is sent back. Cleared when the suggestion is approved or sent again (#1257, D-281).',
    `suggestMailedAt` DATETIME DEFAULT NULL COMMENT 'A MOMENT IN UTC (UTC_TIMESTAMP()): when the board''s managers were e-mailed about this submission. NULL = not yet; cleared each time the member sends it again (#1257, D-281).',
    `alertedAt` DATETIME DEFAULT NULL COMMENT 'A MOMENT IN UTC (UTC_TIMESTAMP()): when the alert sweep first saw this notice live. Set for every notice, opted-in members or not (#1257, D-275).',
    `pushedAt` DATETIME DEFAULT NULL COMMENT 'A MOMENT IN UTC (UTC_TIMESTAMP()): when the push messages for this notice were sent. NULL = still to send (a push is held overnight) (#1257, D-275).',
    `eventSyncedAtUtc` DATETIME DEFAULT NULL COMMENT 'A MOMENT IN UTC (UTC_TIMESTAMP()): when a notice built from an event was last brought in step with it (by the event being saved or by the sweep). NULL = never. The sweep takes the least recently looked-at first (#1257, PE).',
    `mediaShareToken` CHAR(48) DEFAULT NULL COMMENT 'A secret link that lets anybody who holds it see THIS notice''s own picture or video, even if they are not in the board''s audience (D-285). NULL = no share link. Stored in plain text on purpose so a manager can copy the same link again. Cleared when the notice is removed.',
    PRIMARY KEY (`posterID`),
    UNIQUE KEY `uq_poster_mediashare` (`mediaShareToken`),
    KEY `idx_poster_site` (`siteID`, `isDeleted`),
    KEY `idx_poster_date` (`siteID`, `isDeleted`, `eventDate`),
    KEY `idx_poster_event` (`eventID`),
    KEY `idx_poster_suggester` (`suggestedByID`, `suggestState`),
    CONSTRAINT `fk_poster_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_poster_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents` (`eventID`) ON DELETE SET NULL,
    CONSTRAINT `fk_poster_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_poster_updater` FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_poster_suggester` FOREIGN KEY (`suggestedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Noticeboard (pinboard) posters';


-- ── from 147_api_v1_write_surface.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblApiRateLimits` (
    `hitID`   BIGINT       NOT NULL AUTO_INCREMENT,
    `bucket`  VARCHAR(120) NOT NULL COMMENT 'Limiter bucket key, e.g. apikey:42',
    `hitAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'A moment in UTC. Written by RateLimiter::recordHit() as UTC_TIMESTAMP() and compared only with UTC_TIMESTAMP() (#598, migration 270), so a server clock change cannot stretch or shorten a window. The default is never used by the portal.',
    PRIMARY KEY (`hitID`),
    KEY `idx_ratelimit_bucket` (`bucket`, `hitAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Sliding-window API hit log — pruned opportunistically by RateLimiter (#323 Phase 2)';


-- ── from 149_noticeboard_upload.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblNoticeboardUploads` (
    `uploadID`    INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL,
    `posterID`    INT          DEFAULT NULL COMMENT 'tblNoticeboardPosters.posterID once this upload is referenced by a saved poster; NULL while still staged in the editor',
    `storedName`  VARCHAR(40)  NOT NULL COMMENT 'bin2hex(random_bytes(16)).ext — the ONLY value media.php will ever serve; never derived from client input',
    `mimeType`    VARCHAR(100) NOT NULL COMMENT 'finfo-sniffed MIME type, never client-declared',
    `fileSize`    INT          NOT NULL DEFAULT 0 COMMENT 'Size in bytes',
    `createdByID` INT          DEFAULT NULL,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `isPending` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 while this file belongs to a member''s suggestion nobody has approved: it is served only to that member and the board''s managers, never publicly. Cleared on approval (#1257, D-281).',
    PRIMARY KEY (`uploadID`),
    UNIQUE KEY `uq_upload_storedname` (`storedName`),
    KEY `idx_upload_site` (`siteID`),
    KEY `idx_upload_poster` (`posterID`),
    CONSTRAINT `fk_upload_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites` (`siteID`),
    CONSTRAINT `fk_upload_poster`  FOREIGN KEY (`posterID`)    REFERENCES `tblNoticeboardPosters` (`posterID`) ON DELETE SET NULL,
    CONSTRAINT `fk_upload_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Noticeboard poster media uploads (#363) — orphan-cleanup ledger + media.php token resolver';


-- ── from 150_offering_count_sessions.sql ──────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tblCountSessions` (
    `countSessionID` INT            NOT NULL AUTO_INCREMENT,
    `siteID`         INT            NOT NULL DEFAULT 1,
    `serviceDate`    DATE           NOT NULL,
    `categoryID`     INT            NOT NULL COMMENT 'tblGivingCategory this session posts its gift log to on close',
    `counter1ID`     INT            DEFAULT NULL COMMENT 'tblUsers — first counter (nullable until assigned)',
    `counter2ID`     INT            DEFAULT NULL COMMENT 'tblUsers — second counter (nullable until assigned)',
    `cashTotal1`     DECIMAL(10,2)  DEFAULT NULL COMMENT 'Counter 1''s independent cash count',
    `chequeTotal1`   DECIMAL(10,2)  DEFAULT NULL COMMENT 'Counter 1''s independent cheque count',
    `envelopeTotal1` DECIMAL(10,2)  DEFAULT NULL COMMENT 'Counter 1''s independent envelope count',
    `cashTotal2`     DECIMAL(10,2)  DEFAULT NULL COMMENT 'Counter 2''s independent cash count',
    `chequeTotal2`   DECIMAL(10,2)  DEFAULT NULL COMMENT 'Counter 2''s independent cheque count',
    `envelopeTotal2` DECIMAL(10,2)  DEFAULT NULL COMMENT 'Counter 2''s independent envelope count',
    `cashTotal`      DECIMAL(10,2)  DEFAULT NULL COMMENT 'Agreed cash total — set when counts match or an admin resolves; written to the gift log on close',
    `chequeTotal`    DECIMAL(10,2)  DEFAULT NULL COMMENT 'Agreed cheque total',
    `envelopeTotal`  DECIMAL(10,2)  DEFAULT NULL COMMENT 'Agreed envelope total — must equal SUM(tblCountEnvelopes.amount) before close',
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings',
    `status`         ENUM('open','counting','discrepancy','closed') NOT NULL DEFAULT 'open',
    `notes`          TEXT           DEFAULT NULL,
    `createdByID`    INT            DEFAULT NULL,
    `createdAt`      DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `closedByID`     INT            DEFAULT NULL,
    `closedAt`       DATETIME       DEFAULT NULL,
    PRIMARY KEY (`countSessionID`),
    KEY `idx_cs_site`      (`siteID`),
    KEY `idx_cs_site_date` (`siteID`, `serviceDate`),
    KEY `idx_cs_status`    (`status`),
    CONSTRAINT `fk_cs_site`      FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_cs_category`  FOREIGN KEY (`categoryID`)  REFERENCES `tblGivingCategory`(`categoryID`),
    CONSTRAINT `fk_cs_counter1`  FOREIGN KEY (`counter1ID`)  REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_cs_counter2`  FOREIGN KEY (`counter2ID`)  REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_cs_creator`   FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_cs_closer`    FOREIGN KEY (`closedByID`)  REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Two-person offering count sessions (#299 sub-feature 1)';

CREATE TABLE IF NOT EXISTS `tblCountEnvelopes` (
    `envelopeID`     INT            NOT NULL AUTO_INCREMENT,
    `countSessionID` INT            NOT NULL,
    `giverID`        INT            DEFAULT NULL COMMENT 'tblUsers — matched member, nullable (unmatched envelopes use giverName)',
    `giverName`      VARCHAR(255)   DEFAULT NULL COMMENT 'Free-text name when the envelope name doesn''t match a member',
    `amount`         DECIMAL(10,2)  NOT NULL,
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings',
    `method`         ENUM('cash','cheque') NOT NULL DEFAULT 'cash' COMMENT 'What the named envelope contained',
    `createdAt`      DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`envelopeID`),
    KEY `idx_ce_session` (`countSessionID`),
    CONSTRAINT `fk_ce_session` FOREIGN KEY (`countSessionID`) REFERENCES `tblCountSessions`(`countSessionID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ce_giver`   FOREIGN KEY (`giverID`)        REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Named giving-envelope breakdown for a count session (#299 sub-feature 1)';

-- ── from 152_bank_reconciliation.sql (#299 sub-feature 3) ──────────────────
-- Bank statement CSV import + credit-line reconciliation. Placed here (after
-- tblGivingEntry ~L3849 and tblCountSessions above) because tblBankTxns'
-- FKs target both of them, and full_schema.sql executes top-down via
-- multi_query — a forward FK reference would break a fresh install.

CREATE TABLE IF NOT EXISTS `tblBankImports` (
    `importID`     INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1,
    `filename`     VARCHAR(255) NOT NULL COMMENT 'Original client filename (basename only, display)',
    `bankKey`      VARCHAR(20)  NOT NULL DEFAULT 'generic' COMMENT 'Detected/chosen preset: lloyds|hsbc|barclays|monzo|starling|generic',
    `currency`     CHAR(3)      NOT NULL COMMENT 'ISO 4217 code: the organisation''s currency when the row was made (#966). No default: every writer names it. Empty = none chosen',
    `fileHash`     CHAR(64)     NOT NULL COMMENT 'SHA-256 of raw upload bytes — duplicate-import guard',
    `rowCount`     INT          NOT NULL DEFAULT 0 COMMENT 'Credit lines imported (immutable parse snapshot)',
    `skippedCount` INT          NOT NULL DEFAULT 0 COMMENT 'Debit/zero/blank lines skipped (immutable parse snapshot)',
    `importedByID` INT          DEFAULT NULL,
    `importedAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`importID`),
    UNIQUE KEY `uq_bi_site_hash` (`siteID`, `fileHash`),
    KEY `idx_bi_site` (`siteID`),
    CONSTRAINT `fk_bi_site`     FOREIGN KEY (`siteID`)       REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_bi_importer` FOREIGN KEY (`importedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Bank statement CSV import batches (#299 sub-feature 3)';

CREATE TABLE IF NOT EXISTS `tblBankTxns` (
    `txnID`                 INT          NOT NULL AUTO_INCREMENT,
    `importID`              INT          NOT NULL,
    `siteID`                INT          NOT NULL DEFAULT 1,
    `txnDate`               DATE         NOT NULL,
    `amountPence`           INT          NOT NULL COMMENT 'Integer minor units, always > 0 (credits only) — house pence convention (#266)',
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings',
    `description`           VARCHAR(255) NOT NULL DEFAULT '',
    `reference`             VARCHAR(100) DEFAULT NULL,
    `matchStatus`           ENUM('unmatched','matched','ignored') NOT NULL DEFAULT 'unmatched',
    `matchedEntryID`        INT          DEFAULT NULL COMMENT '1:1 match to a single tblGivingEntry row; mutually exclusive with matchedCountSessionID',
    `matchedCountSessionID` INT          DEFAULT NULL COMMENT 'Deposit match — this credit is a closed offering-count deposit (multiple gift rows)',
    `matchNote`             VARCHAR(255) DEFAULT NULL COMMENT 'Treasurer note, mainly for ignored lines',
    `matchedByID`           INT          DEFAULT NULL,
    `matchedAt`             DATETIME     DEFAULT NULL,
    `createdAt`             DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`txnID`),
    KEY `idx_bt_import`      (`importID`),
    KEY `idx_bt_site_status` (`siteID`, `matchStatus`),
    KEY `idx_bt_site_date`   (`siteID`, `txnDate`),
    KEY `idx_bt_entry`       (`matchedEntryID`),
    KEY `idx_bt_csession`    (`matchedCountSessionID`),
    CONSTRAINT `fk_bt_import`   FOREIGN KEY (`importID`)              REFERENCES `tblBankImports`(`importID`)     ON DELETE CASCADE,
    CONSTRAINT `fk_bt_site`     FOREIGN KEY (`siteID`)                REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_bt_entry`    FOREIGN KEY (`matchedEntryID`)        REFERENCES `tblGivingEntry`(`entryID`)      ON DELETE SET NULL,
    CONSTRAINT `fk_bt_csession` FOREIGN KEY (`matchedCountSessionID`) REFERENCES `tblCountSessions`(`countSessionID`) ON DELETE SET NULL,
    CONSTRAINT `fk_bt_matcher`  FOREIGN KEY (`matchedByID`)           REFERENCES `tblUsers`(`userID`)             ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Imported bank statement credit lines + match state (#299 sub-feature 3)';

-- ── from 153_discipleship_progress.sql (#303 Phase 2) ──────────────────────
-- One row per (pathway, member) the pathway has been assigned to.
CREATE TABLE IF NOT EXISTS `tblPathwayEnrolments` (
    `enrolmentID`   INT      NOT NULL AUTO_INCREMENT,
    `siteID`        INT      NOT NULL,
    `pathwayID`     INT      NOT NULL,
    `userID`        INT      NOT NULL,
    `status`        ENUM('active','completed','withdrawn') NOT NULL DEFAULT 'active',
    `enrolledByID`  INT      DEFAULT NULL,
    `enrolledAt`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completedAt`   DATETIME DEFAULT NULL,
    `updatedAt`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`enrolmentID`),
    UNIQUE KEY `uq_enrolment_pathway_user` (`pathwayID`, `userID`),
    KEY `idx_enrolment_site_status` (`siteID`, `status`),
    KEY `idx_enrolment_user_status` (`userID`, `status`),
    CONSTRAINT `fk_enrolment_site`     FOREIGN KEY (`siteID`)       REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_enrolment_pathway`  FOREIGN KEY (`pathwayID`)    REFERENCES `tblPathways`(`pathwayID`) ON DELETE CASCADE,
    CONSTRAINT `fk_enrolment_user`     FOREIGN KEY (`userID`)       REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_enrolment_enroller` FOREIGN KEY (`enrolledByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Member enrolment on a discipleship pathway (#303 Phase 2)';

-- ── from 153_discipleship_progress.sql (#303 Phase 2) ──────────────────────
-- One row per (step, member) completion — manual or auto-swept. Unmark =
-- revoke (revokedAt set), never DELETE (see migration 153 header comment).
CREATE TABLE IF NOT EXISTS `tblPathwayProgress` (
    `progressID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL,
    `stepID`       INT          NOT NULL,
    `userID`       INT          NOT NULL,
    `source`       ENUM('auto','manual') NOT NULL DEFAULT 'manual',
    `markedByID`   INT          DEFAULT NULL COMMENT 'Coordinator who clicked complete; NULL for auto rows',
    `autoRef`      VARCHAR(100) DEFAULT NULL COMMENT 'Evidence reference, e.g. event:123 / category:7',
    `notes`        VARCHAR(500) DEFAULT NULL,
    `completedAt`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Evidence timestamp for auto rows',
    `revokedAt`    DATETIME     DEFAULT NULL COMMENT 'Set when a coordinator unmarks — row is kept, never deleted',
    `revokedByID`  INT          DEFAULT NULL,
    PRIMARY KEY (`progressID`),
    UNIQUE KEY `uq_progress_step_user` (`stepID`, `userID`),
    KEY `idx_progress_user` (`userID`),
    KEY `idx_progress_site` (`siteID`),
    CONSTRAINT `fk_progress_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_progress_step`    FOREIGN KEY (`stepID`)      REFERENCES `tblPathwaySteps`(`stepID`) ON DELETE CASCADE,
    CONSTRAINT `fk_progress_user`    FOREIGN KEY (`userID`)      REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_progress_marker`  FOREIGN KEY (`markedByID`)  REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_progress_revoker` FOREIGN KEY (`revokedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Per-member step completion — revoke, never delete (#303 Phase 2)';

-- ── from 154_service_plan_messages.sql (#300 v2) ────────────────────────────
-- Operator → confidence-monitor message channel. FKs target tblServicePlan
-- (~L3443), tblSites, tblUsers — all created far earlier, so this is
-- FK-safe here despite the out-of-numeric-order placement (same convention
-- as the 152/153 blocks immediately above).
CREATE TABLE IF NOT EXISTS `tblServicePlanMessages` (
    `messageID`   INT          NOT NULL AUTO_INCREMENT,
    `planID`      INT          NOT NULL,
    `siteID`      INT          NOT NULL DEFAULT 1,
    `body`        VARCHAR(255) NOT NULL COMMENT 'Operator message shown on the confidence monitor',
    `isCleared`   TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = dismissed by operator; monitor shows latest row with 0',
    `clearedAt`   DATETIME     DEFAULT NULL,
    `createdByID` INT          DEFAULT NULL,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`messageID`),
    KEY `idx_spm_poll` (`planID`, `isCleared`, `messageID`),
    KEY `idx_spm_site` (`siteID`),
    CONSTRAINT `fk_spm_plan` FOREIGN KEY (`planID`)      REFERENCES `tblServicePlan`(`planID`) ON DELETE CASCADE,
    CONSTRAINT `fk_spm_site` FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_spm_user` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`)       ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Operator → confidence-monitor message channel (#300 v2)';

-- ── from 155_event_team_hub.sql (#386) ──────────────────────────────────────
-- Event Team Hub — Phase 1. tblEventHubVideos ships its FINAL shape
-- (Phase 1.5 upload-lifecycle columns folded in now) so no ALTER is ever
-- needed; Phase 1 code only ever writes uploadStatus = 'external' (the
-- column DEFAULT). FKs target tblEvents (~L742) and tblUsers, both
-- created far earlier, so this is FK-safe here despite the
-- out-of-numeric-order placement (same convention as the 152/153/154
-- blocks immediately above).
CREATE TABLE IF NOT EXISTS `tblEventHubResources` (
    `resourceID`   INT           NOT NULL AUTO_INCREMENT,
    `eventID`      INT           NOT NULL,
    `section`      VARCHAR(80)   NOT NULL DEFAULT 'General'
                   COMMENT 'Free-text grouping: Before the event / On the day / …',
    `resourceType` ENUM('link','note') NOT NULL DEFAULT 'link',
    `title`        VARCHAR(255)  NOT NULL,
    `url`          VARCHAR(2048) DEFAULT NULL COMMENT 'resourceType=link',
    `body`         TEXT          DEFAULT NULL COMMENT 'resourceType=note (rendered via Portal\\Core\\Markdown)',
    `sortOrder`    INT           NOT NULL DEFAULT 0,
    `createdByID`  INT           DEFAULT NULL,
    `createdAt`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`resourceID`),
    KEY `idx_hubres_event_sort` (`eventID`, `section`, `sortOrder`),
    CONSTRAINT `fk_hubres_event`   FOREIGN KEY (`eventID`)     REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_hubres_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Event Team Hub — links + notes, grouped into free-text sections (#386 Phase 1)';

CREATE TABLE IF NOT EXISTS `tblEventHubVideos` (
    `videoID`           INT           NOT NULL AUTO_INCREMENT,
    `eventID`           INT           NOT NULL,
    `provider`          ENUM('youtube','vimeo','cloudflare') NOT NULL,
    `videoRef`          VARCHAR(255)  NOT NULL
                        COMMENT 'YouTube 11-char ID / Vimeo numeric ID / CF Stream 32-hex UID',
    `sourceUrl`         VARCHAR(1024) DEFAULT NULL COMMENT 'URL as pasted (external refs only)',
    `title`             VARCHAR(255)  NOT NULL,
    `requiresSignedUrl` TINYINT(1)    NOT NULL DEFAULT 0 COMMENT 'cloudflare only — mirror of CF requireSignedURLs',
    `allowedOrigins`    VARCHAR(1024) DEFAULT NULL COMMENT 'cloudflare only — comma-joined mirror of CF allowedOrigins (Phase 1.5)',
    `uploadStatus`      ENUM('external','pending','processing','ready','error')
                        NOT NULL DEFAULT 'external'
                        COMMENT 'external = pasted reference (Phase 1, no upload lifecycle); pending/processing/ready/error = Phase 1.5 direct-upload lifecycle',
    `errorDetail`       VARCHAR(255)  DEFAULT NULL COMMENT 'CF status.errorReasonText when uploadStatus = error (Phase 1.5)',
    `uploadedAt`        DATETIME      DEFAULT NULL COMMENT 'first observed past pendingupload (Phase 1.5)',
    `lastCheckedAt`      DATETIME      DEFAULT NULL COMMENT 'poll throttle timestamp (Phase 1.5)',
    `sortOrder`         INT           NOT NULL DEFAULT 0,
    `createdByID`       INT           DEFAULT NULL,
    `createdAt`         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`videoID`),
    KEY `idx_hubvid_event_sort` (`eventID`, `sortOrder`),
    KEY `idx_hubvid_status` (`uploadStatus`),
    CONSTRAINT `fk_hubvid_event`   FOREIGN KEY (`eventID`)     REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_hubvid_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Event Team Hub — video grid, external refs in Phase 1 (#386)';


-- =============================================================================
-- Migration 159: Asset Tracker — foundation (#393 scaffold+schema+routing /
--                #395 audit choke-point)
-- =============================================================================
-- Full 13-table schema + seeds, ported verbatim from
-- web/_sql/159_asset_tracker.sql (see that file's header comment for the
-- complete design-notes writeup: pence-money convention, the CONDITION
-- reserved-word rename to conditionState, the siteID+FK rule and its two
-- named exceptions — tblAssetIdentifierTypes (global, mirrors tblRoles) and
-- tblAssetAudit (no FK constraints anywhere, mirrors tblAuditTrail) — the
-- soft (non-FK) typeCode reference from tblAssetIdentifiers to
-- tblAssetIdentifierTypes, and the licenseKey/publicToken audit redaction
-- performed by Portal\Core\AssetRegister::audit()). Tables are placed here
-- (out-of-numeric-order, same convention as the 152-155 blocks above) so
-- their FK targets — tblSites/tblUsers/tblDepts/tblGroups, all created in
-- SECTION 1/2 — are already in scope; seeds follow immediately after so the
-- tblAssetIdentifierTypes row-seed has its own table available to insert
-- into within this same file.

CREATE TABLE IF NOT EXISTS `tblAssetCategories` (
    `categoryID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1,
    `categoryName` VARCHAR(100) NOT NULL,
    `icon`         VARCHAR(50)  DEFAULT NULL COMMENT 'Font Awesome class',
    `sortOrder`    INT          NOT NULL DEFAULT 0,
    `isActive`     TINYINT(1)   NOT NULL DEFAULT 1,
    PRIMARY KEY (`categoryID`),
    KEY `idx_astcat_site` (`siteID`),
    CONSTRAINT `fk_astcat_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker — per-site categories (#393)';

CREATE TABLE IF NOT EXISTS `tblAssetLocations` (
    `locationID`       INT          NOT NULL AUTO_INCREMENT,
    `siteID`           INT          NOT NULL DEFAULT 1,
    `locationName`     VARCHAR(150) NOT NULL,
    `details`          VARCHAR(500) DEFAULT NULL,
    -- 📍 from 180_location_geocoding.sql (#456) — standard location block
    `latitude`         DECIMAL(10,7) DEFAULT NULL,
    `longitude`        DECIMAL(10,7) DEFAULT NULL,
    `what3words`       VARCHAR(100)  DEFAULT NULL COMMENT 'what3words address',
    `geocodedAt`       DATETIME      DEFAULT NULL COMMENT 'When lat/lng last set by the Geocoder (migration 180)',
    `geocodeSource`    VARCHAR(20)   DEFAULT NULL COMMENT 'google, nominatim, manual or w3w',
    `parentLocationID` INT          DEFAULT NULL COMMENT 'Self-FK — nested locations',
    `isActive`         TINYINT(1)   NOT NULL DEFAULT 1,
    PRIMARY KEY (`locationID`),
    KEY `idx_astloc_site` (`siteID`),
    CONSTRAINT `fk_astloc_site`   FOREIGN KEY (`siteID`)           REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_astloc_parent` FOREIGN KEY (`parentLocationID`) REFERENCES `tblAssetLocations`(`locationID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker — per-site storage/deployment locations (#393)';

CREATE TABLE IF NOT EXISTS `tblAssetOrgs` (
    `orgID`         INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `orgName`       VARCHAR(255) NOT NULL,
    `contactName`   VARCHAR(150) DEFAULT NULL,
    `contactEmail`  VARCHAR(255) DEFAULT NULL,
    `contactPhone`  VARCHAR(50)  DEFAULT NULL,
    `agreementRef`  VARCHAR(100) DEFAULT NULL COMMENT 'Loan/hire agreement reference',
    `notes`         TEXT         DEFAULT NULL,
    `isActive`      TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`orgID`),
    KEY `idx_astorg_site_active` (`siteID`, `isActive`),
    CONSTRAINT `fk_astorg_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker — external organisations (owners/lenders/borrowers) (#393)';

CREATE TABLE IF NOT EXISTS `tblAssets` (
    `assetID`             INT           NOT NULL AUTO_INCREMENT,
    `siteID`              INT           NOT NULL DEFAULT 1,
    `assetKind`           ENUM('physical','digital') NOT NULL DEFAULT 'physical'
                          COMMENT 'physical = tangible item; digital = software licence/subscription/domain/etc',
    `name`                VARCHAR(255)  NOT NULL,
    `description`         TEXT          DEFAULT NULL,
    `categoryID`          INT           DEFAULT NULL,
    `locationID`          INT           DEFAULT NULL,
    `manufacturer`        VARCHAR(150)  DEFAULT NULL,
    `model`               VARCHAR(150)  DEFAULT NULL,
    `serialNumber`        VARCHAR(150)  DEFAULT NULL,
    `assetTagCode`        VARCHAR(50)   DEFAULT NULL COMMENT 'Human-readable tag/label code printed on the physical label (labels sub-issue)',
    `features`            TEXT          DEFAULT NULL COMMENT 'Free-text spec/feature notes',
    `conditionState`      ENUM('new','excellent','good','fair','poor','broken') NOT NULL DEFAULT 'good'
                          COMMENT 'CONDITION is a MySQL reserved word — column renamed conditionState',
    `status`              ENUM('in-service','in-repair','on-loan','borrowed','in-storage','retired','disposed','lost','stolen')
                          NOT NULL DEFAULT 'in-service',
    `purchaseDate`        DATE          DEFAULT NULL,
    `purchaseStore`       VARCHAR(255)  DEFAULT NULL,
    `purchaseCostPence`   INT           DEFAULT NULL COMMENT 'Integer minor units — house pence convention (#266)',
    `currency`            CHAR(3)       NOT NULL COMMENT 'ISO 4217 code: the organisation''s currency when the row was made (#966). No default: every writer names it. Empty = none chosen',
    `warrantyExpiry`      DATE          DEFAULT NULL,
    `warrantyDetails`     VARCHAR(500)  DEFAULT NULL,
    `licenseKey`          VARCHAR(500)  DEFAULT NULL
                          COMMENT 'libsodium ciphertext via encrypt_setting() — NEVER plaintext (digital assets only)',
    `licenseSeats`        INT           DEFAULT NULL COMMENT 'Total seats for this licence (digital assets); NULL = not seat-limited',
    `renewalDate`         DATE          DEFAULT NULL COMMENT 'Next subscription/licence renewal due date',
    `accessUrl`           VARCHAR(500)  DEFAULT NULL COMMENT 'Login/admin URL for a digital asset',
    `depreciationMethod`  ENUM('none','straight-line','reducing-balance') NOT NULL DEFAULT 'none',
    `usefulLifeMonths`    INT           DEFAULT NULL,
    `salvageValuePence`   INT           DEFAULT NULL,
    `currentValuePence`   INT           DEFAULT NULL COMMENT 'Last computed/valued book value, in pence',
    `valuationDate`       DATE          DEFAULT NULL,
    `insurerName`             VARCHAR(150)  DEFAULT NULL COMMENT 'Insurance provider name -- 160 (#404)',
    `insurancePolicyNumber`   VARCHAR(100)  DEFAULT NULL COMMENT 'Insurance policy/reference number -- 160 (#404)',
    `insuredValuePence`       INT           DEFAULT NULL COMMENT 'Integer minor units -- house pence convention (#266) -- 160 (#404)',
    `insuranceRenewalDate`    DATE          DEFAULT NULL COMMENT 'Next insurance renewal due date -- feeds the #405 reminder sweep -- 160 (#404)',
    `ownershipTerms`      TEXT          DEFAULT NULL COMMENT 'Free-text ownership/agreement terms (loaned-in items, shared ownership, etc)',
    `isConfidential`      TINYINT(1)    NOT NULL DEFAULT 0 COMMENT 'Hides the item from the public lost-and-found page (#395 access gate)',
    `publicToken`         CHAR(32)      NOT NULL COMMENT '32-char hex token for the public /a/{token} lost-and-found page',
    `publicPageEnabled`   TINYINT(1)    NOT NULL DEFAULT 1,
    `labelSymbology`      ENUM('qr','code128','ean13','ean8','upca','upce','itf14','qr+code128') NOT NULL DEFAULT 'qr'
                          COMMENT 'Preferred symbology for this asset''s printed label (labels sub-issue) — widened for ean8/upce, migration 175 (#423)',
    `parentAssetID`       INT           DEFAULT NULL COMMENT 'Self-FK — bundles/kits/component relationships',
    `createdByID`         INT           DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `createdAt`           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `isDeleted`           TINYINT(1)    NOT NULL DEFAULT 0,
    PRIMARY KEY (`assetID`),
    UNIQUE KEY `uq_asset_public_token` (`publicToken`),
    UNIQUE KEY `uq_asset_tag` (`siteID`, `assetTagCode`),
    KEY `idx_ast_site_status` (`siteID`, `status`),
    KEY `idx_ast_site_cat` (`siteID`, `categoryID`),
    KEY `idx_ast_site_kind` (`siteID`, `assetKind`),
    KEY `idx_ast_serial` (`serialNumber`),
    KEY `idx_ast_parent` (`parentAssetID`),
    CONSTRAINT `fk_asset_site`     FOREIGN KEY (`siteID`)        REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_asset_category` FOREIGN KEY (`categoryID`)    REFERENCES `tblAssetCategories`(`categoryID`) ON DELETE SET NULL,
    CONSTRAINT `fk_asset_location` FOREIGN KEY (`locationID`)    REFERENCES `tblAssetLocations`(`locationID`) ON DELETE SET NULL,
    CONSTRAINT `fk_asset_parent`   FOREIGN KEY (`parentAssetID`) REFERENCES `tblAssets`(`assetID`) ON DELETE SET NULL,
    CONSTRAINT `fk_asset_creator`  FOREIGN KEY (`createdByID`)   REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker — the register itself (#393)';

CREATE TABLE IF NOT EXISTS `tblAssetOwners` (
    `ownerID`                INT        NOT NULL AUTO_INCREMENT,
    `siteID`                 INT        NOT NULL DEFAULT 1,
    `assetID`                INT        NOT NULL,
    `partyType`              ENUM('user','dept','group','org') NOT NULL,
    `userID`                 INT        DEFAULT NULL,
    `deptID`                 INT        DEFAULT NULL,
    `groupID`                INT        DEFAULT NULL,
    `orgID`                  INT        DEFAULT NULL,
    `roleKind`               ENUM('owner','co-owner','custodian','stakeholder') NOT NULL DEFAULT 'owner',
    `sharePercent`           DECIMAL(5,2) DEFAULT NULL COMMENT 'Fractional ownership share, e.g. co-owned equipment',
    `isLendingAuthority`     TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Can approve loans of this asset',
    `isMaintenanceAuthority` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Can approve/log maintenance for this asset',
    `notes`                  VARCHAR(500) DEFAULT NULL,
    PRIMARY KEY (`ownerID`),
    KEY `idx_asto_site` (`siteID`),
    KEY `idx_asto_asset` (`assetID`),
    KEY `idx_asto_party_user` (`partyType`, `userID`),
    KEY `idx_asto_org` (`orgID`),
    CONSTRAINT `fk_asto_site`  FOREIGN KEY (`siteID`)  REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_asto_asset` FOREIGN KEY (`assetID`) REFERENCES `tblAssets`(`assetID`) ON DELETE CASCADE,
    CONSTRAINT `fk_asto_user`  FOREIGN KEY (`userID`)  REFERENCES `tblUsers`(`userID`)  ON DELETE CASCADE,
    CONSTRAINT `fk_asto_dept`  FOREIGN KEY (`deptID`)  REFERENCES `tblDepts`(`deptID`)  ON DELETE CASCADE,
    CONSTRAINT `fk_asto_group` FOREIGN KEY (`groupID`) REFERENCES `tblGroups`(`groupID`) ON DELETE CASCADE,
    CONSTRAINT `fk_asto_org`   FOREIGN KEY (`orgID`)   REFERENCES `tblAssetOrgs`(`orgID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker — ownership/custodianship parties (#393)';

CREATE TABLE IF NOT EXISTS `tblAssetLoans` (
    `loanID`               INT      NOT NULL AUTO_INCREMENT,
    `siteID`               INT      NOT NULL DEFAULT 1,
    `assetID`              INT      NOT NULL,
    `direction`            ENUM('out','in') NOT NULL COMMENT 'out = we lend this asset; in = we borrow someone else''s',
    `counterpartyType`     ENUM('user','org','other') NOT NULL,
    `counterpartyUserID`   INT      DEFAULT NULL,
    `counterpartyOrgID`    INT      DEFAULT NULL,
    `counterpartyName`     VARCHAR(255) DEFAULT NULL COMMENT 'Free-text name when counterpartyType=other',
    `counterpartyContact`  VARCHAR(255) DEFAULT NULL,
    `status`               ENUM('requested','approved','declined','active','returned','cancelled') NOT NULL DEFAULT 'requested',
    `approvedByID`         INT      DEFAULT NULL,
    `approvedAt`           DATETIME DEFAULT NULL,
    `declineReason`        VARCHAR(500) DEFAULT NULL,
    `conditionOut`         ENUM('new','excellent','good','fair','poor','broken') DEFAULT NULL,
    `conditionOutNotes`    VARCHAR(500) DEFAULT NULL,
    `conditionIn`          ENUM('new','excellent','good','fair','poor','broken') DEFAULT NULL,
    `conditionInNotes`     VARCHAR(500) DEFAULT NULL,
    `dateOut`              DATETIME DEFAULT NULL,
    `dueDate`              DATE     DEFAULT NULL,
    `dateIn`               DATETIME DEFAULT NULL,
    `parentLoanID`         INT      DEFAULT NULL COMMENT 'Self-FK — chained swap/renewal loans',
    `requestedByID`        INT      DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `notes`                TEXT     DEFAULT NULL,
    PRIMARY KEY (`loanID`),
    KEY `idx_astln_asset_status` (`assetID`, `status`),
    KEY `idx_astln_site_status_due` (`siteID`, `status`, `dueDate`),
    KEY `idx_astln_cpuser` (`counterpartyUserID`),
    KEY `idx_astln_parent` (`parentLoanID`),
    CONSTRAINT `fk_astln_site`      FOREIGN KEY (`siteID`)              REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_astln_asset`     FOREIGN KEY (`assetID`)             REFERENCES `tblAssets`(`assetID`) ON DELETE CASCADE,
    CONSTRAINT `fk_astln_cpuser`    FOREIGN KEY (`counterpartyUserID`)  REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_astln_cporg`     FOREIGN KEY (`counterpartyOrgID`)   REFERENCES `tblAssetOrgs`(`orgID`) ON DELETE SET NULL,
    CONSTRAINT `fk_astln_approver`  FOREIGN KEY (`approvedByID`)        REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_astln_parent`    FOREIGN KEY (`parentLoanID`)        REFERENCES `tblAssetLoans`(`loanID`) ON DELETE SET NULL,
    CONSTRAINT `fk_astln_requester` FOREIGN KEY (`requestedByID`)       REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker — loan lifecycle, in and out (#393)';

CREATE TABLE IF NOT EXISTS `tblAssetMaintenance` (
    `maintID`            INT          NOT NULL AUTO_INCREMENT,
    `siteID`             INT          NOT NULL DEFAULT 1,
    `assetID`            INT          NOT NULL,
    `maintType`          ENUM('service','repair','inspection','calibration','upgrade','other') NOT NULL DEFAULT 'service',
    `title`              VARCHAR(255) NOT NULL,
    `details`            TEXT         DEFAULT NULL,
    `performedByUserID`  INT          DEFAULT NULL COMMENT 'Portal user who did the work, if any',
    `performedByName`    VARCHAR(255) DEFAULT NULL COMMENT 'Free-text — external contractor/engineer',
    `costPence`          INT          DEFAULT NULL,
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings',
    `performedAt`        DATE         DEFAULT NULL,
    `nextDueDate`        DATE         DEFAULT NULL,
    `status`             ENUM('scheduled','completed','cancelled') NOT NULL DEFAULT 'completed',
    `createdByID`        INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `createdAt`          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`maintID`),
    KEY `idx_astmnt_asset_performed` (`assetID`, `performedAt`),
    KEY `idx_astmnt_site_status_due` (`siteID`, `status`, `nextDueDate`),
    CONSTRAINT `fk_astmnt_site`      FOREIGN KEY (`siteID`)            REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_astmnt_asset`     FOREIGN KEY (`assetID`)           REFERENCES `tblAssets`(`assetID`) ON DELETE CASCADE,
    CONSTRAINT `fk_astmnt_performer` FOREIGN KEY (`performedByUserID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_astmnt_creator`   FOREIGN KEY (`createdByID`)       REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker — maintenance/service history (#393)';

CREATE TABLE IF NOT EXISTS `tblAssetResources` (
    `resourceID`     INT          NOT NULL AUTO_INCREMENT,
    `siteID`         INT          NOT NULL DEFAULT 1,
    `assetID`        INT          NOT NULL,
    `resourceType`   ENUM('manual','guide','video','photo','receipt','ownership-agreement','insurance','legal','other') NOT NULL DEFAULT 'other',
    `title`          VARCHAR(255) NOT NULL,
    `linkUrl`        VARCHAR(500) DEFAULT NULL COMMENT 'External link (mutually exclusive with fileName/filePath in practice)',
    `fileName`       VARCHAR(255) DEFAULT NULL COMMENT 'Original upload filename',
    `filePath`       VARCHAR(255) DEFAULT NULL COMMENT 'Path relative to _uploads/assets/',
    `fileSize`       INT          DEFAULT NULL COMMENT 'Bytes',
    `mimeType`       VARCHAR(100) DEFAULT NULL,
    `isPublic`       TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Visible on the public /a/{token} page when the asset itself is public',
    `uploadedByID`   INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `createdAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`resourceID`),
    KEY `idx_astres_site` (`siteID`),
    KEY `idx_astres_asset_type` (`assetID`, `resourceType`),
    CONSTRAINT `fk_astres_site`     FOREIGN KEY (`siteID`)       REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_astres_asset`    FOREIGN KEY (`assetID`)      REFERENCES `tblAssets`(`assetID`) ON DELETE CASCADE,
    CONSTRAINT `fk_astres_uploader` FOREIGN KEY (`uploadedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker — attached manuals/guides/photos/receipts (#393)';

CREATE TABLE IF NOT EXISTS `tblAssetFoundReports` (
    `reportID`         INT          NOT NULL AUTO_INCREMENT,
    `siteID`           INT          NOT NULL DEFAULT 1,
    `assetID`          INT          NOT NULL,
    `reporterName`     VARCHAR(150) DEFAULT NULL,
    `reporterContact`  VARCHAR(255) DEFAULT NULL,
    `message`          TEXT         DEFAULT NULL,
    `ipHash`           CHAR(64)     DEFAULT NULL COMMENT 'Salted SHA-256 of the reporter''s IP — see AssetRegister::audit()',
    `status`           ENUM('new','actioned','closed') NOT NULL DEFAULT 'new',
    `createdAt`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`reportID`),
    KEY `idx_astfr_asset` (`assetID`),
    KEY `idx_astfr_site_status` (`siteID`, `status`),
    CONSTRAINT `fk_astfr_site`  FOREIGN KEY (`siteID`)  REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_astfr_asset` FOREIGN KEY (`assetID`) REFERENCES `tblAssets`(`assetID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker — public lost-and-found reports (#393)';

CREATE TABLE IF NOT EXISTS `tblAssetIdentifierTypes` (
    `typeID`            INT          NOT NULL AUTO_INCREMENT,
    `typeCode`          VARCHAR(20)  NOT NULL COMMENT 'Short machine code, e.g. GIAI, GTIN, EAN-13',
    `label`             VARCHAR(100) NOT NULL COMMENT 'Human-readable name',
    `category`          ENUM('gs1-key','retail-barcode','carrier','classification','other') NOT NULL,
    `formatRegex`        VARCHAR(255) DEFAULT NULL COMMENT 'Optional format-validation regex (future use)',
    `hasCheckDigit`     TINYINT(1)   NOT NULL DEFAULT 0,
    `checkDigitScheme`  ENUM('none','gs1-mod10','gmn-mod1021') NOT NULL DEFAULT 'none',
    `description`       VARCHAR(500) DEFAULT NULL,
    `sortOrder`         INT          NOT NULL DEFAULT 0,
    `isActive`          TINYINT(1)   NOT NULL DEFAULT 1,
    PRIMARY KEY (`typeID`),
    UNIQUE KEY `uq_ident_typecode` (`typeCode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker — global identifier-scheme vocabulary (#393)';

CREATE TABLE IF NOT EXISTS `tblAssetIdentifiers` (
    `identifierID`  INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `assetID`       INT          NOT NULL,
    `typeCode`      VARCHAR(20)  NOT NULL COMMENT 'Soft reference to tblAssetIdentifierTypes.typeCode — see file header',
    `subScheme`     VARCHAR(30)  DEFAULT NULL COMMENT 'Optional narrower scheme label, e.g. issuing agency',
    `value`         VARCHAR(255) NOT NULL,
    `isPrimary`     TINYINT(1)   NOT NULL DEFAULT 0,
    `isVerified`    TINYINT(1)   NOT NULL DEFAULT 0,
    `verifiedAt`    DATETIME     DEFAULT NULL COMMENT 'Timestamp of the last #415 GEPIR verify-cache lookup for this identifier -- 161 (#415)',
    `verifyNote`    VARCHAR(255) DEFAULT NULL COMMENT 'Human-readable result of the last #415 GEPIR verify-cache lookup -- 161 (#415)',
    `notes`         VARCHAR(500) DEFAULT NULL,
    `createdByID`   INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`identifierID`),
    KEY `idx_astid_site` (`siteID`),
    KEY `idx_astid_asset` (`assetID`),
    KEY `idx_astid_type_value` (`typeCode`, `value`),
    UNIQUE KEY `uq_asset_ident` (`assetID`, `typeCode`, `value`),
    CONSTRAINT `fk_astid_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_astid_asset`   FOREIGN KEY (`assetID`)     REFERENCES `tblAssets`(`assetID`) ON DELETE CASCADE,
    CONSTRAINT `fk_astid_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker — GS1/barcode/RFID identifiers per asset (#393)';

CREATE TABLE IF NOT EXISTS `tblAssetLicenseAssignments` (
    `assignmentID`   INT      NOT NULL AUTO_INCREMENT,
    `siteID`         INT      NOT NULL DEFAULT 1,
    `licenseAssetID` INT      NOT NULL COMMENT 'FK → tblAssets — the digital asset carrying the licence',
    `seatLabel`      VARCHAR(100) DEFAULT NULL,
    `deviceAssetID`  INT      DEFAULT NULL COMMENT 'Optional FK → tblAssets — the physical device this seat is installed on',
    `userID`         INT      DEFAULT NULL,
    `deviceName`     VARCHAR(255) DEFAULT NULL COMMENT 'Free-text device name when no tblAssets row exists for it',
    `status`         ENUM('active','released') NOT NULL DEFAULT 'active',
    `linkedAt`       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `linkedByID`     INT      DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `releasedAt`     DATETIME DEFAULT NULL,
    `releasedByID`   INT      DEFAULT NULL,
    `notes`          VARCHAR(500) DEFAULT NULL,
    PRIMARY KEY (`assignmentID`),
    KEY `idx_astla_site` (`siteID`),
    KEY `idx_astla_license_status` (`licenseAssetID`, `status`),
    KEY `idx_astla_device` (`deviceAssetID`),
    KEY `idx_astla_user` (`userID`),
    CONSTRAINT `fk_astla_site`     FOREIGN KEY (`siteID`)         REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_astla_license`  FOREIGN KEY (`licenseAssetID`) REFERENCES `tblAssets`(`assetID`) ON DELETE CASCADE,
    CONSTRAINT `fk_astla_device`   FOREIGN KEY (`deviceAssetID`)  REFERENCES `tblAssets`(`assetID`) ON DELETE SET NULL,
    CONSTRAINT `fk_astla_user`     FOREIGN KEY (`userID`)         REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_astla_linker`   FOREIGN KEY (`linkedByID`)     REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT,
    CONSTRAINT `fk_astla_releaser` FOREIGN KEY (`releasedByID`)   REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker — licence seat assignment ledger (#393)';

CREATE TABLE IF NOT EXISTS `tblAssetAudit` (
    `auditID`      INT      NOT NULL AUTO_INCREMENT,
    `siteID`       INT      NOT NULL DEFAULT 1,
    `assetID`      INT      NOT NULL COMMENT 'No FK by design — see table comment',
    `entityType`   ENUM('asset','owner','loan','maintenance','resource','identifier','license','label','token','found-report','event-link','stocktake','kiosk') NOT NULL,
    `entityID`     INT      NOT NULL DEFAULT 0 COMMENT '0 when the action has no specific child-row id (e.g. a token scan)',
    `action`       VARCHAR(40) NOT NULL COMMENT 'create/update/delete/scan/approve/decline/... — free-form, not ENUM, so new action verbs never need a migration',
    `changeSet`    JSON     DEFAULT NULL COMMENT '{field:{old,new}} — sensitive fields redacted, see AssetRegister::audit()',
    `meta`         JSON     DEFAULT NULL COMMENT 'Free-form extra context (e.g. loan counterparty, label symbology)',
    `actorType`    ENUM('user','system','public','kiosk') NOT NULL DEFAULT 'user',
    `actorUserID`  INT      DEFAULT NULL COMMENT 'No FK by design — see table comment',
    `apiKeyID`     INT      DEFAULT NULL COMMENT 'tblApiKeys.keyID when the change arrived via bearer API key — no FK by design',
    `ipHash`       CHAR(64) DEFAULT NULL COMMENT 'Salted SHA-256 of the network address each change came from, written on EVERY row by AssetRegister::audit(), signed-in changes included. Kept for ever with the entry (D-187); emptied by an erasure of the actor (#1019, D-164; migration 295)',
    `createdAt`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`auditID`),
    KEY `idx_astaud_asset_created` (`assetID`, `createdAt`),
    KEY `idx_astaud_entity` (`entityType`, `entityID`),
    KEY `idx_astaud_site_created` (`siteID`, `createdAt`),
    KEY `idx_astaud_actor` (`actorUserID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker — audit choke-point, no FKs by design (#395)';

-- Asset Tracker Phase 2 (migration 160 / #404) — three new tables. Placed
-- here (after tblAssets/tblAssetAudit, both already defined above, and
-- after tblEvents/tblUsers/tblSites which are defined much earlier in
-- this file) to keep dependency order intact for a fresh install — see
-- migration 160's own header for the full design notes.
CREATE TABLE IF NOT EXISTS `tblAssetEventAssignments` (
    `assignmentID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`         INT          NOT NULL DEFAULT 1,
    `assetID`        INT          NOT NULL,
    `eventID`        INT          NOT NULL,
    `assignedByID`   INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `assignedFrom`   DATETIME     DEFAULT NULL COMMENT 'NULL = defaults to the event''s own startDateTime',
    `assignedUntil`  DATETIME     DEFAULT NULL COMMENT 'NULL = defaults to the event''s own endDateTime',
    `notes`          VARCHAR(500) DEFAULT NULL,
    `createdAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`assignmentID`),
    UNIQUE KEY `uq_astev_asset_event` (`assetID`, `eventID`),
    KEY `idx_astev_site` (`siteID`),
    KEY `idx_astev_event` (`eventID`),
    KEY `idx_astev_asset` (`assetID`),
    CONSTRAINT `fk_astev_site`  FOREIGN KEY (`siteID`)       REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_astev_asset` FOREIGN KEY (`assetID`)      REFERENCES `tblAssets`(`assetID`) ON DELETE CASCADE,
    CONSTRAINT `fk_astev_event` FOREIGN KEY (`eventID`)      REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE,
    CONSTRAINT `fk_astev_user`  FOREIGN KEY (`assignedByID`) REFERENCES `tblUsers`(`userID`)  ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker Phase 2 — asset-to-event assignments (#404)';

CREATE TABLE IF NOT EXISTS `tblAssetScanLog` (
    `scanID`         INT      NOT NULL AUTO_INCREMENT,
    `siteID`         INT      NOT NULL DEFAULT 1,
    `assetID`        INT      NOT NULL,
    `scanContext`    ENUM('public','internal') NOT NULL DEFAULT 'public'
                     COMMENT 'public = the /a/{token} lost-and-found page; internal = a logged-in manager re-scanning a printed label',
    `actorUserID`    INT      DEFAULT NULL COMMENT 'NULL for anonymous public scans',
    `ipHash`         CHAR(64) DEFAULT NULL COMMENT 'Salted SHA-256 of the scanner''s IP — mirrors tblAssetAudit.ipHash/tblAssetFoundReports.ipHash (migration 159)',
    `userAgentHash`  CHAR(64) DEFAULT NULL COMMENT 'Salted SHA-256 of the scanner''s User-Agent header',
    `createdAt`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`scanID`),
    KEY `idx_astscn_asset_created` (`assetID`, `createdAt`),
    KEY `idx_astscn_site_created` (`siteID`, `createdAt`),
    KEY `idx_astscn_site_context` (`siteID`, `scanContext`, `createdAt`),
    CONSTRAINT `fk_astscn_site`  FOREIGN KEY (`siteID`)  REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_astscn_asset` FOREIGN KEY (`assetID`) REFERENCES `tblAssets`(`assetID`) ON DELETE CASCADE,
    CONSTRAINT `fk_astscn_actor` FOREIGN KEY (`actorUserID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker Phase 2 — barcode/QR scan log (#404)';

CREATE TABLE IF NOT EXISTS `tblAssetReminderLog` (
    `logID`           INT      NOT NULL AUTO_INCREMENT,
    `siteID`          INT      NOT NULL DEFAULT 1,
    `refType`         ENUM('maintenance','warranty','insurance','renewal','loan-overdue') NOT NULL
                      COMMENT 'Which due-date family this reminder was about',
    `refID`           INT      NOT NULL COMMENT 'No FK by design — see table comment. maintID/assetID(warranty|insurance|renewal)/loanID depending on refType',
    `assetID`         INT      NOT NULL COMMENT 'No FK by design — see table comment',
    `dueDate`         DATE     NOT NULL,
    `recipientCount`  INT      NOT NULL DEFAULT 0,
    `sentAt`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`logID`),
    UNIQUE KEY `uq_astrl_ref` (`refType`, `refID`, `dueDate`),
    KEY `idx_astrl_site` (`siteID`),
    KEY `idx_astrl_asset` (`assetID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker Phase 2 — reminder single-shot dedupe log, no FKs by design (#404)';

-- Asset Tracker Phase 3 (migration 161 / #392) — five new tables. Placed
-- here (after every Phase 1/2 Asset Tracker table above, all of which
-- these depend on) to keep dependency order intact for a fresh install —
-- see migration 161's own header for the full design notes.
-- ── `notes` removed from BOTH stocktake tables below by
--    235_drop_dead_stocktake_notes.sql (#708). Migration 161 still declares
--    them, which is correct and must stay: it is the record of what that
--    release created. No version of the portal ever wrote to either column —
--    TWO commands establish that, both quoted in migration 235's own header,
--    and the second is not optional. The searches that LOOK like proof and
--    are not are written up in DEV_NOTES.md, "When the honest write-up is
--    'nothing writes this'". A fresh install
--    never creates them, so migration 235's guard finds nothing to drop on a
--    brand-new database and runs a harmless `SELECT 1`.
CREATE TABLE IF NOT EXISTS `tblAssetStocktakes` (
    `stocktakeID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `label`         VARCHAR(150) NOT NULL,
    `status`        ENUM('open','closed') NOT NULL DEFAULT 'open',
    `locationID`    INT          DEFAULT NULL COMMENT 'NULL = not scoped to a single location',
    `categoryID`    INT          DEFAULT NULL COMMENT 'NULL = not scoped to a single category',
    `startedByID`   INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `startedAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `closedByID`    INT          DEFAULT NULL,
    `closedAt`      DATETIME     DEFAULT NULL,
    PRIMARY KEY (`stocktakeID`),
    KEY `idx_astst_site_status` (`siteID`, `status`),
    CONSTRAINT `fk_astst_site`     FOREIGN KEY (`siteID`)       REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_astst_location` FOREIGN KEY (`locationID`)   REFERENCES `tblAssetLocations`(`locationID`) ON DELETE SET NULL,
    CONSTRAINT `fk_astst_category` FOREIGN KEY (`categoryID`)   REFERENCES `tblAssetCategories`(`categoryID`) ON DELETE SET NULL,
    CONSTRAINT `fk_astst_starter`  FOREIGN KEY (`startedByID`)  REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT,
    CONSTRAINT `fk_astst_closer`   FOREIGN KEY (`closedByID`)   REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker Phase 3 — stocktake/audit-mode runs (#411)';

CREATE TABLE IF NOT EXISTS `tblAssetStocktakeItems` (
    `itemID`          INT          NOT NULL AUTO_INCREMENT,
    `stocktakeID`     INT          NOT NULL,
    `siteID`          INT          NOT NULL DEFAULT 1,
    `assetID`         INT          NOT NULL,
    `verifyStatus`    ENUM('pending','present','missing','moved','unexpected') NOT NULL DEFAULT 'pending',
    `scannedByID`     INT          DEFAULT NULL,
    `scannedAt`       DATETIME     DEFAULT NULL,
    `foundLocationID` INT          DEFAULT NULL COMMENT 'Where the asset was actually scanned, when different from its recorded locationID (verifyStatus=moved)',
    PRIMARY KEY (`itemID`),
    UNIQUE KEY `uq_aststi_stocktake_asset` (`stocktakeID`, `assetID`),
    KEY `idx_aststi_status` (`stocktakeID`, `verifyStatus`),
    KEY `idx_aststi_site` (`siteID`),
    CONSTRAINT `fk_aststi_stocktake` FOREIGN KEY (`stocktakeID`)     REFERENCES `tblAssetStocktakes`(`stocktakeID`) ON DELETE CASCADE,
    CONSTRAINT `fk_aststi_site`      FOREIGN KEY (`siteID`)          REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_aststi_asset`     FOREIGN KEY (`assetID`)         REFERENCES `tblAssets`(`assetID`) ON DELETE CASCADE,
    CONSTRAINT `fk_aststi_scanner`   FOREIGN KEY (`scannedByID`)     REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_aststi_foundloc`  FOREIGN KEY (`foundLocationID`) REFERENCES `tblAssetLocations`(`locationID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker Phase 3 — per-asset stocktake scan results (#411)';

CREATE TABLE IF NOT EXISTS `tblAssetValueHistory` (
    `valueID`            INT      NOT NULL AUTO_INCREMENT,
    `siteID`             INT      NOT NULL DEFAULT 1,
    `assetID`            INT      NOT NULL,
    `valueDate`          DATE     NOT NULL,
    `currentValuePence`  INT      NOT NULL COMMENT 'Integer minor units — house pence convention (#266)',
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings',
    `method`             ENUM('straight-line','reducing-balance','manual') NOT NULL,
    `source`             ENUM('cron','manual') NOT NULL DEFAULT 'cron',
    `recordedByID`       INT      DEFAULT NULL COMMENT 'NULL for a cron-computed row; set for a manual valuation entry',
    `createdAt`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`valueID`),
    UNIQUE KEY `uq_astvh_asset_date` (`assetID`, `valueDate`),
    KEY `idx_astvh_site_date` (`siteID`, `valueDate`),
    CONSTRAINT `fk_astvh_site`     FOREIGN KEY (`siteID`)       REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_astvh_asset`    FOREIGN KEY (`assetID`)      REFERENCES `tblAssets`(`assetID`) ON DELETE CASCADE,
    CONSTRAINT `fk_astvh_recorder` FOREIGN KEY (`recordedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker Phase 3 — depreciation/valuation history (#412)';

CREATE TABLE IF NOT EXISTS `tblAssetKioskTokens` (
    `tokenID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1,
    `label`        VARCHAR(150) NOT NULL COMMENT 'Human-readable name for the physical terminal, e.g. "AV cupboard tablet"',
    `token`        CHAR(32)     NOT NULL COMMENT '32-char hex per-device credential — never displayed again after creation (#414)',
    `isActive`     TINYINT(1)   NOT NULL DEFAULT 1,
    `createdByID`  INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `lastSeenAt`   DATETIME     DEFAULT NULL,
    PRIMARY KEY (`tokenID`),
    UNIQUE KEY `uq_astkt_token` (`token`),
    KEY `idx_astkt_site_active` (`siteID`, `isActive`),
    CONSTRAINT `fk_astkt_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_astkt_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker Phase 3 — registered kiosk terminals (#414)';

CREATE TABLE IF NOT EXISTS `tblAssetKioskPins` (
    `pinID`       INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL DEFAULT 1,
    `userID`      INT          NOT NULL,
    `pinHash`     VARCHAR(255) NOT NULL COMMENT 'Hashed PIN — never plaintext, see table comment',
    `isActive`    TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `lastUsedAt`  DATETIME     DEFAULT NULL,
    PRIMARY KEY (`pinID`),
    UNIQUE KEY `uq_astkp_site_user` (`siteID`, `userID`),
    CONSTRAINT `fk_astkp_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_astkp_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Asset Tracker Phase 3 — per-user kiosk check-in/out PINs (#414)';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'assets.enabled',                     'true',     'true',     0),
    (NULL, 'assets.maxFileSize',                 '10485760', '10485760', 0),
    (NULL, 'assets.public_page_enabled',         'true',     'true',     0),
    (NULL, 'assets.found_report_retention_days', '180',      '180',      0),
    (NULL, 'assets.license_seat_block',          '0',        '0',       0),
    (NULL, 'api.assets.qr.enabled',               'true',     'true',     0),
    -- Migration 160 / #404 seeds below.
    (NULL, 'api.assets.list.enabled',               'true', 'true', 0),
    (NULL, 'api.assets.detail.enabled',             'true', 'true', 0),
    (NULL, 'api.assets.create.enabled',             'true', 'true', 0),
    (NULL, 'api.assets.update.enabled',             'true', 'true', 0),
    (NULL, 'api.assets.delete.enabled',             'true', 'true', 0),
    (NULL, 'assets.cron_token',                     '',     '',     1),
    (NULL, 'assets.reminders_enabled',              '1',    '1',    0),
    (NULL, 'assets.reminder_lead_days_maintenance', '7',    '7',    0),
    (NULL, 'assets.reminder_lead_days_warranty',    '30',   '30',   0),
    (NULL, 'assets.reminder_lead_days_insurance',   '30',   '30',   0),
    (NULL, 'assets.scan_log_retention_days',        '365',  '365',  0),
    -- Migration 161 / #392 Phase 3 seeds below.
    (NULL, 'assets.kiosk_enabled',                  'false', 'false', 0),
    (NULL, 'assets.kiosk_idle_timeout_seconds',     '90',    '90',    0),
    (NULL, 'assets.kiosk_auto_checkout',            'true',  'true',  0),
    (NULL, 'assets.digital_link_enabled',           'true',  'true',  0),
    (NULL, 'assets.gepir_verify_enabled',           'false', 'false', 0),
    (NULL, 'assets.gepir_endpoint',                 '',      '',      0),
    (NULL, 'api.assets.stocktake-scan.enabled',     'true',  'true',  0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoles` (`roleKey`, `roleName`)
    SELECT 'asset_manager', 'Asset Manager'
    WHERE NOT EXISTS (SELECT 1 FROM `tblRoles` WHERE `roleKey` = 'asset_manager');

INSERT INTO `tblAssetIdentifierTypes`
    (`typeCode`, `label`, `category`, `hasCheckDigit`, `checkDigitScheme`, `description`, `sortOrder`) VALUES
    ('GIAI',     'Global Individual Asset Identifier (GIAI)', 'gs1-key',        0, 'none',        'GS1 key purpose-built for identifying individual assets (recommended for assets).', 1),
    ('GRAI',     'Global Returnable Asset Identifier (GRAI)', 'gs1-key',        1, 'gs1-mod10',    'GS1 key for identifying returnable/reusable transport items and assets (recommended for assets).', 2),
    ('GTIN',     'Global Trade Item Number (GTIN)',           'gs1-key',        1, 'gs1-mod10',    'Identifies a trade item/product.', 10),
    ('GLN',      'Global Location Number (GLN)',               'gs1-key',        1, 'gs1-mod10',    'Identifies a physical location or legal entity.', 11),
    ('SSCC',     'Serial Shipping Container Code (SSCC)',     'gs1-key',        1, 'gs1-mod10',    'Identifies a logistics/shipping unit.', 12),
    ('GSRN',     'Global Service Relation Number (GSRN)',     'gs1-key',        1, 'gs1-mod10',    'Identifies a service relationship or recipient.', 13),
    ('GSIN',     'Global Shipment Identification Number (GSIN)', 'gs1-key',     1, 'gs1-mod10',    'Identifies a shipment.', 14),
    ('GINC',     'Global Identification Number for Consignment (GINC)', 'gs1-key', 0, 'none',       'Identifies a consignment for logistics purposes.', 15),
    ('GDTI',     'Global Document Type Identifier (GDTI)',    'gs1-key',        1, 'gs1-mod10',    'Identifies a document type and, optionally, a specific document instance.', 16),
    ('GCN',      'Global Coupon Number (GCN)',                 'gs1-key',        1, 'gs1-mod10',    'Identifies a coupon.', 17),
    ('GMN',      'Global Model Number (GMN)',                 'gs1-key',        1, 'gmn-mod1021',  'Identifies a product model/version for regulatory traceability.', 18),
    ('CPID',     'Component/Part Identifier (CPID)',          'gs1-key',        0, 'none',        'Identifies a component or part.', 19),
    ('EAN-8',    'European Article Number, 8-digit (EAN-8)',  'retail-barcode', 1, 'gs1-mod10',    'Compact retail barcode for small packaging.', 20),
    ('EAN-13',   'European Article Number, 13-digit (EAN-13)', 'retail-barcode', 1, 'gs1-mod10',   'Standard retail barcode.', 21),
    ('UPC-A',    'Universal Product Code, 12-digit (UPC-A)',  'retail-barcode', 1, 'gs1-mod10',    'North American standard retail barcode.', 22),
    ('UPC-E',    'Universal Product Code, compressed (UPC-E)', 'retail-barcode', 1, 'gs1-mod10',   'Space-saving compressed UPC variant for small packaging.', 23),
    ('ITF-14',   'Interleaved 2 of 5, 14-digit (ITF-14)',     'retail-barcode', 1, 'gs1-mod10',    'Carton/case-level shipping barcode.', 24),
    ('EPC',      'Electronic Product Code (EPC)',             'carrier',        0, 'none',        'RFID tag data encoding standard.', 30),
    ('RFID-TID', 'RFID Tag ID (TID)',                          'carrier',        0, 'none',        'The RFID chip''s own factory-programmed unique identifier.', 31),
    ('GPC',      'Global Product Classification (GPC)',       'classification', 0, 'none',        'Product category classification code — not a unique identifier.', 40),
    ('OTHER',    'Other / unlisted scheme',                    'other',          0, 'none',        'Any identifier scheme not covered by the entries above.', 99)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('assets',                    'assets/index.php',            1),
    ('assets/item',               'assets/item.php',             1),
    ('assets/edit',               'assets/edit.php',              1),
    ('assets/save',               'assets/save.php',              1),
    ('assets/delete',             'assets/delete.php',            1),
    ('assets/owners-save',        'assets/owners-save.php',       1),
    ('assets/categories',         'assets/categories.php',        1),
    ('assets/locations',          'assets/locations.php',         1),
    ('assets/orgs',               'assets/orgs.php',              1),
    ('assets/loans',              'assets/loans.php',             1),
    ('assets/loan',               'assets/loan.php',              1),
    ('assets/loan-save',          'assets/loan-save.php',         1),
    ('assets/loan-action',        'assets/loan-action.php',       1),
    ('assets/maintenance',        'assets/maintenance.php',       1),
    ('assets/maintenance-save',   'assets/maintenance-save.php',  1),
    ('assets/resource-save',      'assets/resource-save.php',     1),
    ('assets/resource-download',  'assets/resource-download.php', 1),
    ('assets/license-save',       'assets/license-save.php',      1),
    ('assets/license-action',     'assets/license-action.php',    1),
    ('assets/identifiers-save',   'assets/identifiers-save.php',  1),
    ('assets/labels',             'assets/labels.php',            1),
    ('assets/labels-pdf',         'assets/labels-pdf.php',        1),
    ('assets/found-reports',      'assets/found-reports.php',     1),
    ('assets/found-save',         'assets/found-save.php',        0),
    ('help/assets',               'help/assets.php',              0),
    -- Migration 160 / #404 routes below.
    ('assets/import',             'assets/import.php',            1),
    ('assets/my',                 'assets/my.php',                 1),
    ('assets/value-report',       'assets/value-report.php',       1),
    ('assets/event-assign',       'assets/event-assign.php',       1),
    ('cron/asset-reminders',      'cron/asset-reminders.php',      0),
    -- Migration 161 / #392 Phase 3 routes below.
    ('assets/stocktakes',         'assets/stocktakes.php',         1),
    ('assets/stocktake',          'assets/stocktake.php',          1),
    ('assets/stocktake-save',     'assets/stocktake-save.php',     1),
    ('assets/kit-save',           'assets/kit-save.php',           1),
    ('assets/kiosks',             'assets/kiosks.php',             1),
    ('assets/kiosk-save',         'assets/kiosk-save.php',         1),
    ('assets/kiosk',              'assets/kiosk.php',              0),
    ('assets/kiosk-action',       'assets/kiosk-action.php',       0),
    ('assets/identifier-verify',  'assets/identifier-verify.php',  1),
    ('assets/kiosk-pin',          'assets/kiosk-pin.php',          1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);


-- -----------------------------------------------------------------------------
-- Migration 170: Venue Bookings (#429) — placed out of numeric order, at the
-- end of the table sections, because tblVenues FKs tblAssetOrgs (defined in
-- the Asset Tracker block above) and tblVenueBookings FKs tblEvents/tblUsers
-- (defined far earlier) — all FK targets must already be in scope.
-- -----------------------------------------------------------------------------

-- #############################################################################
-- 🗄️ TABLES
-- #############################################################################

-- -----------------------------------------------------------------------------
-- 🏛️ tblVenues — a rented external building (tenant-side register). Mirror
-- image of Resources (rooms you own) / Assets (things you own): this is a
-- building someone else owns that the site hires. `landlordOrgID` reuses
-- the generic external-org registry `tblAssetOrgs` rather than duplicating
-- it (01-data-model.md §1.1) — the FK target ships in every install
-- regardless of whether the Assets app is enabled. (#429)
--
-- 🔗 #436 FK-deferral note: tblEvents.venueID/roomID (folded inline into
-- tblEvents' CREATE far above) point AT tblVenues/tblVenueRooms below, but
-- their FK constraints (fk_event_venue, fk_event_room) are NOT declared on
-- either table here — they're added only by migration 179's guarded ADD
-- CONSTRAINT blocks on replay, since tblEvents is created thousands of
-- lines before this section and a forward-referencing FK on a fresh
-- install would fail with errno 1824. Same end state either way (upgraded
-- or fresh install).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenues` (
    `venueID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`         INT          NOT NULL DEFAULT 1,
    `venueName`      VARCHAR(255) NOT NULL,
    `landlordOrgID`  INT          DEFAULT NULL COMMENT 'FK → tblAssetOrgs — the landlord organisation (reused external-org registry, see 01-data-model §1.1)',
    `addressLine1`   VARCHAR(255) DEFAULT NULL,
    `addressLine2`   VARCHAR(255) DEFAULT NULL,
    `city`           VARCHAR(100) DEFAULT NULL,
    `region`         VARCHAR(100) DEFAULT NULL COMMENT 'County / state / province',
    `postcode`       VARCHAR(20)  DEFAULT NULL,
    -- 🌍 NO DEFAULT, on purpose (#935, migration 274): it used to default to
    -- 'GB' for every customer. Venues::countryToStore() names the country on
    -- every save (the organisation's own when the box is left empty) and
    -- refuses a save that has none.
    `countryCode`    CHAR(2)      NOT NULL COMMENT 'ISO 3166-1 alpha-2',
    -- 📍 from 180_location_geocoding.sql (#456) — standard location block
    `latitude`       DECIMAL(10,7) DEFAULT NULL,
    `longitude`      DECIMAL(10,7) DEFAULT NULL,
    `what3words`     VARCHAR(100)  DEFAULT NULL COMMENT 'what3words address',
    `geocodedAt`     DATETIME      DEFAULT NULL COMMENT 'When lat/lng last set by the Geocoder (migration 180)',
    `geocodeSource`  VARCHAR(20)   DEFAULT NULL COMMENT 'google, nominatim, manual or w3w',
    -- 🕰️ NO DEFAULT, on purpose (#782, migration 273): it used to default to
    -- "Europe/London" for every customer. Venues::zoneToStore() names the zone
    -- on every save — the organisation's own when the box is left empty — and
    -- Venues::venueTimezone() reads it. The COMMENT below is word for word the
    -- one migration 217 writes, DELIBERATELY: 217 re-writes this column (with
    -- its old London default) whenever the comment differs from its own, and
    -- the installer replays every migration, so a new comment here would make
    -- 217 put the default back on every replay until 273 took it off again.
    `timezone`       VARCHAR(64)  NOT NULL COMMENT 'IANA timezone — booking dates/times are wall-clock LOCAL to the venue (§8.4); the same idea as tblEvents.timezone',
    `caretakerName`  VARCHAR(150) DEFAULT NULL COMMENT 'On-site contact for access/keys, when different from the landlord org contact',
    `caretakerPhone` VARCHAR(50)  DEFAULT NULL,
    `notes`          TEXT         DEFAULT NULL COMMENT 'Access arrangements, parking, alarm codes go in a vault doc NOT here — free operational notes only',
    `isActive`       TINYINT(1)   NOT NULL DEFAULT 1,
    `createdByID`    INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `createdAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`venueID`),
    KEY `idx_ven_site_active` (`siteID`, `isActive`),
    KEY `idx_ven_landlord` (`landlordOrgID`),
    CONSTRAINT `fk_ven_site`     FOREIGN KEY (`siteID`)        REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_ven_landlord` FOREIGN KEY (`landlordOrgID`) REFERENCES `tblAssetOrgs`(`orgID`) ON DELETE SET NULL,
    CONSTRAINT `fk_ven_creator`  FOREIGN KEY (`createdByID`)   REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — rented external buildings (tenant-side register) (#429)';


-- -----------------------------------------------------------------------------
-- 🚪 tblVenueRooms — optional sub-spaces of a venue. Single-space venues
-- (the common case) have zero rows here: `tblVenueBookings.roomID = NULL`
-- means "the whole venue". (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueRooms` (
    `roomID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL DEFAULT 1,
    `venueID`     INT          NOT NULL,
    `roomName`    VARCHAR(150) NOT NULL,
    `description` VARCHAR(500) DEFAULT NULL,
    `capacity`    INT          DEFAULT NULL COMMENT 'Seats/people; NULL = unspecified',
    `sortOrder`   INT          NOT NULL DEFAULT 0,
    `isActive`    TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`roomID`),
    UNIQUE KEY `uq_venrm_venue_name` (`venueID`, `roomName`),
    KEY `idx_venrm_site` (`siteID`),
    CONSTRAINT `fk_venrm_site`  FOREIGN KEY (`siteID`)  REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_venrm_venue` FOREIGN KEY (`venueID`) REFERENCES `tblVenues`(`venueID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — optional sub-spaces/rooms of a venue (#429)';


-- -----------------------------------------------------------------------------
-- ⏰ tblVenueUsageTypes — the configurable "HOURS" vocabulary, per VENUE (a
-- default time window is a property of one building's hire arrangement —
-- 01-data-model §2). `isBookable` is kept in lockstep with `usageKind` by
-- the PHP save choke-point (1 iff usageKind='hire') — never posted by a
-- form directly. (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueUsageTypes` (
    `usageTypeID` INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL DEFAULT 1,
    `venueID`     INT          NOT NULL COMMENT 'Usage types are per-venue — default windows are properties of one building''s hire arrangement (§2)',
    `typeName`    VARCHAR(100) NOT NULL COMMENT 'e.g. Regular Hours / Extended / Extended (All Day) / Custom / Closed - Not Needed / Building Unavailable',
    `usageKind`   ENUM('hire','closed','unavailable') NOT NULL DEFAULT 'hire'
                  COMMENT 'hire = a real hire of the building; closed = we chose not to use it (Closed/Not Needed); unavailable = the landlord/world blocked it (Building Unavailable, road closure). closed vs unavailable render DISTINCTLY on the calendar (brief: two orthogonal non-booking states)',
    `isBookable`  TINYINT(1)   NOT NULL DEFAULT 1 COMMENT 'Convenience flag driving the conflict engine: 1 iff usageKind=hire. Kept in sync by the PHP save choke-point; queries filter on this, display groups on usageKind',
    `sortOrder`   INT          NOT NULL DEFAULT 0,
    `isActive`    TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`usageTypeID`),
    UNIQUE KEY `uq_venut_venue_name` (`venueID`, `typeName`),
    KEY `idx_venut_site` (`siteID`),
    CONSTRAINT `fk_venut_site`  FOREIGN KEY (`siteID`)  REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_venut_venue` FOREIGN KEY (`venueID`) REFERENCES `tblVenues`(`venueID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — per-venue usage-type ("HOURS") vocabulary (#429)';


-- -----------------------------------------------------------------------------
-- 🗓️ tblVenueUsageTypeWindows — EFFECTIVE-DATED default time windows. The
-- resolution rule (Venues::resolveWindow()): the row for usage type U on
-- date D is the one with `usageTypeID=U AND effectiveFrom <= D` having the
-- GREATEST effectiveFrom (ORDER BY effectiveFrom DESC LIMIT 1). Seed rows
-- use 1970-01-01 (= always); a per-year default is effectiveFrom = Jan 1 of
-- that year. Changing a default never rewrites existing bookings — times
-- are denormalised onto the booking row at save time. (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueUsageTypeWindows` (
    `windowID`         INT      NOT NULL AUTO_INCREMENT,
    `siteID`           INT      NOT NULL DEFAULT 1,
    `usageTypeID`      INT      NOT NULL,
    `effectiveFrom`    DATE     NOT NULL COMMENT 'This window applies to bookingDate >= effectiveFrom, until a row with a later effectiveFrom supersedes it. Seed rows use 1970-01-01 (= always). A per-year default is simply effectiveFrom = Jan 1 of that year',
    `defaultStartTime` TIME     DEFAULT NULL COMMENT 'NULL together with defaultEndTime = no default window (Custom => times must be entered; closed/unavailable kinds => no times at all)',
    `defaultEndTime`   TIME     DEFAULT NULL,
    `note`             VARCHAR(255) DEFAULT NULL COMMENT 'e.g. "2026 revised hire terms"',
    `createdByID`      INT      DEFAULT NULL,
    `createdAt`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`windowID`),
    UNIQUE KEY `uq_venutw_type_from` (`usageTypeID`, `effectiveFrom`),
    KEY `idx_venutw_site` (`siteID`),
    CONSTRAINT `fk_venutw_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_venutw_type`    FOREIGN KEY (`usageTypeID`) REFERENCES `tblVenueUsageTypes`(`usageTypeID`) ON DELETE CASCADE,
    CONSTRAINT `fk_venutw_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — effective-dated default TIMES per usage type (defaults change per schedule year) (#429)';


-- -----------------------------------------------------------------------------
-- 🚦 tblVenueStatuses — the configurable booking-status vocabulary, per
-- SITE (the leadership/landlord approval process is organisational, not
-- per-building — 01-data-model §2). `countsAsConfirmed` is THE flag
-- (decision #4): 1 = the hire is agreed/secured. Seeded PHP-side by
-- Venues::seedStatuses() on first /venues access per site — NOT here (see
-- the file header's "no per-site vocabulary" rule). (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueStatuses` (
    `statusID`          INT          NOT NULL AUTO_INCREMENT,
    `siteID`            INT          NOT NULL DEFAULT 1,
    `statusName`        VARCHAR(150) NOT NULL,
    `statusCategory`    ENUM('proposed','agreed','rejected','standing','unavailable') NOT NULL DEFAULT 'proposed'
                        COMMENT 'Coarse grouping for filters/reports/colour fallback. standing = blanket/standing agreement; unavailable = a site that prefers modelling unavailability as a status (seeds do not use it — usageKind covers it)',
    `countsAsConfirmed` TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'THE flag (decision #4): 1 = the hire is agreed/secured — calendar overlay shows it as booked and the "is it booked?" engine treats the slot as safe to plan against',
    `isAvailable`       TINYINT(1)   NOT NULL DEFAULT 1 COMMENT '0 = this status means the slot is known NOT usable by us (rejections, unavailability); 1 = usable or potentially usable (proposed/agreed/standing)',
    `color`             VARCHAR(9)   DEFAULT NULL COMMENT 'Hex colour (#RRGGBB or #RRGGBBAA) for the calendar overlay; NULL = derive from statusCategory (mirrors tblEventCategories.color)',
    `sortOrder`         INT          NOT NULL DEFAULT 0,
    `isActive`          TINYINT(1)   NOT NULL DEFAULT 1,
    `createdAt`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`statusID`),
    UNIQUE KEY `uq_venst_site_name` (`siteID`, `statusName`),
    CONSTRAINT `fk_venst_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — per-site configurable booking-status vocabulary with countsAsConfirmed/isAvailable flags (decision #4) (#429)';


-- -----------------------------------------------------------------------------
-- 📜 tblVenueAgreements — standing/blanket + ad-hoc hire agreements. Thin
-- NEW tables rather than reusing the Assets agreement vault (01-data-model
-- §1.1) — a hire agreement is a first-class business record (term dates,
-- rate, renewal, supersession chain), not a document attachment.
-- `supersededByID` is a self-FK renewal chain (mirrors
-- tblAssetLoans.parentLoanID). (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueAgreements` (
    `agreementID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`           INT          NOT NULL DEFAULT 1,
    `venueID`          INT          NOT NULL,
    `agreementType`    ENUM('standing','ad-hoc') NOT NULL DEFAULT 'standing'
                       COMMENT 'standing = blanket recurring hire (the "Standard Agreement"); ad-hoc = one-off hire contract (e.g. the VBS week letter)',
    `title`            VARCHAR(255) NOT NULL,
    `reference`        VARCHAR(100) DEFAULT NULL COMMENT 'Landlord''s agreement reference (pairs with tblAssetOrgs.agreementRef naming)',
    `termStart`        DATE         DEFAULT NULL,
    `termEnd`          DATE         DEFAULT NULL COMMENT 'NULL = open-ended/rolling',
    `renewalDate`      DATE         DEFAULT NULL COMMENT 'Next renewal/review due date — feeds the reminder sweep (§9)',
    `noticePeriodDays` INT          DEFAULT NULL COMMENT 'Contractual notice period; reminder sweep warns noticePeriodDays before termEnd too',
    `rateAmountPence`  INT          DEFAULT NULL COMMENT 'Integer minor units — house pence convention (#266)',
    `rateUnit`         ENUM('per-booking','per-hour','per-day','per-week','per-month','per-quarter','per-year','fixed-total') DEFAULT NULL,
    `currency`         CHAR(3)      NOT NULL COMMENT 'ISO 4217 code: the organisation''s currency when the row was made (#966). No default: every writer names it. Empty = none chosen',
    `status`           ENUM('draft','active','expired','terminated','superseded') NOT NULL DEFAULT 'draft',
    `supersededByID`   INT          DEFAULT NULL COMMENT 'Self-FK — renewal chain (mirrors tblAssetLoans.parentLoanID pattern)',
    `notes`            TEXT         DEFAULT NULL,
    `createdByID`      INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `createdAt`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`agreementID`),
    KEY `idx_venagr_site_status`  (`siteID`, `status`),
    KEY `idx_venagr_venue_status` (`venueID`, `status`),
    KEY `idx_venagr_renewal`      (`siteID`, `renewalDate`),
    KEY `idx_venagr_termend`      (`siteID`, `termEnd`),
    KEY `idx_venagr_superseded`   (`supersededByID`),
    CONSTRAINT `fk_venagr_site`       FOREIGN KEY (`siteID`)         REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_venagr_venue`      FOREIGN KEY (`venueID`)        REFERENCES `tblVenues`(`venueID`) ON DELETE CASCADE,
    CONSTRAINT `fk_venagr_superseded` FOREIGN KEY (`supersededByID`) REFERENCES `tblVenueAgreements`(`agreementID`) ON DELETE SET NULL,
    CONSTRAINT `fk_venagr_creator`    FOREIGN KEY (`createdByID`)    REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — hire agreements: standing/blanket + ad-hoc, with term/rate/renewal (§1.1) (#429)';


-- -----------------------------------------------------------------------------
-- 📎 tblVenueAgreementFiles — agreement document attachments. Field shape
-- mirrors tblAssetResources so upload/serve code is congruent; storage
-- under _uploads/venues/agreements/. (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueAgreementFiles` (
    `fileID`       INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1,
    `agreementID`  INT          NOT NULL,
    `title`        VARCHAR(255) NOT NULL,
    `fileName`     VARCHAR(255) NOT NULL COMMENT 'Original upload filename',
    `filePath`     VARCHAR(255) NOT NULL COMMENT 'Path relative to _uploads/venues/agreements/',
    `fileSize`     INT          DEFAULT NULL COMMENT 'Bytes',
    `mimeType`     VARCHAR(100) DEFAULT NULL,
    `uploadedByID` INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`fileID`),
    KEY `idx_venagf_site` (`siteID`),
    KEY `idx_venagf_agreement` (`agreementID`),
    CONSTRAINT `fk_venagf_site`      FOREIGN KEY (`siteID`)       REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_venagf_agreement` FOREIGN KEY (`agreementID`)  REFERENCES `tblVenueAgreements`(`agreementID`) ON DELETE CASCADE,
    CONSTRAINT `fk_venagf_uploader`  FOREIGN KEY (`uploadedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — signed agreements/schedules/insurance certs attached to a hire agreement (#429)';


-- -----------------------------------------------------------------------------
-- 🔗 tblVenueBookingGroups — groups linking per-date booking rows: multi-day
-- runs (e.g. a VBS week) and recurring generation batches (e.g. weekly
-- worship). A separate table (rather than a self-FK "anchor" booking)
-- avoids anchor-deletion ambiguity and gives the generator a natural audit
-- target. Generation parameters are stored HERE (not as a query-time RRULE)
-- because every occurrence immediately diverges in real data — see
-- 01-data-model §1.3. (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueBookingGroups` (
    `groupID`     INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL DEFAULT 1,
    `venueID`     INT          NOT NULL,
    `groupType`   ENUM('multi-day','recurring') NOT NULL,
    `label`       VARCHAR(150) DEFAULT NULL COMMENT 'e.g. "VBS week 2025", "2026 weekly worship"',
    `frequency`   ENUM('weekly','fortnightly','monthly','custom') DEFAULT NULL COMMENT 'recurring groups only; NULL for multi-day',
    `intervalVal` INT          DEFAULT NULL COMMENT 'e.g. every 2 weeks (mirrors tblRecurrenceRules.intervalVal)',
    `daysOfWeek`  VARCHAR(20)  DEFAULT NULL COMMENT 'CSV of days 0=Sun..6=Sat — same encoding as tblRecurrenceRules.dayOfWeek',
    `dateFrom`    DATE         DEFAULT NULL COMMENT 'Generation range start (recurring) / run start (multi-day)',
    `dateTo`      DATE         DEFAULT NULL COMMENT 'Generation range end / run end — "extend series" re-runs the generator from dateTo+1',
    `createdByID` INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`groupID`),
    KEY `idx_vengrp_site` (`siteID`),
    KEY `idx_vengrp_venue` (`venueID`),
    CONSTRAINT `fk_vengrp_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_vengrp_venue`   FOREIGN KEY (`venueID`)     REFERENCES `tblVenues`(`venueID`) ON DELETE CASCADE,
    CONSTRAINT `fk_vengrp_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — groups linking per-date booking rows: multi-day runs + recurring generation batches (§1.2/§1.3) (#429)';


-- -----------------------------------------------------------------------------
-- 📅 tblVenueBookings — the core per-date booking rows: ONE ROW PER DAY (no
-- endDate column), linked by groupID for multi-day/recurring runs
-- (01-data-model §1.2). Times are DENORMALISED (resolved from the usage
-- type's effective window at save time) so overlay/conflict queries never
-- join the windows table. No unique key on (venueID, bookingDate) — two
-- rooms or morning+evening hires on one day are legitimate; the
-- generator's duplicate guard is PHP-level. (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueBookings` (
    `bookingID`       INT        NOT NULL AUTO_INCREMENT,
    `siteID`          INT        NOT NULL DEFAULT 1,
    `venueID`         INT        NOT NULL,
    `roomID`          INT        DEFAULT NULL COMMENT 'NULL = the whole venue (single-space venues always NULL, §3.2)',
    `groupID`         INT        DEFAULT NULL COMMENT 'FK → tblVenueBookingGroups; NULL = standalone single-day booking',
    `bookingDate`     DATE       NOT NULL COMMENT 'Venue-LOCAL calendar date (one row per day, §1.2)',
    `usageTypeID`     INT        NOT NULL COMMENT 'The HOURS vocabulary entry; PHP validates it belongs to venueID',
    `startTime`       TIME       DEFAULT NULL COMMENT 'Resolved venue-local start — copied from the usage type''s effective default at save time, overridable. NULL for closed/unavailable kinds and for hire rows still awaiting times',
    `endTime`         TIME       DEFAULT NULL COMMENT 'Resolved venue-local end; PHP enforces endTime > startTime (no cross-midnight rows in v1, see Open Questions)',
    `timesOverridden` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = times were manually set (differ from the usage-type default at save time); lets a "re-apply changed defaults" tool skip manual rows (§3.4)',
    `statusID`        INT        NOT NULL COMMENT 'Per-site status vocabulary row; PHP validates same siteID',
    `notes`           TEXT       DEFAULT NULL COMMENT 'The programme — free text (Communion Service, Fellowship Lunch, VBS, etc). This is the human link to what happens that day',
    `eventID`         INT        DEFAULT NULL COMMENT 'Optional link to the calendar event this hire hosts (mirrors tblServicePlan.eventID)',
    `agreementID`     INT        DEFAULT NULL COMMENT 'Which hire agreement covers this booking; NULL = none recorded (cost may still be set directly)',
    `costPence`       INT        DEFAULT NULL COMMENT 'Integer minor units — house pence convention (#266). NULL = not costed / derive from agreement rate',
    `currency`        CHAR(3)    NOT NULL COMMENT 'ISO 4217 code: the organisation''s currency when the row was made (#966). No default: every writer names it. Empty = none chosen',
    `isDeleted`       TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Soft delete — cancellations are normally a STATUS change; this is for true mistakes',
    `createdByID`     INT        DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `updatedByID`     INT        DEFAULT NULL,
    `createdAt`       DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`       DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`bookingID`),
    KEY `idx_venbk_site_date`  (`siteID`, `bookingDate`),
    KEY `idx_venbk_venue_date` (`venueID`, `bookingDate`),
    KEY `idx_venbk_status`     (`statusID`),
    KEY `idx_venbk_usagetype`  (`usageTypeID`),
    KEY `idx_venbk_group`      (`groupID`),
    KEY `idx_venbk_room`       (`roomID`),
    KEY `idx_venbk_event`      (`eventID`),
    KEY `idx_venbk_agreement`  (`agreementID`),
    CONSTRAINT `fk_venbk_site`      FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_venbk_venue`     FOREIGN KEY (`venueID`)     REFERENCES `tblVenues`(`venueID`) ON DELETE CASCADE,
    CONSTRAINT `fk_venbk_room`      FOREIGN KEY (`roomID`)      REFERENCES `tblVenueRooms`(`roomID`) ON DELETE SET NULL,
    CONSTRAINT `fk_venbk_group`     FOREIGN KEY (`groupID`)     REFERENCES `tblVenueBookingGroups`(`groupID`) ON DELETE SET NULL,
    CONSTRAINT `fk_venbk_usagetype` FOREIGN KEY (`usageTypeID`) REFERENCES `tblVenueUsageTypes`(`usageTypeID`),
    CONSTRAINT `fk_venbk_status`    FOREIGN KEY (`statusID`)    REFERENCES `tblVenueStatuses`(`statusID`),
    CONSTRAINT `fk_venbk_event`     FOREIGN KEY (`eventID`)     REFERENCES `tblEvents`(`eventID`) ON DELETE SET NULL,
    CONSTRAINT `fk_venbk_agreement` FOREIGN KEY (`agreementID`) REFERENCES `tblVenueAgreements`(`agreementID`) ON DELETE SET NULL,
    CONSTRAINT `fk_venbk_creator`   FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT,
    CONSTRAINT `fk_venbk_updater`   FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — one row per venue per date: the hire schedule (§1.2) (#429)';


-- -----------------------------------------------------------------------------
-- 🧾 tblVenueInvoices — payable hire invoices RECEIVED FROM the landlord
-- (money OUT — the church is the tenant). `status` is maintained by the
-- PHP choke-point from SUM(tblVenueInvoicePayments.amountPence) vs
-- amountPence; the paid family can never be spoofed via manual write. A
-- single inline attachment field (invoices are one document). (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueInvoices` (
    `invoiceID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL DEFAULT 1,
    `venueID`     INT          NOT NULL,
    `agreementID` INT          DEFAULT NULL COMMENT 'Agreement this invoice bills under, when known',
    `invoiceRef`  VARCHAR(100) DEFAULT NULL COMMENT 'Landlord''s invoice number (free text — not unique: refs repeat/absent in the wild)',
    `description` VARCHAR(500) DEFAULT NULL,
    `periodStart` DATE         DEFAULT NULL COMMENT 'Billing period covered (e.g. a month of Saturdays)',
    `periodEnd`   DATE         DEFAULT NULL,
    `issueDate`   DATE         NOT NULL,
    `dueDate`     DATE         DEFAULT NULL COMMENT 'Feeds the payment-due reminder sweep (§9)',
    `amountPence` INT          NOT NULL COMMENT 'Integer minor units — house pence convention (#266)',
    `currency`    CHAR(3)      NOT NULL COMMENT 'ISO 4217 code: the organisation''s currency when the row was made (#966). No default: every writer names it. Empty = none chosen',
    `status`      ENUM('pending','part-paid','paid','disputed','cancelled') NOT NULL DEFAULT 'pending'
                  COMMENT 'Maintained by the PHP choke-point from SUM(tblVenueInvoicePayments.amountPence) vs amountPence',
    `paidAt`      DATETIME     DEFAULT NULL COMMENT 'Stamped when status flips to paid',
    `fileName`    VARCHAR(255) DEFAULT NULL COMMENT 'Scanned/PDF invoice — single attachment inline (invoices are one document)',
    `filePath`    VARCHAR(255) DEFAULT NULL COMMENT 'Path relative to _uploads/venues/invoices/',
    `fileSize`    INT          DEFAULT NULL,
    `mimeType`    VARCHAR(100) DEFAULT NULL,
    `notes`       TEXT         DEFAULT NULL,
    `createdByID` INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`invoiceID`),
    KEY `idx_veninv_site_status_due` (`siteID`, `status`, `dueDate`),
    KEY `idx_veninv_venue` (`venueID`),
    KEY `idx_veninv_agreement` (`agreementID`),
    CONSTRAINT `fk_veninv_site`      FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_veninv_venue`     FOREIGN KEY (`venueID`)     REFERENCES `tblVenues`(`venueID`) ON DELETE CASCADE,
    CONSTRAINT `fk_veninv_agreement` FOREIGN KEY (`agreementID`) REFERENCES `tblVenueAgreements`(`agreementID`) ON DELETE SET NULL,
    CONSTRAINT `fk_veninv_creator`   FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — payable hire invoices received from the landlord (§1.4) (#429)';


-- -----------------------------------------------------------------------------
-- 🔢 tblVenueInvoiceLines — which bookings an invoice covers (a monthly
-- invoice covers several Saturdays). Answers "cost per booking AND per
-- agreement" alongside tblVenueBookings.costPence and
-- tblVenueAgreements.rateAmountPence. (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueInvoiceLines` (
    `lineID`      INT      NOT NULL AUTO_INCREMENT,
    `siteID`      INT      NOT NULL DEFAULT 1,
    `invoiceID`   INT      NOT NULL,
    `bookingID`   INT      NOT NULL,
    `amountPence` INT      DEFAULT NULL COMMENT 'Portion of the invoice attributable to this booking; NULL = unallocated (invoice total stands alone)',
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings',
    `createdAt`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`lineID`),
    UNIQUE KEY `uq_venil_invoice_booking` (`invoiceID`, `bookingID`),
    KEY `idx_venil_site` (`siteID`),
    KEY `idx_venil_booking` (`bookingID`),
    CONSTRAINT `fk_venil_site`    FOREIGN KEY (`siteID`)    REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_venil_invoice` FOREIGN KEY (`invoiceID`) REFERENCES `tblVenueInvoices`(`invoiceID`) ON DELETE CASCADE,
    CONSTRAINT `fk_venil_booking` FOREIGN KEY (`bookingID`) REFERENCES `tblVenueBookings`(`bookingID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — invoice-booking allocation (a monthly invoice covers several Saturdays) (#429)';


-- -----------------------------------------------------------------------------
-- 💷 tblVenueInvoicePayments — money-out records against a hire invoice.
-- Modelled on tblExpenseClaimPayments (partial payments). PURE OUTGOING
-- LEDGER: per 01b-review-resolutions.md Q3 this table carries NO
-- portalPaymentID column/index/FK and is NEVER bridged to the inbound
-- card-processor ledger Payments.php drives (Stripe/PayPal) — recording
-- what the church paid a landlord is entirely manual/offline by design. (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueInvoicePayments` (
    `payID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1,
    `invoiceID`    INT          NOT NULL,
    `paidDate`     DATE         NOT NULL,
    `amountPence`  INT          NOT NULL COMMENT 'Integer minor units — house pence convention (#266); partial payments allowed',
    `currency` CHAR(3) NOT NULL DEFAULT '' COMMENT 'ISO 4217 code of this row''s money (D-139, #966). Empty = not recorded (an older row): an administrator labels such rows on Organisation settings',
    `method`       ENUM('bank-transfer','standing-order','cash','cheque','card','online','other') NOT NULL DEFAULT 'bank-transfer',
    `reference`    VARCHAR(100) DEFAULT NULL COMMENT 'Bank ref / cheque number',
    `notes`        VARCHAR(500) DEFAULT NULL,
    `recordedByID` INT          DEFAULT NULL COMMENT 'Empty once this person has asked to be forgotten. The record is kept; only the name is removed.',
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`payID`),
    KEY `idx_venip_invoice` (`invoiceID`),
    KEY `idx_venip_site_date` (`siteID`, `paidDate`),
    CONSTRAINT `fk_venip_site`     FOREIGN KEY (`siteID`)       REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_venip_invoice`  FOREIGN KEY (`invoiceID`)    REFERENCES `tblVenueInvoices`(`invoiceID`) ON DELETE CASCADE,
    CONSTRAINT `fk_venip_recorder` FOREIGN KEY (`recordedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — payments recorded against hire invoices (pure outgoing ledger, no card-rail bridge) (#429)';


-- -----------------------------------------------------------------------------
-- 📥 tblVenueImportBatches — Excel/CSV import wizard staging (batch state).
-- Mirrors the tblBankImports staging precedent (migration 152) with wizard
-- state (`status`/`vocabMap`) added. `fileHash` is a soft duplicate-import
-- warning only — NOT unique (a legitimately abandoned batch may be
-- re-uploaded). (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueImportBatches` (
    `batchID`       INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL DEFAULT 1,
    `venueID`       INT          NOT NULL,
    `fileName`      VARCHAR(255) NOT NULL COMMENT 'Original client filename (basename only, display)',
    `fileHash`      CHAR(64)     NOT NULL COMMENT 'SHA-256 of raw upload bytes — duplicate-import warning (PHP-level soft guard, NOT unique: an abandoned batch may be legitimately re-uploaded)',
    `sourceKind`    ENUM('xlsx','csv') NOT NULL DEFAULT 'xlsx',
    `status`        ENUM('uploaded','mapping','committed','abandoned') NOT NULL DEFAULT 'uploaded',
    `sheetCount`    INT          NOT NULL DEFAULT 0,
    `rowCount`      INT          NOT NULL DEFAULT 0 COMMENT 'Data rows staged (immutable parse snapshot)',
    `importedCount` INT          NOT NULL DEFAULT 0,
    `skippedCount`  INT          NOT NULL DEFAULT 0,
    `vocabMap`      JSON         DEFAULT NULL COMMENT 'Wizard state: {"hours":{"<raw>":{"usageTypeID":n|"create":{...}}},"status":{"<raw>":{"statusID":n|"create":{...}}},"backingData":{...}} — unknown vocab surfaced here for map-or-create (§11.6)',
    `createdByID`   INT          DEFAULT NULL,
    `createdAt`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `committedAt`   DATETIME     DEFAULT NULL,
    PRIMARY KEY (`batchID`),
    KEY `idx_venimb_site_status` (`siteID`, `status`),
    KEY `idx_venimb_venue` (`venueID`),
    KEY `idx_venimb_hash` (`siteID`, `fileHash`),
    CONSTRAINT `fk_venimb_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_venimb_venue`   FOREIGN KEY (`venueID`)     REFERENCES `tblVenues`(`venueID`) ON DELETE CASCADE,
    CONSTRAINT `fk_venimb_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — Excel/CSV import wizard batches (staging precedent: tblBankImports) (#429)';


-- -----------------------------------------------------------------------------
-- 📄 tblVenueImportRows — staged import rows: raw cells + parse results +
-- vocab-mapping state, one row per source spreadsheet row. `stateNote`
-- carries human-readable parse/mapping diagnostics (e.g. "times missing",
-- "sheet-year mismatch"). `importedBookingID` traces a committed row to
-- the booking it became. (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueImportRows` (
    `rowID`             INT          NOT NULL AUTO_INCREMENT,
    `batchID`           INT          NOT NULL,
    `siteID`            INT          NOT NULL DEFAULT 1,
    `sheetName`         VARCHAR(100) DEFAULT NULL,
    `sheetYear`         INT          DEFAULT NULL COMMENT 'Parsed 4-digit year from the sheet name (one sheet per year); NULL for CSV',
    `rowNum`            INT          NOT NULL COMMENT 'Source row number within the sheet (1-based, for error reporting)',
    `rawDate`           VARCHAR(50)  DEFAULT NULL COMMENT 'Cell as found: Excel serial or text',
    `parsedDate`        DATE         DEFAULT NULL,
    `rawHours`          VARCHAR(150) DEFAULT NULL,
    `rawTimes`          VARCHAR(100) DEFAULT NULL,
    `rawStatus`         VARCHAR(150) DEFAULT NULL,
    `rawNotes`          TEXT         DEFAULT NULL,
    `parsedStartTime`   TIME         DEFAULT NULL,
    `parsedEndTime`     TIME         DEFAULT NULL,
    `mappedUsageTypeID` INT          DEFAULT NULL,
    `mappedStatusID`    INT          DEFAULT NULL,
    `rowState`          ENUM('pending','ready','imported','skipped','error') NOT NULL DEFAULT 'pending',
    `stateNote`         VARCHAR(255) DEFAULT NULL COMMENT 'e.g. "times missing", "unmapped STATUS", "implausible date (1904 system?)", "sheet-year mismatch"',
    `importedBookingID` INT          DEFAULT NULL COMMENT 'Traceability: the tblVenueBookings row this staged row became',
    `createdAt`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`rowID`),
    KEY `idx_venimr_batch_state` (`batchID`, `rowState`),
    KEY `idx_venimr_site` (`siteID`),
    KEY `idx_venimr_booking` (`importedBookingID`),
    CONSTRAINT `fk_venimr_batch`     FOREIGN KEY (`batchID`)           REFERENCES `tblVenueImportBatches`(`batchID`) ON DELETE CASCADE,
    CONSTRAINT `fk_venimr_site`      FOREIGN KEY (`siteID`)            REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_venimr_usagetype` FOREIGN KEY (`mappedUsageTypeID`) REFERENCES `tblVenueUsageTypes`(`usageTypeID`) ON DELETE SET NULL,
    CONSTRAINT `fk_venimr_status`    FOREIGN KEY (`mappedStatusID`)    REFERENCES `tblVenueStatuses`(`statusID`) ON DELETE SET NULL,
    CONSTRAINT `fk_venimr_booking`   FOREIGN KEY (`importedBookingID`) REFERENCES `tblVenueBookings`(`bookingID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — staged import rows: raw cells + parse results + mapping state (#429)';


-- -----------------------------------------------------------------------------
-- 🔔 tblVenueReminderLog — reminder single-shot dedupe. Mirrors
-- tblAssetReminderLog exactly in shape and philosophy: NO FKs by design
-- (the log must survive row deletion of the thing it reminded about).
-- `(refType, refID, dueDate)` is the dedupe key, so a re-scheduled date
-- legitimately re-reminds while a same-day re-run no-ops. (#429)
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblVenueReminderLog` (
    `logID`          INT      NOT NULL AUTO_INCREMENT,
    `siteID`         INT      NOT NULL DEFAULT 1,
    `refType`        ENUM('booking-unagreed','agreement-renewal','invoice-due') NOT NULL
                     COMMENT 'Which due-date family this reminder was about (§9)',
    `refID`          INT      NOT NULL COMMENT 'No FK by design (log must survive row deletion — see tblAssetReminderLog). bookingID / agreementID / invoiceID depending on refType',
    `dueDate`        DATE     NOT NULL COMMENT 'bookingDate / renewalDate-or-termEnd / invoice dueDate — part of the dedupe key so a re-scheduled date re-reminds',
    `recipientCount` INT      NOT NULL DEFAULT 0,
    `sentAt`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`logID`),
    UNIQUE KEY `uq_venrl_ref` (`refType`, `refID`, `dueDate`),
    KEY `idx_venrl_site` (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Venue Bookings — reminder single-shot dedupe log, no FKs by design (#429)';


-- #############################################################################
-- ⚙️ SETTINGS SEED
-- #############################################################################

-- -----------------------------------------------------------------------------
-- venues.enabled seeds '0' (opt-in, matches resources.enabled/
-- service_plans.enabled precedent) — the #255 lesson: this flag row MUST
-- be seeded or registering the app at /admin/apps silently 403s it
-- forever. venues.cron_token seeds empty + isSensitive=1 (the cron is
-- inert until an admin sets a token, migration-160 precedent). The two
-- api.venues.*.enabled flags gate the ApiRouter convention-path handlers
-- (_apps/venues/api/{check,availability}.php) — nothing for these is
-- registered in tblRoutes (ApiRouter ignores tblRoutes for api/* paths).
-- -----------------------------------------------------------------------------
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'venues.enabled',                  '1',        '1',        0),
    -- venues.currency is no longer seeded (#966): see `org.currency`.
    (NULL, 'venues.maxFileSize',              '10485760', '10485760', 0),
    (NULL, 'venues.unagreed_lead_days',       '21',       '21',       0),
    (NULL, 'venues.renewal_lead_days',        '60',       '60',       0),
    (NULL, 'venues.invoice_due_lead_days',    '7',        '7',        0),
    (NULL, 'venues.reminders_enabled',        '1',        '1',        0),
    (NULL, 'venues.reminder_roles',           '',         '',         0),
    (NULL, 'venues.cron_token',               '',         '',         1),
    (NULL, 'venues.calendar_default_venue',   '0',        '0',        0),
    (NULL, 'api.venues.check.enabled',        'true',     'true',     0),
    (NULL, 'api.venues.availability.enabled', 'true',     'true',     0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);


-- #############################################################################
-- 🏷️ ROLE SEED
-- #############################################################################

-- -----------------------------------------------------------------------------
-- Venue Manager. WHERE NOT EXISTS idiom (matches migration 159's
-- asset_manager seed) since tblRoles has no meaningful column for
-- ON DUPLICATE KEY UPDATE to touch.
-- -----------------------------------------------------------------------------
INSERT INTO `tblRoles` (`roleKey`, `roleName`)
    SELECT 'venue_manager', 'Venue Manager'
    WHERE NOT EXISTS (SELECT 1 FROM `tblRoles` WHERE `roleKey` = 'venue_manager');


-- #############################################################################
-- 🗺️ ROUTES SEED
-- #############################################################################

-- -----------------------------------------------------------------------------
-- 26 rows. Every targetFile below ships as a REAL handler in this same PR
-- (no stubs — 02b-review-resolutions.md disposition 10). `cron/venue-
-- reminders` and `help/venues` seed isProtected=0 (public — the cron
-- checks its own token; help/assets precedent for the public help route).
-- NOTHING for api/venues/* is registered here — ApiRouter ignores
-- tblRoutes for api/* paths (the #372 dead-route lesson); those two
-- endpoints are gated solely by the api.venues.*.enabled flags above.
-- -----------------------------------------------------------------------------
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('venues',                       'venues/index.php',                1),
    ('venues/venue',                 'venues/venue.php',                1),
    ('venues/manage',                'venues/manage.php',               1),
    ('venues/venue-save',            'venues/venue-save.php',           1),
    ('venues/rooms',                 'venues/rooms.php',                1),
    ('venues/usage-types',           'venues/usage-types.php',          1),
    ('venues/statuses',              'venues/statuses.php',             1),
    ('venues/booking',               'venues/booking.php',              1),
    ('venues/booking-save',          'venues/booking-save.php',         1),
    ('venues/generate',              'venues/generate.php',             1),
    ('venues/import',                'venues/import.php',               1),
    ('venues/agreements',            'venues/agreements.php',           1),
    ('venues/agreement-save',        'venues/agreement-save.php',       1),
    ('venues/agreement-files',       'venues/agreement-files.php',      1),
    ('venues/agreement-download',    'venues/agreement-download.php',   1),
    ('venues/invoices',              'venues/invoices.php',             1),
    ('venues/invoice',               'venues/invoice.php',              1),
    ('venues/invoice-save',          'venues/invoice-save.php',         1),
    ('venues/invoice-payment-save',  'venues/invoice-payment-save.php', 1),
    ('venues/invoice-download',      'venues/invoice-download.php',     1),
    ('venues/invoice-pdf',           'venues/invoice-pdf.php',          1),
    ('venues/export',                'venues/export.php',               1),
    ('venues/schedule-pdf',          'venues/schedule-pdf.php',         1),
    ('venues/settings',              'venues/settings.php',             1),
    ('cron/venue-reminders',         'cron/venue-reminders.php',        0),
    ('help/venues',                  'help/venues.php',                 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- #############################################################################
-- SECTION 7B: MARK MIGRATIONS 082-083 + 090-145 AS EXECUTED (#364 / #194)
-- (082/083 seed data was already ported above but their filenames were never
--  added to the SECTION 7 block; 090-145 are the post-0.9.0 migrations.)
-- #############################################################################

INSERT INTO `tblMigrations` (`filename`) VALUES ('082_tour_playback.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('083_settings_subpages.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('090_livestream.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('091_recordings.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('092_zoom.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('093_newsletter.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('094_giving.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('095_sms.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('096_projects.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('097_payments.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('098_transcription.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('099_translation.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('100_ai_assist.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('101_gdpr_erasure.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('102_photos.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('103_offsite_sync.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('104_dr_runbook_route.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('105_error_monitoring.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('106_api_write_crud.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('107_offline_queue.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('108_product_brand_layer.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('109_pr297_deferred_followups.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('110_easy_wins_bundle.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('111_cop_easy_wins.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('112_events_calendar_easy_wins.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('113_per_event_documents.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('114_event_coordinator_role.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('115_volunteer_resource_portal.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('116_multi_day_attendance_grid.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('117_event_crews.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('118_event_jobs.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('119_event_broadcast.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('120_event_multiple_orgs.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('121_event_rsvp_tokens.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('122_event_reminders.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('123_event_public_landing.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('124_event_registrations.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('125_dbs_safeguarding.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('126_event_auto_build.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('127_embeddable_widgets.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('128_event_occurrence_overrides.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('129_external_calendar_feeds.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('130_anonymous_attendance.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('131_decision_moments.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('132_salvation_cards.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('133_livestream_analytics.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('134_denominational_reports.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('135_song_library.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('136_kid_checkin.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('137_worship_service_plans.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('138_worship_present_state.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('139_worship_phase3.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('140_host_console.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('141_api_keys.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('142_discipleship_pathways.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('143_cop_live_chat.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('144_host_push_prompts.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('145_noticeboard.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('146_noticeboard_help_route.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('147_api_v1_write_surface.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('148_prayer_chain_residuals.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('149_noticeboard_upload.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('150_offering_count_sessions.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('151_giving_pledge_campaigns.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('152_bank_reconciliation.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('153_discipleship_progress.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('154_service_plan_messages.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('155_event_team_hub.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('156_event_team_hub_upload.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('157_eventhub_api.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('158_worship_api_route_cleanup.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('159_asset_tracker.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('160_asset_tracker_phase2.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('161_asset_tracker_phase3.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('162_asset_kiosk_pin.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('163_tours_api_route_fix.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('164_kids_care_prayer_gap_fixes.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('165_widen_totp_secret.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('166_webhook_retry.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('167_paypal_checkout.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('170_venue_bookings.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 171_user_reminders.sql ──────────────────────────────────────────────
-- 🔔 tblUserReminderLog — generic single-shot reminder dedupe log. Mirrors
-- tblAssetReminderLog/tblVenueReminderLog exactly in shape and philosophy:
-- NO FKs by design (the log must survive row deletion of whatever it
-- reminded about). `(refType, refID, dueDate)` is the dedupe key. `refType`
-- is VARCHAR (not ENUM) so a future family (e.g. dbs-expiry) can reuse this
-- same table with zero DDL — today's only writer is milestone-digest
-- (refID = siteID). (#439)
CREATE TABLE IF NOT EXISTS `tblUserReminderLog` (
    `logID`          INT      NOT NULL AUTO_INCREMENT,
    `siteID`         INT      NOT NULL COMMENT 'Attribution only — no FK by design, see table header',
    `refType`        VARCHAR(30) NOT NULL COMMENT 'Today: milestone-digest. Reserved for future single-shot families (e.g. dbs-expiry) so they need zero DDL to join',
    `refID`          INT      NOT NULL COMMENT 'No FK by design (log must survive row deletion). For milestone-digest: the siteID',
    `dueDate`        DATE     NOT NULL COMMENT 'Digest date — part of the dedupe key so each day re-fires',
    `recipientCount` INT      NOT NULL DEFAULT 0,
    `sentAt`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`logID`),
    UNIQUE KEY `uq_usrrem_ref` (`refType`, `refID`, `dueDate`),
    KEY `idx_usrrem_site` (`siteID`, `sentAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='User reminders — generic single-shot dedupe log, no FKs by design (#439)';

-- ⚙️ Settings seed — user_reminders.cron_token empty + isSensitive=1 (the
-- endpoint is inert until an admin sets a token, same pattern as
-- assets.cron_token/venues.cron_token). rota.reminder_days_before and
-- milestones.digest_recipients already exist (migrations 074/076) and are
-- deliberately NOT re-seeded here.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'user_reminders.cron_token',    '', '',  1),
    (NULL, 'user_reminders.enabled',       '1', '1', 0),
    (NULL, 'tasks.reminders_enabled',      '1', '1', 0),
    (NULL, 'tasks.reminder_lookback_days', '7', '7', 0),
    (NULL, 'rota.reminders_enabled',       '1', '1', 0),
    (NULL, 'milestones.digest_enabled',    '1', '1', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- 🗺️ Route seed — isProtected=0 (public but token-gated), matching
-- cron/asset-reminders / cron/venue-reminders.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('cron/user-reminders', 'cron/user-reminders.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('171_user_reminders.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 172_giving_bulk_statements.sql (gap #4, #440) — actual table,
-- settings, and route seeds are folded above (see the "from
-- 172_giving_bulk_statements.sql" banner near tblGivingEntry); nothing
-- further to fold here except this migration's own self-record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('172_giving_bulk_statements.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 173_worship_runsheet_link.sql ────────────────────────────────────────
-- 🎶🔗 Gap #6 additive bridge (#442) — tblServicePlans.runSheetPlanID
-- (nullable, UNIQUE, FK ON DELETE SET NULL -> tblServicePlan.planID) is
-- folded inline into the tblServicePlans CREATE above (column after
-- eventID, UNIQUE KEY uq_plans_runsheet beside uq_plan_display_token,
-- CONSTRAINT fk_plans_runsheet after fk_plan_creator) and the
-- worship/plan/link route is folded into the worship routes INSERT above
-- (migrations 137-144 block) — nothing further to fold here except this
-- migration's own self-record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('173_worship_runsheet_link.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 174_workflow_engine.sql ─────────────────────────────────────────────
-- 🔄 Workflow Execution Engine + Generic Approvals Inbox (#443). The four
-- additive tblWorkflowInstances columns + idx_wfi_site_status + the
-- tblWorkflowActions 'commented' enum value are already folded inline into
-- their CREATE TABLE blocks above (SECTION with "migration 034"). This block
-- carries only the seeds: the announcement_approver role, the
-- announcement_publish reference-consumer definition + its single step, the
-- 8 settings keys, and the 4 routes.
INSERT INTO `tblRoles` (`roleKey`, `roleName`)
    SELECT 'announcement_approver', 'Announcement Approver'
    WHERE NOT EXISTS (SELECT 1 FROM `tblRoles` WHERE `roleKey` = 'announcement_approver');

INSERT INTO `tblWorkflows` (`siteID`, `workflowName`, `workflowKey`, `description`)
VALUES (1, 'Announcement Publish Approval', 'announcement_publish', 'Approve an announcement before it publishes to the whole site')
ON DUPLICATE KEY UPDATE `workflowName` = VALUES(`workflowName`);

INSERT INTO `tblWorkflowSteps` (`workflowID`, `stepOrder`, `stepName`, `stepType`, `assigneeType`, `assigneeValue`, `autoAction`, `timeoutHours`)
    SELECT w.workflowID, 1, 'Approve publication', 'approval', 'role', 'announcement_approver', NULL, 72
    FROM `tblWorkflows` w
    WHERE NOT EXISTS (
        SELECT 1 FROM `tblWorkflowSteps` s
        WHERE s.workflowID = w.workflowID AND s.stepOrder = 1
    )
    AND w.workflowKey = 'announcement_publish' AND w.siteID = 1;

-- ⚙️ Settings seed — workflows.cron_token empty + isSensitive=1 (the sweep
-- endpoint is inert until an admin sets a token); workflows.announcements.
-- enabled default OFF (manual publish path stays unchanged until a site
-- opts in); approvals.enabled default ON (nav-discoverable inbox).
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'workflows.cron_token',            '',                  '',                  1),
    (NULL, 'workflows.enabled',               '1',                 '1',                 0),
    (NULL, 'workflows.notify_email',          '1',                 '1',                 0),
    (NULL, 'workflows.admin_override',        '1',                 '1',                 0),
    (NULL, 'workflows.announcements.enabled', 'false',             'false',             0),
    (NULL, 'approvals.enabled',               'true',              'true',              0),
    (NULL, 'approvals.displayName',           'Approvals',         'Approvals',         0),
    (NULL, 'approvals.displayIcon',           'fa-solid fa-stamp', 'fa-solid fa-stamp', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- 🗺️ Route seed — approvals/* + admin/workflows/step-delete isProtected=1
-- (session/admin gated); cron/workflow-timeouts isProtected=0 (public but
-- token-gated), matching cron/user-reminders above.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('approvals',                   'approvals/index.php',             1),
    ('approvals/act',               'approvals/act.php',               1),
    ('admin/workflows/step-delete', 'admin/workflows/step-delete.php', 1),
    ('cron/workflow-timeouts',      'cron/workflow-timeouts.php',      0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('174_workflow_engine.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 175_upce_barcode.sql ────────────────────────────────────────────────
-- 🟧 UPC-E barcode symbology for the Asset Tracker (#423). The
-- tblAssets.labelSymbology ENUM widen ('ean8' + 'upce') is already folded
-- inline into the CREATE TABLE block above — nothing further to fold here
-- except this migration's own self-record. (Barcode::encodeUpce()/
-- AssetRegister::LABEL_SYMBOLOGIES etc. are PHP-only changes — no schema
-- impact beyond that one column.)
INSERT INTO `tblMigrations` (`filename`) VALUES ('175_upce_barcode.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 176_ms365_shared_mailbox.sql (#234) ─────────────────────────────────
-- MS365 Graph email via a shared mailbox. The tblEmailLog table itself is
-- already folded inline above (next to tblErrors, both being platform log
-- tables). This block carries only the seeds: the 5 settings keys and the
-- 1 route for the new admin save handler.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'mail.ms365.sharedMailbox',     '',     '',     0),
    (NULL, 'mail.ms365.sharedMailboxName', '',     '',     0),
    (NULL, 'mail.ms365.saveToSentItems',   'true', 'true', 0),
    (NULL, 'mail.fallbackProvider',        '',     '',     0),
    (NULL, 'mail.log.retentionDays',       '90',   '90',   0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/ms365-mail-save', 'admin/integrations/ms365-mail-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- #1042 (migration 294): where the "may a Microsoft or Google sign-in make a
-- new account" choice is saved, from the Integrations page.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/sso-accounts-save', 'admin/integrations/sso-accounts-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('176_ms365_shared_mailbox.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 177_web_push_sender.sql ─────────────────────────────────────────────
-- 🔔🔐 Web Push sender (#322) — VAPID ES256 + RFC 8291 aes128gcm. The three
-- additive tblPushSubscriptions columns (failCount/lastFailureAt/
-- lastHttpStatus) are already folded inline into that CREATE TABLE block
-- above (SECTION "from 111_cop_easy_wins.sql"). This block carries only the
-- seeds: the ApiRouter gating flags for the relocated push/api handlers,
-- TTL/auto-notify/cron-token/SSRF-allowlist settings, and the admin +
-- cron routes. `push.vapidPublicKey`/`push.vapidPrivateKey`/`push.contact`/
-- `push.enabled` already exist (111_cop_easy_wins.sql, seeded empty above)
-- and are deliberately NOT re-seeded here. Migration renumbered 175→177
-- (175 taken by 175_upce_barcode.sql above, 176 reserved for the in-flight
-- 176_ms365_shared_mailbox.sql, not yet on alpha).
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'api.push.subscribe.enabled',   'true',  'true',  0),
    (NULL, 'api.push.unsubscribe.enabled', 'true',  'true',  0),
    (NULL, 'push.ttl.golive',              '900',   '900',   0),
    (NULL, 'push.ttl.reminder',            '3600',  '3600',  0),
    (NULL, 'push.golive.auto',             'false', 'false', 0),
    (NULL, 'push.reminders.broadcast',     'false', 'false', 0),
    (NULL, 'push.cron_token',              '',      '',      1),
    (NULL, 'push.endpointHostAllowlist',
           'fcm.googleapis.com,push.services.mozilla.com,push.apple.com,notify.windows.com',
           'fcm.googleapis.com,push.services.mozilla.com,push.apple.com,notify.windows.com',
           0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- 🗺️ Route seed — admin/integrations/push* isProtected=1 (session/admin
-- gated); cron/push-golive isProtected=0 (public but token-gated), matching
-- cron/user-reminders / cron/workflow-timeouts above. No api/push/* rows —
-- the ApiRouter routing trap: Router never consults tblRoutes for api/*
-- paths, the settings flags above are the only gate those need.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/push',      'admin/integrations/push/index.php', 1),
    ('admin/integrations/push/save', 'admin/integrations/push/save.php',  1),
    ('admin/integrations/push/test', 'admin/integrations/push/test.php',  1),
    ('cron/push-golive',             'cron/push-golive.php',              0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('177_web_push_sender.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 178_hymnal_lookup_public_oos.sql (gap #128 residual) ───────────────
-- Hymnal lookup + public Order of Service — re-scoped #128 residual on top
-- of service-plans (#262/#300) + Worship (#308/#355), which already cover
-- everything else the issue asked for. tblHymnals/tblHymnalEntries/
-- tblHymnLookupCache + the relocated tblSongs (with its 3 new columns) are
-- folded inline near the top of SECTION 1 (see the banner just before
-- tblServicePlan's CREATE); tblServicePlanItem.songID + tblServicePlan.
-- publicToken/isPublicShared are folded inline into their own CREATEs; the
-- 3 routes + 7 settings are folded into the service-plans seed block above.
-- Nothing further to fold here except this migration's own self-record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('178_hymnal_lookup_public_oos.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 179_event_venue_link.sql ────────────────────────────────────────────
-- 🏛️🔗 Per-event venue/room links + room-aware coverage (#436). The two
-- additive tblEvents columns (`venueID`, `roomID`) + their KEY indexes
-- (idx_event_venue, idx_event_room) are already folded inline into the
-- tblEvents CREATE TABLE block above; their FK constraints (fk_event_venue
-- -> tblVenues, fk_event_room -> tblVenueRooms) are deliberately NOT folded
-- here — tblEvents precedes tblVenues in this file, so a forward-
-- referencing FK on a fresh install would fail (errno 1824). Migration
-- 179's guarded ADD CONSTRAINT blocks add both FKs on replay instead (see
-- the FK-deferral note at the tblVenues section above and 179's own
-- header). No new settings keys, no new routes — nothing further to fold
-- here except this migration's own self-record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('179_event_venue_link.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 180_location_geocoding.sql (#456) ───────────────────────────────────
-- Location / Geocoordinates / What3Words platform layer, Chunk A. The five
-- standard location columns on tblVenues/tblResource/tblAssetLocations and
-- the three overrideGeoLat/overrideGeoLng/overrideW3W columns on
-- tblEventOccurrenceOverrides are already folded inline into their CREATE
-- TABLE blocks above. This block carries tblGeocodeCache (a global geocode
-- result cache, never tenant-scoped), the 14 settings seeds, the 10 route
-- seeds, and the self-record.
-- 🔒 #1037, migration 290: the cache keeps NO address text. It used to keep
--    `queryText` (the address as typed) and `formatted` (the provider's
--    wording of it), and either can be a member's home address — a small
--    group's host (#809), or any address a member typed. A row is found by
--    `queryHash` alone. The old "never PII" here was untrue — and for a HOME
--    the position itself is the house (kept to about a centimetre), so a home
--    row is personal data: marked by `addressKind`, keyed with the
--    installation's secret, and kept only for D-182's period (D-183).
CREATE TABLE IF NOT EXISTS `tblGeocodeCache` (
    `cacheID`     INT           NOT NULL AUTO_INCREMENT,
    `queryHash`   CHAR(64)      NOT NULL COMMENT 'Public place: sha256(direction | lowercased query text). Home: the same text fingerprinted with the installation''s secret key (AddressFingerprint). The address itself is not stored (#1037, D-183)',
    `direction`   ENUM('forward','reverse') NOT NULL DEFAULT 'forward',
    `latitude`    DECIMAL(10,7) DEFAULT NULL,
    `longitude`   DECIMAL(10,7) DEFAULT NULL,
    `provider`    VARCHAR(20)   NOT NULL COMMENT 'google or nominatim',
    `addressKind` ENUM('home','public') NOT NULL DEFAULT 'home' COMMENT 'home: somebody''s own address, personal data, key mixed with the installation''s secret; public: a venue, business or the organisation (D-183, migration 290)',
    `hitCount`    INT           NOT NULL DEFAULT 1,
    `createdAt`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `lastUsedAt`  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`cacheID`),
    UNIQUE KEY `uq_geoc_hash` (`queryHash`),
    KEY `idx_geoc_lastused` (`lastUsedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Geocoder result cache — an address geocodes once (Nominatim policy); keeps no address text (migrations 180, 290)';

-- 🌍 org.address.countryCode ships EMPTY (#942, D-133): no country is built
--    in. The installer ASKS for the installation's country and writes it
--    into this row (web/_install/index.php, the finish); each organisation
--    may choose its own on Admin, Settings, Organisation. It used to be 'GB'
--    for every customer anywhere, so every new venue, small group and meeting
--    place started British.
-- 💷 org.currency ships EMPTY too (#966, D-133): the installer suggests one
--    from the country chosen and writes it into this row; each organisation
--    may choose its own on Admin, Settings, Organisation. Empty means no
--    currency is known, and amounts are shown as plain numbers, never in
--    pounds. It replaces giving/projects/payments/venues.currency, which were
--    seeded GBP for every customer. Read only through Portal\Core\Currency.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'w3w.enabled',              'false', 'false', 0),
    (NULL, 'w3w.apiKey',               '',      '',      1),
    (NULL, 'geo.google.apiKey',        '',      '',      1),
    (NULL, 'geo.autoGeocode',          'false', 'false', 0),
    (NULL, 'geo.addressSuggest',       'true',  'true',  0),
    (NULL, 'geo.nominatim.lastCallAt', '',      '',      0),
    (NULL, 'org.address.line1',        '',      '',      0),
    (NULL, 'org.address.line2',        '',      '',      0),
    (NULL, 'org.address.city',         '',      '',      0),
    (NULL, 'org.address.region',       '',      '',      0),
    (NULL, 'org.address.postcode',     '',      '',      0),
    (NULL, 'org.address.countryCode',  '',      '',      0),
    (NULL, 'org.currency',             '',      '',      0),
    (NULL, 'org.latitude',             '',      '',      0),
    (NULL, 'org.longitude',            '',      '',      0),
    (NULL, 'org.what3words',           '',      '',      0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/what3words',      'admin/integrations/what3words/index.php', 1),
    ('admin/integrations/what3words/save', 'admin/integrations/what3words/save.php',  1),
    ('admin/integrations/what3words/test', 'admin/integrations/what3words/test.php',  1),
    ('admin/integrations/geocoding',       'admin/integrations/geocoding/index.php',  1),
    ('admin/integrations/geocoding/save',  'admin/integrations/geocoding/save.php',   1),
    ('admin/integrations/geocoding/test',  'admin/integrations/geocoding/test.php',   1),
    ('admin/settings/organisation',        'admin/settings/organisation/index.php',   1),
    ('admin/settings/organisation/save',   'admin/settings/organisation/save.php',    1),
    ('geo/w3w-suggest',                    'geo/w3w-suggest.php',                     1),
    ('geo/lookup',                         'geo/lookup.php',                          1),
    ('geo/suggest',                        'geo/suggest.php',                         1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('180_location_geocoding.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 181_location_user_pii.sql (#456) ────────────────────────────────────
-- Location / Geocoordinates / What3Words platform layer, Chunk B (member
-- PII + GDPR lockstep). The four new tblUsers columns (latitude, longitude,
-- what3words, visibilityCoords) are already folded inline into the CREATE
-- TABLE tblUsers block above. No settings/route seeds — this block carries
-- only the self-record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('181_location_user_pii.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 184_reports_builder.sql (#156) ──────────────────────────────────────
-- Reports Builder — saved report definitions. A saved report is a
-- STRUCTURED DEFINITION (registry keys + literal filter values), never
-- SQL — see Portal\Core\ReportRegistry / Portal\Core\ReportBuilder.
-- DEVIATION from issue #156's literal wording: uses `tblReportDefinitions`
-- rather than the issue's `tblReports` (never existed in any prior
-- migration, generically collision-prone) — see 184's own header (A4).
CREATE TABLE IF NOT EXISTS `tblReportDefinitions` (
    `reportID`    INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL DEFAULT 1 COMMENT 'FK to tblSites.siteID, owning tenant; a report never spans sites',
    `reportName`  VARCHAR(150) NOT NULL,
    `description` VARCHAR(500) DEFAULT NULL,
    `sourceKey`   VARCHAR(50)  NOT NULL COMMENT 'ReportRegistry source key (denormalised from definition for listing); validated in PHP, never interpolated into SQL',
    `definition`  JSON         NOT NULL COMMENT 'Structured report definition: registry keys + bound filter values ONLY. No SQL fragments. Re-validated against the PHP whitelist registry on every run (#156)',
    `isShared`    TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = visible to every site admin of this site; 0 = author only',
    `createdByID` INT          DEFAULT NULL COMMENT 'FK to tblUsers; nulled by GdprEraser (authorship attribution detached)',
    `updatedByID` INT          DEFAULT NULL,
    `lastRunAt`   DATETIME     DEFAULT NULL,
    `runCount`    INT          NOT NULL DEFAULT 0,
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`reportID`),
    KEY `idx_reportdef_site`  (`siteID`, `isShared`),
    KEY `idx_reportdef_owner` (`createdByID`),
    CONSTRAINT `fk_reportdef_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_reportdef_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_reportdef_updater` FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'reports.enabled',          'true',  'true',  0),
    (NULL, 'reports.builder.maxRows',  '10000', '10000', 0),
    (NULL, 'reports.builder.pageSize', '50',    '50',    0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/reports/builder',         'admin/reports/builder/index.php',   1),
    ('admin/reports/builder/edit',    'admin/reports/builder/edit.php',    1),
    ('admin/reports/builder/save',    'admin/reports/builder/save.php',    1),
    ('admin/reports/builder/preview', 'admin/reports/builder/preview.php', 1),
    ('admin/reports/builder/run',     'admin/reports/builder/run.php',     1),
    ('admin/reports/builder/export',  'admin/reports/builder/export.php',  1),
    ('admin/reports/builder/delete',  'admin/reports/builder/delete.php',  1),
    ('help/reports',                  'help/reports.php',                  0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('184_reports_builder.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 182_forms_builder.sql (#153) ────────────────────────────────────────
-- Forms Builder app: three new tables (tblForms, tblFormFields,
-- tblFormResponses), 3 settings seeds, 15 route seeds, self-record.
-- All-new tables, so everything folds here at the end of the file
-- (tblSites/tblUsers FK targets are created far above — no forward-FK
-- deferral needed, unlike migration 179).
CREATE TABLE IF NOT EXISTS `tblForms` (
    `formID`           INT          NOT NULL AUTO_INCREMENT,
    `siteID`           INT          NOT NULL COMMENT 'FK to tblSites (forms are per-site)',
    `title`            VARCHAR(200) NOT NULL,
    `description`      TEXT         DEFAULT NULL COMMENT 'Shown above the form. Plain text, escaped on output',
    `status`           ENUM('draft','published','closed') NOT NULL DEFAULT 'draft',
    `audience`         ENUM('internal','public','both') NOT NULL DEFAULT 'internal',
    `publicToken`      CHAR(32)     DEFAULT NULL COMMENT 'bin2hex(random_bytes(16)) for the /f/{token} public URL. NULL until first generated',
    `confirmationText` VARCHAR(500) DEFAULT NULL COMMENT 'Thank-you message after submit. Escaped on output',
    `allowMultiple`    TINYINT(1)   NOT NULL DEFAULT 1 COMMENT 'Internal channel: may one user submit more than once',
    `opensAt`          DATETIME     DEFAULT NULL COMMENT 'NULL = open as soon as published',
    `closesAt`         DATETIME     DEFAULT NULL COMMENT 'NULL = never auto-closes',
    `createdByID`      INT          DEFAULT NULL,
    `createdAt`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`formID`),
    UNIQUE KEY `uq_forms_token` (`publicToken`),
    KEY `idx_forms_site_status` (`siteID`, `status`),
    CONSTRAINT `fk_forms_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_forms_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Forms Builder form definitions (#153, migration 182)';

CREATE TABLE IF NOT EXISTS `tblFormFields` (
    `fieldID`    INT          NOT NULL AUTO_INCREMENT,
    `formID`     INT          NOT NULL,
    `fieldKey`   VARCHAR(64)  NOT NULL COMMENT 'Server-generated slug of label, unique per form. answersJson key + CSV header',
    `label`      VARCHAR(200) NOT NULL,
    `fieldType`  VARCHAR(20)  NOT NULL COMMENT 'One of FormEngine::FIELD_TYPES (PHP whitelist, deliberately not a SQL ENUM)',
    `helpText`   VARCHAR(500) DEFAULT NULL,
    `configJson` JSON         DEFAULT NULL COMMENT 'Whitelist-sanitised: options[], min, max, maxLength, placeholder, rows',
    `isRequired` TINYINT(1)   NOT NULL DEFAULT 0,
    `position`   INT          NOT NULL DEFAULT 0,
    `createdAt`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`fieldID`),
    UNIQUE KEY `uq_ff_form_key` (`formID`, `fieldKey`),
    KEY `idx_ff_form_pos` (`formID`, `position`),
    CONSTRAINT `fk_ff_form` FOREIGN KEY (`formID`) REFERENCES `tblForms`(`formID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Forms Builder field definitions (#153, migration 182)';

CREATE TABLE IF NOT EXISTS `tblFormResponses` (
    `responseID`  INT         NOT NULL AUTO_INCREMENT,
    `formID`      INT         NOT NULL,
    `siteID`      INT         NOT NULL COMMENT 'Denormalised from tblForms (tenant scoping + GDPR)',
    `channel`     ENUM('internal','public') NOT NULL DEFAULT 'internal',
    `submitterID` INT         DEFAULT NULL COMMENT 'NULL for public submissions',
    `submitterIP` VARCHAR(45) DEFAULT NULL COMMENT 'Public channel only (abuse tracing)',
    `answersJson` JSON        NOT NULL COMMENT 'Snapshot built by FormEngine::buildAnswersJson()',
    `status`      ENUM('new','reviewed') NOT NULL DEFAULT 'new',
    `createdAt`   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`responseID`),
    KEY `idx_fr_form_created` (`formID`, `createdAt`),
    KEY `idx_fr_site` (`siteID`),
    KEY `idx_fr_submitter` (`submitterID`),
    CONSTRAINT `fk_fr_form` FOREIGN KEY (`formID`)      REFERENCES `tblForms`(`formID`) ON DELETE CASCADE,
    CONSTRAINT `fk_fr_user` FOREIGN KEY (`submitterID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Forms Builder responses (#153, migration 182)';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'forms.enabled',              'true',  'true',  0),
    (NULL, 'forms.allowPublic',          'false', 'false', 0),
    (NULL, 'forms.responseRetentionDays', '0',    '0',     0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('forms',               'forms/index.php',         1),
    ('forms/manage',        'forms/manage.php',        1),
    ('forms/edit',          'forms/edit.php',           1),
    ('forms/save',          'forms/save.php',          1),
    ('forms/field-save',    'forms/field-save.php',    1),
    ('forms/field-delete',  'forms/field-delete.php',  1),
    ('forms/field-move',    'forms/field-move.php',    1),
    ('forms/publish',       'forms/publish.php',       1),
    ('forms/fill',          'forms/fill.php',          1),
    ('forms/submit',        'forms/submit.php',        1),
    ('forms/responses',     'forms/responses.php',     1),
    ('forms/response-act',  'forms/response-act.php',  1),
    ('forms/export',        'forms/export.php',        1),
    ('forms/public-submit', 'forms/public-submit.php', 0),
    ('help/forms',          'help/forms.php',          0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('182_forms_builder.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 183_small_groups.sql (#150) ─────────────────────────────────────────
-- Small Groups app: groups/classes register, member-to-group assignment,
-- per-meeting rolls with an additive headcount push into the existing
-- Attendance app. Four new tables, zero ALTERs anywhere else. All FKs
-- (tblSites, tblUsers, tblAttendanceServiceTypes, tblAttendanceSessions)
-- are created thousands of lines earlier in this file, so this simple
-- end-block fold keeps every FK valid inline — no FK-deferral split needed.

CREATE TABLE IF NOT EXISTS `tblSmallGroups` (
    `groupID`            INT           NOT NULL AUTO_INCREMENT,
    `siteID`             INT           NOT NULL DEFAULT 1 COMMENT 'FK to tblSites.siteID',
    `groupName`          VARCHAR(150)  NOT NULL,
    `groupSlug`          VARCHAR(100)  NOT NULL COMMENT 'URL-safe slug, unique per site (attendance typeSlug precedent)',
    `groupType`          VARCHAR(50)   NOT NULL DEFAULT 'small-group' COMMENT 'Free vocabulary: sabbath-school, small-group, bible-study, ministry-team, other (datalist in UI)',
    `description`        VARCHAR(1000) DEFAULT NULL,
    `serviceTypeID`      INT           DEFAULT NULL COMMENT 'FK to tblAttendanceServiceTypes — attendance tie-in (#150); NULL = no attendance link',
    `meetingDay`         TINYINT       DEFAULT NULL COMMENT 'ISO-8601: 1=Monday … 7=Sunday; NULL = varies',
    `meetingTime`        TIME          DEFAULT NULL,
    `meetingFrequency`   ENUM('weekly','fortnightly','monthly','adhoc') NOT NULL DEFAULT 'weekly',
    `meetingNotes`       VARCHAR(500)  DEFAULT NULL COMMENT 'Free text, e.g. term time only, 2nd Tuesday of the month',
    `addressLine1`       VARCHAR(255)  DEFAULT NULL,
    `addressLine2`       VARCHAR(255)  DEFAULT NULL,
    `city`               VARCHAR(100)  DEFAULT NULL,
    `region`             VARCHAR(100)  DEFAULT NULL COMMENT 'County / state / province',
    `postcode`           VARCHAR(20)   DEFAULT NULL,
    -- 🌍 Empty means "no country known", on purpose (#942, migration 279):
    -- it used to default to 'GB' for every customer. The form starts a new
    -- group on the organisation's own country; an empty box stays empty.
    `countryCode`        CHAR(2)       NOT NULL DEFAULT '' COMMENT 'ISO 3166-1 alpha-2; empty = no country known',
    `latitude`           DECIMAL(10,7) DEFAULT NULL,
    `longitude`          DECIMAL(10,7) DEFAULT NULL,
    `what3words`         VARCHAR(100)  DEFAULT NULL COMMENT 'what3words address',
    `geocodedAt`         DATETIME      DEFAULT NULL COMMENT 'When lat/lng last set by the Geocoder (migration 180 pattern)',
    `geocodeSource`      VARCHAR(20)   DEFAULT NULL COMMENT 'google, nominatim, manual or w3w',
    `locationVisibility` ENUM('leaders','members','site') NOT NULL DEFAULT 'members' COMMENT 'Who may see the meeting address/pin — groups often meet in a member''s home; no public tier exists',
    `placeEnteredByID`   INT           DEFAULT NULL COMMENT 'FK to tblUsers: who last typed in or changed where the group usually meets (#809, migration 275). A record of who did it; it decides nothing (D-124)',
    `hostUserID`         INT           DEFAULT NULL COMMENT 'FK to tblUsers: the member whose home the usual meeting place is (D-124). Only that member can agree to a map of it. Empty = no host named, so no map',
    `placeMapAgreed`     TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '1 = the host in hostUserID agreed that a map of this meeting place may be shown (D-120, D-124). 0 = not agreed, the safe reading for every older group',
    `notAHome`           TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '1 = marked as not a home (for example a church hall) by whoever set the place, so a map of it may be shown with no host, subject to the installation, organisation and viewer map settings (D-128). Never set together with a host; a changed address clears it. 0 = a home, or not said',
    `resourcesURL`       VARCHAR(500)  DEFAULT NULL COMMENT 'Lesson/study resources link (Documents category or external quarterly) — lightweight v1 of #150 lesson resources',
    `isOpenEnrolment`    TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '1 = members may request to join from the groups directory',
    `capacity`           INT           DEFAULT NULL COMMENT 'Optional member cap; NULL = unlimited',
    `isActive`           TINYINT(1)    NOT NULL DEFAULT 1,
    `sortOrder`          INT           NOT NULL DEFAULT 0,
    `createdByID`        INT           DEFAULT NULL COMMENT 'FK to tblUsers',
    `createdAt`          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`groupID`),
    UNIQUE KEY `uq_sg_slug_site` (`groupSlug`, `siteID`),
    KEY `idx_sg_site_active` (`siteID`, `isActive`),
    KEY `idx_sg_servicetype` (`serviceTypeID`),
    CONSTRAINT `fk_sg_site`        FOREIGN KEY (`siteID`)        REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_sg_servicetype` FOREIGN KEY (`serviceTypeID`) REFERENCES `tblAttendanceServiceTypes`(`serviceTypeID`) ON DELETE SET NULL,
    CONSTRAINT `fk_sg_creator`     FOREIGN KEY (`createdByID`)   REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_sg_place_enterer` FOREIGN KEY (`placeEnteredByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_sg_host`        FOREIGN KEY (`hostUserID`)    REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Small Groups — groups/classes register; groupID is the stable scope anchor for #304 messaging and #321 watch rooms (#150)';

-- #809, D-123 (migration 275): the homes a group takes turns meeting in.
CREATE TABLE IF NOT EXISTS `tblSmallGroupPlaces` (
    `placeID`          INT           NOT NULL AUTO_INCREMENT,
    `siteID`           INT           NOT NULL COMMENT 'Copied from tblSmallGroups.siteID by the save handler, never taken from a form',
    `groupID`          INT           NOT NULL COMMENT 'FK to tblSmallGroups: the group that meets here',
    `placeLabel`       VARCHAR(100)  DEFAULT NULL COMMENT 'A short name to choose the place by, typed by whoever entered it (for example a family name). Optional',
    `addressLine1`     VARCHAR(255)  DEFAULT NULL,
    `addressLine2`     VARCHAR(255)  DEFAULT NULL,
    `city`             VARCHAR(100)  DEFAULT NULL,
    `region`           VARCHAR(100)  DEFAULT NULL COMMENT 'County / state / province',
    `postcode`         VARCHAR(20)   DEFAULT NULL,
    `countryCode`      CHAR(2)       DEFAULT NULL COMMENT 'ISO 3166-1 alpha-2. No default: a place is never assumed to be in any one country (#935)',
    `latitude`         DECIMAL(10,7) DEFAULT NULL,
    `longitude`        DECIMAL(10,7) DEFAULT NULL,
    `what3words`       VARCHAR(100)  DEFAULT NULL COMMENT 'what3words address',
    `hostUserID`       INT           DEFAULT NULL COMMENT 'FK to tblUsers: the member whose home this is (D-124). Only that member can agree to a map of it, and erasing them removes it (D-122). Empty = no host, so no map',
    `placeEnteredByID` INT           DEFAULT NULL COMMENT 'FK to tblUsers: who last typed in or changed this home (#809, migration 275). A record of who did it; it decides nothing (D-124)',
    `placeMapAgreed`   TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '1 = the host in hostUserID agreed that a map of this home may be shown (D-120, D-124). 0 = not agreed',
    `notAHome`         TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '1 = marked as not a home (for example a church hall) by whoever set the place, so a map of it may be shown with no host, subject to the installation, organisation and viewer map settings (D-128). Never set together with a host; a changed address clears it. 0 = a home, or not said',
    `isActive`         TINYINT(1)    NOT NULL DEFAULT 1 COMMENT '0 = removed from the group''s list. A removed place keeps its row so a past meeting can say it met somewhere no longer recorded, but its address, who entered it and the agreement are emptied',
    `createdAt`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`placeID`),
    KEY `idx_sgp_group_active` (`groupID`, `isActive`),
    KEY `idx_sgp_site` (`siteID`),
    KEY `idx_sgp_host` (`hostUserID`),
    CONSTRAINT `fk_sgp_site`    FOREIGN KEY (`siteID`)           REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_sgp_group`   FOREIGN KEY (`groupID`)          REFERENCES `tblSmallGroups`(`groupID`) ON DELETE CASCADE,
    CONSTRAINT `fk_sgp_enterer` FOREIGN KEY (`placeEnteredByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_sgp_host`    FOREIGN KEY (`hostUserID`)       REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Small Groups — the homes a group takes turns meeting in, each its own host''s (#809, D-123)';

CREATE TABLE IF NOT EXISTS `tblSmallGroupMembers` (
    `membershipID` INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL DEFAULT 1 COMMENT 'Denormalised from tblSmallGroups.siteID by the save choke-point',
    `groupID`      INT          NOT NULL COMMENT 'FK to tblSmallGroups',
    `userID`       INT          NOT NULL COMMENT 'FK to tblUsers — portal users only in v1 (no external/minor rows)',
    `memberRole`   ENUM('leader','co-leader','member') NOT NULL DEFAULT 'member',
    `status`       ENUM('active','pending','ended') NOT NULL DEFAULT 'active' COMMENT 'pending = join request awaiting approval; ended = left/removed (row retained)',
    `joinedAt`     DATETIME     DEFAULT NULL COMMENT 'When the membership became active (NULL while pending)',
    `endedAt`      DATETIME     DEFAULT NULL,
    `requestNote`  VARCHAR(500) DEFAULT NULL COMMENT 'Optional message on a self-service join request',
    `addedByID`    INT          DEFAULT NULL COMMENT 'FK to tblUsers — who assigned; NULL for a self-service request',
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`membershipID`),
    UNIQUE KEY `uq_sgm_group_user` (`groupID`, `userID`),
    KEY `idx_sgm_user_status` (`userID`, `status`),
    KEY `idx_sgm_site` (`siteID`),
    CONSTRAINT `fk_sgm_site`    FOREIGN KEY (`siteID`)    REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_sgm_group`   FOREIGN KEY (`groupID`)   REFERENCES `tblSmallGroups`(`groupID`) ON DELETE CASCADE,
    CONSTRAINT `fk_sgm_user`    FOREIGN KEY (`userID`)    REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_sgm_adder`   FOREIGN KEY (`addedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Small Groups — member-to-group assignment with role + lifecycle status (#150)';

CREATE TABLE IF NOT EXISTS `tblSmallGroupMeetings` (
    `meetingID`           INT          NOT NULL AUTO_INCREMENT,
    `siteID`              INT          NOT NULL DEFAULT 1 COMMENT 'Denormalised from tblSmallGroups.siteID by the save choke-point',
    `groupID`             INT          NOT NULL COMMENT 'FK to tblSmallGroups',
    `meetingDate`         DATE         NOT NULL,
    `meetingTime`         TIME         DEFAULT NULL,
    `placeID`             INT          DEFAULT NULL COMMENT 'FK to tblSmallGroupPlaces: where this meeting was held, when it was one of the hosts'' homes the group takes turns in (D-123). Empty = the group''s usual place (#809, migration 275)',
    `topic`               VARCHAR(255) DEFAULT NULL COMMENT 'Lesson/study title for this meeting',
    `notes`               TEXT         DEFAULT NULL,
    `visitorCount`        INT          NOT NULL DEFAULT 0 COMMENT 'Non-member guests, counted not named',
    `attendanceSessionID` INT          DEFAULT NULL COMMENT 'FK to tblAttendanceSessions — set when the headcount was pushed into the Attendance app',
    `recordedByID`        INT          DEFAULT NULL COMMENT 'FK to tblUsers',
    `createdAt`           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`meetingID`),
    UNIQUE KEY `uq_sgmt_group_date` (`groupID`, `meetingDate`),
    KEY `idx_sgmt_site_date` (`siteID`, `meetingDate`),
    KEY `idx_sgmt_attsess` (`attendanceSessionID`),
    KEY `idx_sgmt_place` (`placeID`),
    CONSTRAINT `fk_sgmt_site`     FOREIGN KEY (`siteID`)              REFERENCES `tblSites`(`siteID`),
    CONSTRAINT `fk_sgmt_group`    FOREIGN KEY (`groupID`)             REFERENCES `tblSmallGroups`(`groupID`) ON DELETE CASCADE,
    CONSTRAINT `fk_sgmt_attsess`  FOREIGN KEY (`attendanceSessionID`) REFERENCES `tblAttendanceSessions`(`sessionID`) ON DELETE SET NULL,
    CONSTRAINT `fk_sgmt_recorder` FOREIGN KEY (`recordedByID`)        REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_sgmt_place`    FOREIGN KEY (`placeID`)             REFERENCES `tblSmallGroupPlaces`(`placeID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Small Groups — meetings/rolls; additive link into the untouched Attendance app (#150)';

CREATE TABLE IF NOT EXISTS `tblSmallGroupMeetingAttendance` (
    `attendanceID` INT      NOT NULL AUTO_INCREMENT,
    `meetingID`    INT      NOT NULL COMMENT 'FK to tblSmallGroupMeetings',
    `userID`       INT      DEFAULT NULL COMMENT 'FK to tblUsers — NULL only after GDPR anonymise/user delete',
    `markedByID`   INT      DEFAULT NULL COMMENT 'FK to tblUsers — who took the roll',
    `markedAt`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`attendanceID`),
    UNIQUE KEY `uq_sgma_meeting_user` (`meetingID`, `userID`),
    KEY `idx_sgma_user` (`userID`),
    CONSTRAINT `fk_sgma_meeting` FOREIGN KEY (`meetingID`)  REFERENCES `tblSmallGroupMeetings`(`meetingID`) ON DELETE CASCADE,
    CONSTRAINT `fk_sgma_user`    FOREIGN KEY (`userID`)     REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_sgma_marker`  FOREIGN KEY (`markedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Small Groups — per-person meeting roll, presence-row model (#150)';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'small-groups.enabled',           '0',                          '0',                          0),
    (NULL, 'small-groups.displayName',       'Small Groups',               'Small Groups',               0),
    (NULL, 'small-groups.displayIcon',       'fa-solid fa-people-group',   'fa-solid fa-people-group',   0),
    (NULL, 'small-groups.brandColor',        '#0f766e',                    '#0f766e',                    0),
    (NULL, 'small-groups.push_attendance',   '1',                          '1',                          0),
    (NULL, 'small-groups.open_enrolment',    '1',                          '1',                          0),
    (NULL, 'small-groups.directory_visible', '1',                          '1',                          0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoles` (`roleKey`, `roleName`)
    SELECT 'groups_coordinator', 'Small Groups Coordinator'
    WHERE NOT EXISTS (SELECT 1 FROM `tblRoles` WHERE `roleKey` = 'groups_coordinator');

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('small-groups',              'small-groups/index.php',        1),
    ('small-groups/group',        'small-groups/group.php',        1),
    ('small-groups/mine',         'small-groups/mine.php',         1),
    ('small-groups/manage',       'small-groups/manage.php',       1),
    ('small-groups/save',         'small-groups/save.php',         1),
    ('small-groups/members',      'small-groups/members.php',      1),
    ('small-groups/member-save',  'small-groups/member-save.php',  1),
    ('small-groups/join',         'small-groups/join.php',         1),
    ('small-groups/meeting',      'small-groups/meeting.php',      1),
    ('small-groups/meeting-save', 'small-groups/meeting-save.php', 1),
    ('small-groups/report',       'small-groups/report.php',       1),
    ('small-groups/export',       'small-groups/export.php',       1),
    ('help/small-groups',         'help/small-groups.php',         0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('183_small_groups.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 185_api_docs_self_hosted.sql ────────────────────────────────────────
-- Lets a site skip the public CDN for the /api-docs page and load the
-- self-hosted Swagger UI files directly. Seeded OFF: the automatic
-- CDN-fails-then-use-local-copy fallback already covers the normal case.

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'api.docs.local_assets_only', 'false', 'false', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('185_api_docs_self_hosted.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 186_unreachable_pages_fix.sql ───────────────────────────────────────
-- Gives the livestream channels/schedule page its own address (migration 133
-- had re-pointed `admin/livestream` at the viewer analytics dashboard, leaving
-- the setup page unreachable), and removes four settings that switch on API
-- endpoints whose handler files do not exist. The account/notifications
-- correction is applied inline in the migration-093 block above.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/livestream/channels', 'admin/livestream/index.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

DELETE FROM `tblSettings`
WHERE `settingKey` IN (
    'api.expenses.stats.enabled',
    'api.expenses.attachments.enabled',
    'api.expenses.update.enabled',
    'api.expenses.update-status.enabled'
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('186_unreachable_pages_fix.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- from 187_settings_global_uniqueness.sql ------------------------------------
-- On a BRAND-NEW database the derived `siteScope` column and the
-- `uq_setting_key_scope` rule come from the tblSettings CREATE TABLE far above,
-- so everything seeded after it already updates rather than duplicates.
--
-- On an EXISTING database that is not the case. `CREATE TABLE IF NOT EXISTS`
-- skips the whole statement when the table is already there, so neither the
-- column nor the rule would be added -- yet the line at the bottom of this
-- block records migration 187 as done, which would stop the normal migration
-- runner from ever fixing it. The guarded blocks below close that gap: they
-- add the column and the rule if missing, and do nothing if not.
-- See migration 187 for why any of this is needed.

-- Same two safety checks as migration 187: refuse to touch anything if a site
-- is numbered 0 or below (it would collide with the -1 "every site" marker), or
-- if per-site settings are already duplicated (which means the original
-- uniqueness rule is missing). Each failing check selects from a table whose
-- name is the message, because MySQL will not allow SIGNAL here.
SET @badSites := (SELECT COUNT(*) FROM `tblSites` WHERE `siteID` <= 0);
SET @sql := IF(@badSites > 0,
    'SELECT 1 FROM `SCHEMA_LOAD_STOPPED__A_SITE_IS_NUMBERED_ZERO_OR_BELOW__RENUMBER_IT_THEN_RUN_AGAIN`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @dupSite := (
    SELECT COUNT(*) FROM (
        SELECT 1 FROM `tblSettings`
         WHERE `siteID` IS NOT NULL
         GROUP BY `settingKey`, `siteID`
        HAVING COUNT(*) > 1
    ) AS `d`
);
SET @sql := IF(@dupSite > 0,
    'SELECT 1 FROM `SCHEMA_LOAD_STOPPED__PER_SITE_SETTINGS_ARE_DUPLICATED__RESTORE_uq_setting_key_site_THEN_RUN_AGAIN`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Surplus portal-wide copies have to go first: the rule cannot be added while
-- duplicates remain. Same winner rule as migration 187 -- a row that looks
-- edited beats one still on its default, then the most recently written, then
-- the higher row number. The comparison is byte for byte, so a change that
-- only altered capitalisation still counts as edited.
DELETE `loser`
  FROM `tblSettings` AS `loser`
 INNER JOIN `tblSettings` AS `winner`
    ON `winner`.`settingKey` = `loser`.`settingKey`
   AND `winner`.`siteID` IS NULL
   AND (
            ((CAST(`winner`.`settingValue` AS BINARY) <=> CAST(`winner`.`defaultValue` AS BINARY)) = 0),
            COALESCE(`winner`.`updatedAt`, '1970-01-01 00:00:00'),
            `winner`.`settingID`
       ) > (
            ((CAST(`loser`.`settingValue` AS BINARY) <=> CAST(`loser`.`defaultValue` AS BINARY)) = 0),
            COALESCE(`loser`.`updatedAt`, '1970-01-01 00:00:00'),
            `loser`.`settingID`
       )
 WHERE `loser`.`siteID` IS NULL
   AND NOT EXISTS (SELECT 1 FROM `tblSites` WHERE `siteID` <= 0)
   AND NOT EXISTS (
        SELECT 1 FROM (
            SELECT 1 FROM `tblSettings`
             WHERE `siteID` IS NOT NULL
             GROUP BY `settingKey`, `siteID`
            HAVING COUNT(*) > 1
        ) AS `perSiteDupes`
   );

DELETE FROM `tblSettings` WHERE `settingKey` = 'portal.version';

SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME   = 'tblSettings'
       AND COLUMN_NAME  = 'siteScope'
);
SET @sql := IF(@col_exists = 0,
    'ALTER TABLE `tblSettings` ADD COLUMN `siteScope` INT AS (COALESCE(`siteID`, -1)) VIRTUAL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME   = 'tblSettings'
       AND INDEX_NAME   = 'uq_setting_key_scope'
);
SET @sql := IF(@idx_exists = 0,
    'ALTER TABLE `tblSettings` ADD UNIQUE KEY `uq_setting_key_scope` (`settingKey`, `siteScope`)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT INTO `tblMigrations` (`filename`) VALUES ('187_settings_global_uniqueness.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 188_server_information_page.sql ─────────────────────────────────────
-- Registers the Server Information page, which gathers the PHP version, the
-- database product and version, the connection settings and the hosting limits
-- into one place — and says whether the database version is still supported.
-- The second address is PHP's own full report about itself; both pages make
-- their own access checks (administrator, and umbrella administrator
-- respectively), so isProtected = 1 here is only the "must be signed in" half.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/system-info',         'admin/system-info/index.php',   1),
    ('admin/system-info/phpinfo', 'admin/system-info/phpinfo.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('188_server_information_page.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 189_unreachable_admin_and_widget.sql ────────────────────────────────
-- The `widget` address is deliberately absent from the seed block above. It was
-- a PUBLIC address pointing at a page with no sign-in check, and it never
-- worked anyway: a real folder called `widget` sits in the web root holding the
-- countdown script other websites embed, and the web server answers for a real
-- folder rather than handing the request to this portal. Removing the address
-- means a future tidy-up of that folder cannot silently publish an
-- unauthenticated page. See the migration for the full reasoning.
--
-- This DELETE is here for the case where an older database already has the row.

DELETE FROM `tblRoutes`
WHERE `routeKey` = 'widget'
  AND `targetFile` = 'calendar/widget.php';

INSERT INTO `tblMigrations` (`filename`) VALUES ('189_unreachable_admin_and_widget.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 190_sitemap_and_dynamic_robots.sql ───────────────────────────────
-- A list of pages for search engines (/sitemap.xml), and a robots.txt that is
-- generated from the site's own settings instead of being a fixed file.
--
-- The fixed file said "no crawler may look at anything here", which a setting
-- could not change - so a site that opted in to being listed said one thing on
-- every page and the opposite in robots.txt, and the opt-in silently did
-- nothing. Both addresses are public, because a crawler cannot sign in.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('sitemap.xml', 'sitemap.php', 0),
    ('robots.txt',  'robots.php',  0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('190_sitemap_and_dynamic_robots.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 191_event_registration_privacy.sql (#479) ───────────────────────────
-- How long a child's registration details are kept after the event.
--
-- 90 days: long enough for a late question, an insurance query or a follow-up,
-- short enough that a child's medical details are not sitting around for years.
-- One event can override it (tblEvents.registrationRetentionDays above).
--
-- The clear-out is seeded ON. A time limit nobody runs is a document, not a
-- protection — and this is the change that covers registrations made by people
-- with no account, which is most of them. Those cannot be reached by a "delete
-- everything you hold about me" request at all, because there is nothing to
-- match a person against, so nobody should have to ask.
--
-- The two columns this works with are folded inline into tblEvents and
-- tblEventRegistrations above, rather than being repeated here.

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'events.registrationRetentionDays', '90',   '90',   0),
    (NULL, 'events.registrationRetentionRun',  'true', 'true', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- 🛑 #816 (migration 257): the OPTIONAL installation ceiling on both periods
-- above. '0' is "no ceiling", which is how it ships (the owner, D-074): a
-- registration period can be a legal requirement, so nothing changes until a
-- global administrator sets one, on Admin, Registration retention.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'events.registrationRetentionMaxDays', '0', '0', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('191_event_registration_privacy.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 192_removable_creator_links.sql (#479) ───────────────────────
-- Thirteen "who created this" columns changed from "must always be filled in"
-- to "may be empty", so that a person who asks to be forgotten can actually
-- have their name removed from records the organisation keeps.
--
-- A rule that every record must always name somebody, and a right to stop
-- being named, cannot both be satisfied. Emptying one of these used to be
-- refused by the database PART WAY THROUGH a request, leaving some of the
-- person's information removed and some of it still there.
--
-- The thirteen columns themselves are changed inline in their own tables
-- above rather than repeated here.

INSERT INTO `tblMigrations` (`filename`) VALUES ('192_removable_creator_links.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 193_trusted_proxies_and_channel_gate.sql ─────────────────────────
-- Three settings, all portal-wide, no change to the shape of anything. The
-- migration file itself carries the full explanation, including exactly what
-- an operator behind Cloudflare should enter. All three are read from the
-- portal-wide row only, so a row saved for one organisation cannot override
-- them.
--
-- portal.trustedProxies — which machines, or ranges of machines, are allowed
-- to tell us a visitor's real address. Single addresses or slash ranges
-- (173.245.48.0/20, 2400:cb00::/32), IPv4 or IPv6, separated by commas. A
-- malformed entry, a too-large size after the slash, or a /0 range is ignored
-- and never trusted. Seeded EMPTY, which is correct for ordinary hosting,
-- where a visitor connects straight to the server: believe nobody, and use the
-- address the web server itself saw. It matters because every "too many
-- attempts" limit in the portal counts against that address, and a request
-- header is only text the caller types.
--
-- portal.trustedProxyHeader — the ONE header those machines are relied on to
-- fill in. 'x-forwarded-for' (the default, read from the right-hand end,
-- stepping left past trusted machines) or 'cf-connecting-ip' (Cloudflare,
-- which overwrites it on every request). Anything else behaves as the default.
--
-- portal.gatekeeper.enabled — whether the pre-release copies of the portal
-- (beta, alpha, dev) ask for a staff sign-in before showing anything. Seeded
-- ON. It applies whenever the channel is one of those three, however that
-- was decided: the PORTAL_ENV setting, the .channel file, or a web folder
-- named public_html_beta or public_html_dev. It never applies to the live
-- channel, and an installation that says nothing is treated as live. A
-- missing row counts as ON. The setting is a way back if the gate ever
-- shuts out the wrong people.

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.trustedProxies',     '',                '',                0),
    (NULL, 'portal.trustedProxyHeader', 'x-forwarded-for', 'x-forwarded-for', 0),
    (NULL, 'portal.gatekeeper.enabled', 'true',            'true',            0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('193_trusted_proxies_and_channel_gate.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 194_demo_data_register.sql (#498) ───────────────────────────────────
-- The list of every row the Demo Data page (Admin → Maintenance → Demo Data)
-- created. Wipe only considers the rows named here, and deletes one only while
-- it still belongs to the recorded organisation (siteID) and still has the
-- recorded fingerprint (a SHA-256 hash of every column of the row, except one
-- the database changes by itself, taken when it was created; the columns are
-- named in fingerprintColumns). A row that has changed is left in place. It
-- used to delete every account numbered 9000 or above, which reaches real
-- people once an installation grows. No foreign keys on purpose: rowID points
-- into several tables, and a cascade would silently drop list entries. The
-- migration file carries the full explanation, including the designs that
-- were rejected. It also carries guarded steps that upgrade a table left by
-- an earlier development draft of that file. They are not repeated here: this
-- script only ever creates the table new, in the current shape, and the
-- installer runs every numbered migration afterwards, where those steps find
-- nothing to do.
CREATE TABLE IF NOT EXISTS `tblDemoDataRegister` (
    `registerID`  INT         NOT NULL AUTO_INCREMENT,
    `tableName`   VARCHAR(64) NOT NULL COMMENT 'Which table the demo row was created in (only tables the Demo Data page writes to)',
    `rowID`       INT         NOT NULL COMMENT 'The identity number the database gave the demo row',
    `siteID`      INT         DEFAULT NULL COMMENT 'Organisation the demo row belonged to when created; NULL where the table has no organisation column',
    `fingerprintColumns` TEXT CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'The columns the fingerprint covers, in order, separated by commas: every column the row had when created except ones the database changes by itself',
    `fingerprint` CHAR(64)    CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'SHA-256 (hex) of the table name, row number and every column named in fingerprintColumns when created; Wipe leaves the row in place if it no longer matches',
    `createdAt`   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the demo data was loaded',
    PRIMARY KEY (`registerID`),
    UNIQUE KEY `uq_demo_register_row` (`tableName`, `rowID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Every row the Demo Data page created, so Wipe removes exactly those (#498)';

INSERT INTO `tblMigrations` (`filename`) VALUES ('194_demo_data_register.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 197_attend_rate_limit.sql (#519) ────────────────────────────────────
-- A rate limit on the public "no login" check-in page (/attend/save). Two
-- settings only, no tables, no columns. Default 300 check-ins per 300
-- seconds PER INTERNET CONNECTION PER EVENT — generous on purpose, because a
-- whole congregation on a venue's own wifi is ONE connection and therefore
-- one bucket; a tighter number would refuse a genuine latecomer at a busy
-- door. Setting attend.rateLimit.max to '0' switches the limit off. It
-- cannot stop somebody spread across many events or many addresses, and
-- cannot tell one person at a venue from another when they share the
-- venue's connection — it only makes a bulk flood slow, not impossible. The
-- migration file carries the fuller explanation, including why the default
-- was raised from an earlier, tighter draft.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'attend.rateLimit.max',           '500', '500', 0),
    (NULL, 'attend.rateLimit.windowSeconds', '300', '300', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('197_attend_rate_limit.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 198_anonymous_checkin_visibility.sql (#525) ─────────────────────────
-- The anonymous check-in counts were recorded and nothing read them. This adds
-- the stored per-day figures table, the two settings that decide who may see
-- the counts and how long the personal detail is kept, and the four addresses
-- the new screens answer on.
--
-- `tblAnonymousCheckinDays` holds counts and dates only — nothing about any
-- person. It exists because the "probably unique senders" figure is worked out
-- from the scrambled sender address, which is emptied after 90 days by default;
-- writing the figure down BEFORE the detail goes is the only way the number
-- stays the same afterwards. `rowsCounted` is how a later reader tells a row
-- whose scramble was removed from one that never had a scramble at all, and
-- `hasLateArrivals` marks a day that gained check-ins after its figure was
-- stored, so every screen can say plainly that the figure is less exact.
--
-- No siteID column, deliberately: the event is the only link to an
-- organisation, exactly as on tblAnonymousCheckins, and a second copy of that
-- link is a second thing that could disagree with the first.
--
-- The migration file carries the fuller explanation, including why there are
-- three visibility choices rather than four and why 0 days means keep for ever.
CREATE TABLE IF NOT EXISTS `tblAnonymousCheckinDays` (
    `dayID`           INT         NOT NULL AUTO_INCREMENT,
    `eventID`         INT         NOT NULL COMMENT 'FK → tblEvents.eventID — the only link to an organisation',
    `checkinDay`      DATE        NOT NULL COMMENT 'The calendar day these check-ins happened on',
    `uniqueSenders`   INT         NOT NULL DEFAULT 0
                      COMMENT 'The senders figure for that day, worked out while the scrambled addresses still existed: how many different internet connections, plus one for each check-in that had no scrambled address at all. Cannot be worked out again afterwards, which is the whole reason this row exists.',
    `rowsCounted`     INT         NOT NULL DEFAULT 0
                      COMMENT 'How many check-in rows had their detail cleared at that moment. Lets a later reader tell a row whose detail was cleared from one that arrived afterwards: rows of that day beyond this number must be later arrivals.',
    `hasLateArrivals` TINYINT(1)  NOT NULL DEFAULT 0
                      COMMENT '1 when check-ins arrived for this day AFTER its figure was stored, so the figure may count one visitor twice and every screen must say so.',
    `storedAt`        DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`dayID`),
    UNIQUE KEY `uq_anon_day` (`eventID`, `checkinDay`),
    CONSTRAINT `fk_anon_day_event` FOREIGN KEY (`eventID`)
        REFERENCES `tblEvents`(`eventID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='One stored figure per event per day, written just before the detail behind it is cleared (#525)';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'attend.anonCounts.visibleTo', 'admins', 'admins', 0),
    (NULL, 'attend.detailRetentionDays',  '90',     '90',     0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('attendance/export/anonymous',             'attendance/export-anonymous.php',         1),
    ('calendar/event/attendance/anonymous/add', 'calendar/event-attendance-anon-add.php',  1),
    ('admin/settings/attendance',               'admin/settings/attendance/index.php',     1),
    ('admin/settings/attendance/save',          'admin/settings/attendance/save.php',      1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- 🔁 The page that sets how big a repeating series may be (migration 227).
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/settings/repeats',      'admin/settings/repeats/index.php', 1),
    ('admin/settings/repeats/save', 'admin/settings/repeats/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('198_anonymous_checkin_visibility.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 199_membership_backfill.sql (#533) ───────────────────────────────────
-- Before #518, creating an account never wrote a `tblUserSites` membership row,
-- so a real account can belong to no organisation at all — its calendar
-- subscription then answers "Invalid token", and (before this same pull
-- request) the check-in page and the waitlist promotion disagreed with the
-- feed about whether such an account could still act. The migration file
-- backfills a membership row for every such account where doing so is not a
-- guess (a single-organisation portal, or a multi-organisation one holding
-- exactly one organisation row) and otherwise leaves the account for a global
-- administrator to place at the new `/admin/users/unplaced` page these two
-- route rows register.
--
-- The DATA statements themselves are deliberately NOT repeated here. A
-- database built fresh from this file has no `tblUsers` rows yet — there is
-- nobody to place — and the installer replays every numbered migration after
-- this file in order, so migration 015 (which creates the very first account)
-- runs before 199 does, placing that account the ordinary way as it is
-- created. Replaying 199 against a fresh install therefore finds nothing left
-- to do and inserts nothing; only the two route rows and the migration's own
-- mark are needed here.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/users/unplaced',      'admin/users/unplaced.php',      1),
    ('admin/users/unplaced/save', 'admin/users/unplaced-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('199_membership_backfill.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 200_attendance_report_visibility.sql (#529) ──────────────────────────
-- The attendance reports page used to ask only "is somebody signed in" — any
-- signed-in account on the WHOLE installation could read ANY organisation's
-- attendance totals. This seeds the setting that decides who among an
-- organisation's OWN members may see its reports page: administrators only
-- (the default), administrators plus event coordinators, or any member. A
-- non-member is always refused regardless of this value — see
-- Portal\Core\AttendanceAccess for the rule itself.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'attend.reports.visibleTo', 'admins', 'admins', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('200_attendance_report_visibility.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 201_drop_checkin_browser_description.sql (#530) ──────────────────────
-- Every anonymous check-in used to record the visitor's browser description
-- (userAgent) alongside the scrambled sender address, and nothing anywhere
-- ever read it — not the attendance report, not the #525 check-ins panel.
-- The CREATE TABLE above (from 130_anonymous_attendance.sql) already drops
-- the column outright rather than merely leaving it unwritten, since a fresh
-- install has no reason to create a column that has never had a purpose.
-- This row only records that the migration has run, for an installation
-- upgrading from an earlier version where the column still exists — see
-- 201_drop_checkin_browser_description.sql for the guarded ALTER itself and
-- the fuller reasoning.
INSERT INTO `tblMigrations` (`filename`) VALUES ('201_drop_checkin_browser_description.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 202_roles_per_organisation.sql (#516) ────────────────────────────────
-- The CREATE TABLE statements above (tblRoles, tblUserRoles,
-- tblUserRolesUnplaced) already carry every column, key and constraint this
-- migration adds — a fresh install never needs the guarded ALTER TABLE
-- statements, only the DATA this migration seeds. Only the A9 seed (the
-- standard fourteen-role set) and its marking UPDATE are repeated here,
-- because `tblSites` already has its own row (organisation 1) by the time
-- this file finishes running, so there is a real organisation to seed roles
-- for. The dedupe, carry-over and pen-fill statements (steps B2-B5 in the
-- migration) are DELIBERATELY NOT repeated: a database built fresh from this
-- file has no `tblUserRoles` rows yet — there is nothing to carry over —
-- exactly the same reasoning migration 199's own fold-in block above gives
-- for skipping ITS data statements here.
--
-- Proven on a fresh install during this feature's own build: 14 roles for
-- organisation 1, all 14 marked isStandard, 0 NULL descriptions, and the
-- six older `INSERT INTO tblRoles (roleKey, roleName)` seed blocks earlier
-- in this file (which land on organisation 1 through the column default)
-- left with their existing labels completely untouched.
INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`, `description`, `isStandard`)
SELECT s.`siteID`, k.`roleKey`, k.`roleName`, k.`description`, 1
FROM `tblSites` s
CROSS JOIN (
          SELECT 'treasurer' AS roleKey, 'Treasurer' AS roleName, 'Records giving, sees every expense claim and pays approved ones' AS description
UNION ALL SELECT 'approver', 'Expense Approver', 'Approves or rejects expense claims'
UNION ALL SELECT 'care_team', 'Care Team', 'Opens the confidential pastoral care register'
UNION ALL SELECT 'kids_team', 'Kids Team', 'Runs children''s check-in and check-out'
UNION ALL SELECT 'prayer_team', 'Prayer Team', 'Moderates prayer requests and can be assigned them'
UNION ALL SELECT 'asset_manager', 'Asset Manager', 'Manages the asset register'
UNION ALL SELECT 'venue_manager', 'Venue Manager', 'Manages venue bookings'
UNION ALL SELECT 'announcement_approver', 'Announcement Approver', 'Approves announcements before they publish'
UNION ALL SELECT 'groups_coordinator', 'Small Groups Coordinator', 'Manages every small group'
UNION ALL SELECT 'stream_moderator', 'Stream Moderator', 'Moderates livestream chat'
UNION ALL SELECT 'staff', 'Staff', 'Sees photos shared with staff'
UNION ALL SELECT 'volunteer', 'Volunteer', 'Sees photos shared with volunteers'
UNION ALL SELECT 'visitor_coordinator', 'Visitor Coordinator', 'Can be assigned first-time visitors to follow up'
UNION ALL SELECT 'event_coordinator', 'Event Coordinator', 'An audience for newsletters, workflows, reminders and shared calendars. Coordinating a particular event is set on that event, not here.'
) k
WHERE NOT EXISTS (SELECT 1 FROM `tblRoles` r WHERE r.`siteID` = s.`siteID` AND r.`roleKey` = k.`roleKey`);

UPDATE `tblRoles` r
JOIN (
          SELECT 'treasurer' AS roleKey, 'Records giving, sees every expense claim and pays approved ones' AS description
UNION ALL SELECT 'approver', 'Approves or rejects expense claims'
UNION ALL SELECT 'care_team', 'Opens the confidential pastoral care register'
UNION ALL SELECT 'kids_team', 'Runs children''s check-in and check-out'
UNION ALL SELECT 'prayer_team', 'Moderates prayer requests and can be assigned them'
UNION ALL SELECT 'asset_manager', 'Manages the asset register'
UNION ALL SELECT 'venue_manager', 'Manages venue bookings'
UNION ALL SELECT 'announcement_approver', 'Approves announcements before they publish'
UNION ALL SELECT 'groups_coordinator', 'Manages every small group'
UNION ALL SELECT 'stream_moderator', 'Moderates livestream chat'
UNION ALL SELECT 'staff', 'Sees photos shared with staff'
UNION ALL SELECT 'volunteer', 'Sees photos shared with volunteers'
UNION ALL SELECT 'visitor_coordinator', 'Can be assigned first-time visitors to follow up'
UNION ALL SELECT 'event_coordinator', 'An audience for newsletters, workflows, reminders and shared calendars. Coordinating a particular event is set on that event, not here.'
) k ON k.roleKey = r.`roleKey`
SET r.`isStandard` = 1, r.`description` = COALESCE(r.`description`, k.description)
WHERE r.`isStandard` = 0 OR r.`description` IS NULL;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/roles',                     'admin/roles/index.php',                1),
    ('admin/roles/save',                'admin/roles/save.php',                 1),
    ('admin/users/roles/save',          'admin/users/roles-save.php',           1),
    ('admin/users/roles-unplaced',      'admin/users/roles-unplaced.php',       1),
    ('admin/users/roles-unplaced/save', 'admin/users/roles-unplaced-save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('202_roles_per_organisation.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 203_groups_departments_per_organisation.sql (#517) ─────────────────────
-- The CREATE TABLE statements above (tblGroups, tblDepts, tblUserGroups,
-- tblUserDepts and the three "awaiting placement" pens) already carry every
-- column, key and constraint this migration adds, so a fresh install never
-- needs its guarded ALTER TABLE statements. Only the ten addresses and the
-- self-record are repeated here. The dedupe, carry-over and pen-fill
-- statements (A3-A5, B2-B4, D2-D4 in the migration) are DELIBERATELY NOT
-- repeated: a database built fresh from this file has no groups,
-- departments or memberships yet, so there is nothing to carry over —
-- the same reasoning the 199 and 202 blocks above give.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/groups',                         'admin/groups/index.php',                    1),
    ('admin/groups/save',                    'admin/groups/save.php',                     1),
    ('admin/groups/members',                 'admin/groups/members.php',                  1),
    ('admin/groups/members/save',            'admin/groups/members-save.php',             1),
    ('admin/departments',                    'admin/departments/index.php',               1),
    ('admin/departments/save',               'admin/departments/save.php',                1),
    ('admin/departments/members',            'admin/departments/members.php',             1),
    ('admin/departments/members/save',       'admin/departments/members-save.php',        1),
    ('admin/users/memberships-unplaced',     'admin/users/memberships-unplaced.php',      1),
    ('admin/users/memberships-unplaced/save','admin/users/memberships-unplaced-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('203_groups_departments_per_organisation.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 204_external_calendar_visibility.sql (#514, part P1) ────────────────
-- The CREATE TABLE statements above (tblEvents, tblExternalFeeds and
-- tblExternalAudienceMembers) already carry every column, key and
-- constraint this migration adds, so a fresh install never needs its
-- guarded ALTER TABLE statements. Its two backfills (existing copied-in
-- events and existing calendars marked public) are DELIBERATELY NOT
-- repeated: a database built fresh from this file has no calendars and no
-- copied-in events yet, so there is nothing to carry over — the same
-- reasoning the 199, 202 and 203 blocks above give. Only the self-record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('204_external_calendar_visibility.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 205_external_calendar_importer.sql (#514, part P6) ──────────────────
-- The CREATE TABLE statements above (tblEvents, tblExternalFeeds, and the
-- three new tblExternal* tables) already carry every column, key and
-- constraint this migration adds, so a fresh install never needs its guarded
-- ALTER TABLE statements. Its one backfill — bringing the rows the old #327
-- job left behind forward to the new identity — is DELIBERATELY NOT repeated:
-- a database built fresh from this file has no calendars and no copied-in
-- events yet, so there is nothing to carry over. The same reasoning the 199,
-- 202, 203 and 204 blocks above give.
--
-- One setting, repeated here word for word because every database change has
-- to reach BOTH the installer and the upgrade path. It is EMPTY on purpose,
-- and empty means "the portal's own number" — which lives in exactly one
-- place, `IcsReader::MAX_EVENTS_PER_FEED` (2,000 as this is written). Writing
-- 2,000 here as well would put the same number in two files that nothing
-- keeps in step. Migration 205, section F, explains in full, including what
-- raising it costs in memory and time.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'feeds.maxEventsPerFeed', '', '', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('205_external_calendar_importer.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 206_external_calendar_choices_rules_approvals.sql (#514, part P7) ───
-- The CREATE TABLE statements above (tblEvents, tblExternalFeeds, and the four
-- new tables written out after tblExternalFeedRuns) already carry every column,
-- key and constraint this migration adds, so a fresh install never needs its
-- guarded ALTER TABLE statements. Its one backfill — setting
-- `importApiOptOut = 0` on every copied-in event that existed before the
-- column did — is DELIBERATELY NOT repeated: a database built fresh from this
-- file has no calendars and no copied-in events yet, so there is nothing to
-- carry over. The same reasoning the 199, 202, 203, 204 and 205 blocks above
-- give. No settings and no routes: part P8's pages bring those (migration 207).
INSERT INTO `tblMigrations` (`filename`) VALUES ('206_external_calendar_choices_rules_approvals.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 207_calendar_feed_admin_pages.sql (#514, part P8) ───────────────────
-- The addresses of the outside-calendar administrator pages. Route rows only,
-- repeated word for word from the migration, because every database change has
-- to reach BOTH the installer and the upgrade path. All but the guide are
-- protected: a signed-out visitor is sent to the sign-in page, and each page
-- then refuses anybody who is not an administrator of the organisation being
-- looked at. The guide (help/calendar-imports) is not protected, like every
-- help page: it holds nothing secret.
-- Part P8 is built in chunks and this block grows with the migration: chunk
-- P8-2 brought the calendar form (feeds/edit) and the calendar's own page
-- (feeds/view); chunk P8-3 the choice page (feeds/choice) and the rule page
-- (feeds/rule); chunk P8-4 the preview (feeds/preview), the decision handler
-- (feeds/approvals/act) and the guide. The duplicate-key clause also rewrites
-- isProtected, so a replay puts right an address that was left unprotected.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/calendar/feeds/edit',          'admin/calendar/feeds-edit.php',          1),
    ('admin/calendar/feeds/view',          'admin/calendar/feeds-view.php',          1),
    ('admin/calendar/feeds/choice',        'admin/calendar/feeds-choice.php',        1),
    ('admin/calendar/feeds/rule',          'admin/calendar/feeds-rule.php',          1),
    ('admin/calendar/feeds/preview',       'admin/calendar/feeds-preview.php',       1),
    ('admin/calendar/feeds/approvals/act', 'admin/calendar/feeds-approvals-act.php', 1),
    ('help/calendar-imports',              'help/calendar-imports.php',              0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('207_calendar_feed_admin_pages.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 208_erasure_keeps_others_records.sql (roll-out package A2a) ─────────
-- Nine "who did it" columns changed from "must always be filled in" to "may be
-- empty", so that an erasure can keep the record and take the person's number
-- off it: tblVisitorContact.contactedByID, tblAssetResources.uploadedByID,
-- tblVenueAgreementFiles.uploadedByID, tblCareVisit.visitedByID,
-- tblAssetLicenseAssignments.linkedByID, tblAssetLoans.requestedByID,
-- tblOffboarding.offboardedByID, tblResourceBooking.bookedByID and
-- tblRotaSwapRequest.requestedByID. And one new column,
-- tblErasureRequest.claimedAt: the moment (in UTC) a run of the request was
-- started, which is what lets a request left at "processing" by a run the
-- web host killed be put back safely.
--
-- All ten are changed inline in their own tables above rather than repeated
-- here. No data is changed and no link between tables is touched.

INSERT INTO `tblMigrations` (`filename`) VALUES ('208_erasure_keeps_others_records.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 209_giving_kept_donors.sql (roll-out package A2b) ───────────────────
-- The table itself is above, straight after tblErasureAudit. Here: the
-- per-organisation settings, as installation-wide defaults, and the two
-- addresses of the settings page. `giving.retention.countryCode` is EMPTY by
-- default on purpose: see the migration's header.

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'giving.retention.countryCode', '',          '',          0),
    (NULL, 'giving.retention.scope',       'receipted', 'receipted', 0),
    (NULL, 'giving.retention.years',       '',          '',          0),
    (NULL, 'giving.retention.confirmed',   'false',     'false',     0),
    (NULL, 'giving.retention.confirmedOn', '',          '',          0),
    (NULL, 'giving.retention.yearEnd',     '',          '',          0),
    (NULL, 'giving.retention.hold',        'false',     'false',     0),
    -- 🛑 #687, migration 234. The OPTIONAL ceiling on the number of years, 0 =
    --    no ceiling, which is how it ships. A ceiling, not a figure: it says
    --    how many years an organisation may CHOOSE. Opt-in at either level
    --    because this is a STATUTORY retention period and forcing it down could
    --    make a customer destroy records their own law requires them to keep
    --    (the owner, 31 October 2026). Read only through
    --    GivingRetention::capInForce(), which asks SettingLimit.
    (NULL, 'giving.retention.maxYears',    '0',         '0',         0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/settings/giving-records',      'admin/settings/giving-records/index.php', 1),
    ('admin/settings/giving-records/save', 'admin/settings/giving-records/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('209_giving_kept_donors.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 210_upgrade_gaps.sql (roll-out package E) ───────────────────────────
-- Almost all of that migration brings an UPGRADED database into line with
-- this file, so there is nothing to copy for those parts. The one thing a
-- fresh install lacked is the link `fk_att_sess_event` (#554), from
-- tblAttendanceSessions.eventID to tblEvents. It is added here, at the end,
-- because both tables exist by now (see the note inside tblAttendanceSessions
-- above for why it cannot sit in that CREATE TABLE).
--
-- This comment used to say the link "cannot be written here" and would arrive
-- when the installer replayed the migration. That was untrue, and it mattered:
-- the line below records migration 210 as already run, so a database built
-- from this file ALONE (the manual route in README.md) never got the link, and
-- the upgrade page never added it either.
--
-- The three statements below are the migration's own, word for word, and
-- like the migration they do nothing once a link from that column to
-- tblEvents is there. (tools/e2e-migrations/run.sh compares all three with
-- the migration's as text, loads this file a second time over a finished
-- database, and runs this copy against planted rows.)
--
-- This comment used to say that, the words being the same, the two files
-- "cannot disagree". They could, and did: the same UPDATE emptied EVERY
-- pointer when run from this file over a database whose tblEvents was
-- missing, because this file had just made that table again, empty, while
-- the migration on the same database stops at once. The stop just above
-- CREATE TABLE `tblEvents` is what closes that; read its comment before
-- changing anything here.
--
-- The UPDATE finds nothing on a brand-new database, where the table is empty.
-- It is here for the installer's "carry on with the existing database"
-- choice, which runs this file over a database that may hold a session
-- pointing at a deleted event. The installer stops at the first error in this
-- file, and without the UPDATE the ALTER would be that error (1452). What the
-- UPDATE changes, and why nothing of value is lost, is explained beside the
-- same statement in the migration.

SET @fk_exists := (
    SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA          = DATABASE()
      AND TABLE_NAME            = 'tblAttendanceSessions'
      AND COLUMN_NAME           = 'eventID'
      AND REFERENCED_TABLE_NAME = 'tblEvents'
);

SET @sql := IF(@fk_exists = 0,
    'UPDATE `tblAttendanceSessions` SET `eventID` = NULL, `updatedAt` = `updatedAt` WHERE `eventID` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `tblEvents` WHERE `tblEvents`.`eventID` = `tblAttendanceSessions`.`eventID`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@fk_exists = 0,
    'ALTER TABLE `tblAttendanceSessions` ADD CONSTRAINT `fk_att_sess_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents`(`eventID`) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT INTO `tblMigrations` (`filename`) VALUES ('210_upgrade_gaps.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 211_expense_claim_withdrawn.sql (roll-out package H1, #587) ─────────
-- The new choice, 'Withdrawn', is written inline in tblExpenseClaims above
-- (last in the list of the `status` column). Nothing is repeated here.
--
-- The migration's second part, which turns an EMPTY status into 'Withdrawn',
-- is not copied either. A database this file builds from nothing has no
-- claims. And when the installer runs this file over a database that already
-- holds claims ("carry on with the existing database"), it replays every
-- numbered migration afterwards, 211 included, and that is what repairs them.
-- What this file alone CANNOT do: add the choice to a table that already
-- exists. CREATE TABLE IF NOT EXISTS leaves an existing table as it is.

INSERT INTO `tblMigrations` (`filename`) VALUES ('211_expense_claim_withdrawn.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 212_which_organisation.sql (roll-out package F1, #502) ──────────────
-- Everything that migration adds is already written above: the key
-- `uq_site_host` inside CREATE TABLE `tblSites`, and the three addresses in the
-- "Which organisation" block of the address seeds. Its first step, tidying
-- addresses already stored, has nothing to do on a new database. (Migration 211
-- belongs to another package and is recorded by that package.)
INSERT INTO `tblMigrations` (`filename`) VALUES ('212_which_organisation.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 213_smtp_mail_route.sql (mail package M2, #592 part 2) ──────────────
-- What the SMTP mail route needs. The two new columns of tblEmailLog
-- (`sentAtUtc`, `recipientCount`), its new key and its two corrected column
-- descriptions are written inline in that table above. Nothing of those is
-- repeated here: CREATE TABLE IF NOT EXISTS leaves an existing table as it
-- is, and when the installer runs this file over a database that already
-- exists it replays every numbered migration afterwards, 213 included, which
-- is what adds them there.
--
-- The six settings below are the migration's own, word for word. The password
-- row is seeded EMPTY and marked as a secret; the page at Admin,
-- Integrations, Email writes it, encrypted, and the mail code uses a stored
-- value only when it is marked as a secret and decrypts.
--
-- The DELETE removes two settings nothing reads (`email.provider`,
-- `email.from`). This file used to seed them, in the block copied from
-- migration 067 above; those two lines were taken out when this block was
-- added. The DELETE is still here for the installer's "carry on with the
-- existing database" choice, where the rows may already be stored.

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'mail.smtp.host',     '',         '',         0),
    (NULL, 'mail.smtp.port',     '587',      '587',      0),
    (NULL, 'mail.smtp.security', 'starttls', 'starttls', 0),
    (NULL, 'mail.smtp.username', '',         '',         0),
    (NULL, 'mail.smtp.password', '',         '',         1),
    (NULL, 'mail.limit.perHour', '',         '',         0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

DELETE FROM `tblSettings` WHERE `settingKey` IN ('email.provider', 'email.from');

INSERT INTO `tblMigrations` (`filename`) VALUES ('213_smtp_mail_route.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 214_secret_setting_marks.sql (roll-out package S597, #597 and #497) ──
-- That migration has nothing to do on a new database. Every secret setting
-- above is seeded with its mark on, so there is none to put back, and
-- `auth.ms365.tenantOnly` is seeded above without the mark. (Migration 213
-- belongs to another package and is recorded by that package.)
INSERT INTO `tblMigrations` (`filename`) VALUES ('214_secret_setting_marks.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 215_portal_address.sql (roll-out package F4, #500) ──────────────────
-- The portal's own web address: one installation-wide row, seeded EMPTY. Empty
-- means "not set": links in e-mails then use the address of the request, and
-- the admin dashboard asks for the address to be set (Admin, Settings,
-- Organisation). web/_core/PortalAddress.php is the one place that reads it.
-- The clause after ON DUPLICATE KEY writes nothing, on purpose: this row holds
-- an address an administrator chose, and a seed must never change any part of
-- it. Since migration 187 a unique key covers installation-wide rows, so
-- loading this file again cannot add a second row.
--
-- The migration's other part, blanking the first customer's support address
-- where a database still holds it, has nothing to do on a new database: the
-- support address is seeded empty above (see the block copied from migration
-- 062). On a database that already exists the installer replays migration 215
-- after this file, and that is what blanks it there.

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'site.url', '', '', 0)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('215_portal_address.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 216_mail_queue.sql (mail package M3, #592 part 3) ───────────────────
-- The mail queue: a message that cannot be sent at once is kept here and
-- tried again by the scheduled job (web/_apps/cron/mail-queue.php). The code
-- is in web/_core/MailQueue.php.
--
-- The three tables below are the migration's own, word for word. Every
-- DATETIME in them is a MOMENT IN UTC, written with UTC_TIMESTAMP(), and each
-- column's description says so. The two body columns of tblMailQueue are
-- stored ENCRYPTED with the installation's key.
--
-- The three choices the migration adds to the END of tblEmailLog.status
-- (queued, held, expired) are written inline in that table above. They are
-- not repeated here: CREATE TABLE IF NOT EXISTS leaves an existing table as
-- it is, and when the installer runs this file over a database that already
-- exists it replays every numbered migration afterwards, 216 included, which
-- is what adds them there.
--
-- The same goes for the migration's one new column on tblEventBroadcasts
-- (`sentAtUtc`): it is written inline in that table above.
--
-- Of the six settings, NOTHING READS the last two yet (mail.smtp.certCheck,
-- mail.smtp.certCheckOffAt): they are for the page package M4 adds, and the
-- mail server's certificate is always checked whatever they hold.

CREATE TABLE IF NOT EXISTS `tblMailQueue` (
    `queueID`        INT           NOT NULL AUTO_INCREMENT COMMENT 'Unique number of the waiting message',
    `siteID`         INT           DEFAULT NULL COMMENT 'The organisation the message is for; empty when it was written outside any organisation. The four keeping-and-retrying settings are read for this organisation',
    `priority`       TINYINT UNSIGNED NOT NULL DEFAULT 5 COMMENT '1 urgent, 5 normal, 9 bulk. The lowest number goes first',
    `status`         ENUM('queued','sending','held','failed','expired') NOT NULL DEFAULT 'queued' COMMENT 'queued: waiting to be tried. sending: a run of the job has taken it. held: waiting for a person, or for a fault with the mail route to be put right. failed: given up on, kept for a while so it can be looked at. expired: its use-by moment passed before it could go. A message that is sent is deleted',
    `stage`          VARCHAR(20)   NOT NULL DEFAULT '' COMMENT 'While status is sending: claimed, then handing-over from just before the message is given to the mail server. Empty otherwise',
    `holdReason`     VARCHAR(40)   NOT NULL DEFAULT '' COMMENT 'Why a held message is held, as one word: certificate, interrupted, unknown-if-sent or restored. Empty when it is not held',
    `lastStage`      VARCHAR(20)   NOT NULL DEFAULT '' COMMENT 'The step the last attempt stopped at, in the mail library''s word (CONNECT, AUTH, BODY and so on)',
    `lastError`      VARCHAR(500)  NOT NULL DEFAULT '' COMMENT 'What happened at the last attempt, in words. Can hold an e-mail address the mail server named. Never any part of the message body',
    `attempts`       SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'How many times the message has been given to a mail route. Counted BEFORE each attempt, so a message that stops the job is still counted',
    `nextAttemptAt`  DATETIME      NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): the message is not tried before this',
    `expiresAt`      DATETIME      DEFAULT NULL COMMENT 'A MOMENT IN UTC: the message is never sent at or after this. Empty when it has no use-by moment. For a password reset it is the moment the link itself stops working',
    `createdAt`      DATETIME      NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): when the message was given to the portal to send. Nothing older than the longest-wait setting is ever sent',
    `statusAt`       DATETIME      NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): when the row took its present status. How long a failed or held message is kept is counted from this',
    `claimedAt`      DATETIME      DEFAULT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): when a run of the job took the row. Empty when no run has it',
    `claimToken`     CHAR(32)      NOT NULL DEFAULT '' COMMENT 'The random mark of the run that has taken the row. Empty when no run has it',
    `toRecipients`   TEXT          NOT NULL COMMENT 'Comma-joined recipient address list, as tblEmailLog holds it',
    `recipientCount` SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'How many addresses the message is for. The hourly limit counts these',
    `attachmentCount` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'How many files are attached. A message whose stored files do not come to exactly this number is failed, never sent without one',
    `subject`        VARCHAR(500)  NOT NULL DEFAULT '' COMMENT 'The subject line. Not encrypted: it is what the send log already keeps',
    `messageID`      VARCHAR(330)  NOT NULL DEFAULT '' COMMENT 'The message''s own identifier, fixed when the message is kept and the same on every attempt, so that a mail system given a second copy can drop it. Empty only when no from address was set at that moment',
    `bodyHtml`       MEDIUMTEXT    DEFAULT NULL COMMENT 'The HTML version, ENCRYPTED with the installation''s key. Emptied when the message expires',
    `bodyText`       MEDIUMTEXT    DEFAULT NULL COMMENT 'The plain-text version, ENCRYPTED with the installation''s key. Emptied when the message expires',
    `repeatSafe`     TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '1 when a second copy does no harm (a reset link, an alert). Such a message is tried again after an interrupted attempt; any other is held for a person',
    `origin`         VARCHAR(60)   NOT NULL DEFAULT '' COMMENT 'Which record of the portal is waiting to hear what became of this message, as a kind and a number (newsletter:12, statement:7, reset:5). When the message goes or fails, that record is corrected; a new password reset removes the older waiting ones by it. Empty for most mail. Never an address or a name; for a password reset the number is the account number of the person it is for, and the row is deleted with that person',
    PRIMARY KEY (`queueID`),
    KEY `idx_mailqueue_claim` (`status`, `priority`, `createdAt`),
    KEY `idx_mailqueue_token` (`claimToken`),
    KEY `idx_mailqueue_site` (`siteID`),
    CONSTRAINT `fk_mailqueue_site` FOREIGN KEY (`siteID`)
        REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Mail that could not be sent at once and is waiting (#592). See _core/MailQueue.php.';

CREATE TABLE IF NOT EXISTS `tblMailQueueFiles` (
    `queueFileID`  INT          NOT NULL AUTO_INCREMENT COMMENT 'Unique number of the attached file',
    `queueID`      INT          NOT NULL COMMENT 'The waiting message the file belongs to',
    `storedName`   CHAR(32)     NOT NULL COMMENT 'The random name of the folder under _uploads/mail-queue/ that holds the copy',
    `realName`     VARCHAR(255) NOT NULL COMMENT 'The file''s own name, which the recipient sees. The copy is stored under this name inside that folder',
    `contentType`  VARCHAR(120) NOT NULL DEFAULT '' COMMENT 'What kind of file it is, such as application/pdf. Empty when not known',
    `sizeBytes`    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'The size of the copy in bytes. A copy of another size is not sent',
    PRIMARY KEY (`queueFileID`),
    UNIQUE KEY `uq_mailqueuefiles_stored` (`storedName`),
    KEY `idx_mailqueuefiles_queue` (`queueID`),
    CONSTRAINT `fk_mailqueuefiles_queue` FOREIGN KEY (`queueID`)
        REFERENCES `tblMailQueue` (`queueID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Files attached to waiting mail (#592). The files are copies under _uploads/mail-queue/.';

-- Which scheduled jobs have actually run (#775, migration 253).
--
-- WHY IT EXISTS. Fifteen addresses under `cron/` are called by whatever runs
-- scheduled tasks on a customer's hosting, and until #775 only ONE of them left
-- any trace: the mail queue, in `tblMailRouteState`.`jobLastRanAt` below. So a
-- portal could silently stop sending reminders, stop clearing out personal data
-- past its retention period, or stop taking backups, and nothing anywhere would
-- show it. The retention sweep is how personal data stops being kept, so a
-- portal whose sweep died six months ago is keeping records it told people it
-- would delete, and the only way to find out was to query the tables by hand.
--
-- ONE ROW PER JOB, NEVER PER ORGANISATION. A scheduled job is called once for
-- the whole installation and works across every organisation on it.
--
-- KEYED BY JOB, NOT BY TOKEN, and that is the point: `maintenance.cronToken`
-- alone covers five jobs, so keyed by token "the backup has not run for a
-- month" could not be told from "the mail queue ran a minute ago".
--
-- `Portal\Core\ScheduledJobs` is the ONE place this table is written or read.
CREATE TABLE IF NOT EXISTS `tblScheduledJobRun` (
    `jobKey`        VARCHAR(40) NOT NULL COMMENT 'Which scheduled job the row is about, as its own address under cron/. That name is already registered in tblRoutes and already given to whoever runs the scheduled tasks. Portal\\Core\\ScheduledJobs::JOBS is the one list',
    `startedAtUtc`  DATETIME    NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): when this job last BEGAN, recorded only after its token was accepted. A request with the wrong token writes nothing, or anybody on the internet could make a dead job look alive',
    `finishedAtUtc` DATETIME        NULL DEFAULT NULL COMMENT 'A MOMENT IN UTC: when this job last finished its work. EMPTY means the newest run began and never reached the end, which is what distinguishes a job dying part-way from one that is not being called at all',
    `lastOutcome`   VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'How the last finished run ended, as one word: ok, refused (it was called and deliberately did nothing) or failed (it tried and could not). NEVER the words of a fault, which can quote the value that caused it. Empty while a run is in flight',
    `unfinishedSinceUtc` DATETIME NULL DEFAULT NULL COMMENT 'A MOMENT IN UTC (#817): when the OLDEST run in the current unbroken streak of runs with no finish began. EMPTY whenever the newest run has finished. began() never clears it while runs keep failing to finish, so a job that dies on EVERY run is judged by how long it has gone without finishing anything, not by its newest start',
    `unfinishedRuns`     SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'How many runs in a row, the newest included, have begun and not recorded a finish (#817). 0 once a run finishes. Shown on the Check this portal page as: none of its last N runs has finished',
    PRIMARY KEY (`jobKey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Whether each scheduled job has actually run (#775). Read by the Check this portal page.';

CREATE TABLE IF NOT EXISTS `tblMailRouteState` (
    `routeKey`           VARCHAR(40)   NOT NULL COMMENT 'Which mail route the row is about. Today always installation: the one route every organisation shares',
    `problem`            VARCHAR(30)   NOT NULL DEFAULT '' COMMENT 'What is wrong with the route, as one word: certificate or sign-in-refused. Empty when nothing is known to be wrong',
    `problemWords`       VARCHAR(1000) NOT NULL DEFAULT '' COMMENT 'The problem in plain words, for an administrator. Never a password',
    `problemSince`       DATETIME      DEFAULT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): when the problem was first seen',
    `problemSeenAt`      DATETIME      DEFAULT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): when the problem was last seen',
    `settingsMark`       CHAR(64)      NOT NULL DEFAULT '' COMMENT 'A fingerprint of the mail settings as they were when the problem was recorded. When the settings change, the problem is no longer assumed',
    `tries`              SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'How many times in a row the mail server has refused the sign-in. The wait before the next try grows with it',
    `nextTryAt`          DATETIME      DEFAULT NULL COMMENT 'A MOMENT IN UTC: after a refused sign-in, the job does not sign in again before this',
    `certReasons`        VARCHAR(255)  NOT NULL DEFAULT '' COMMENT 'Why the certificate failed, as the mail library''s words joined by commas (expired, wrong-name and so on)',
    `certNames`          VARCHAR(1000) NOT NULL DEFAULT '' COMMENT 'The server names the certificate is for, joined by commas',
    `certSubject`        VARCHAR(300)  NOT NULL DEFAULT '' COMMENT 'Who the certificate says it belongs to',
    `certIssuer`         VARCHAR(300)  NOT NULL DEFAULT '' COMMENT 'Who issued the certificate',
    `certValidFrom`      DATETIME      DEFAULT NULL COMMENT 'A MOMENT IN UTC: the certificate is not valid before this',
    `certValidTo`        DATETIME      DEFAULT NULL COMMENT 'A MOMENT IN UTC: the certificate is not valid after this',
    `certSha256`         CHAR(64)      NOT NULL DEFAULT '' COMMENT 'The certificate''s SHA-256 fingerprint, in hexadecimal. Empty when the certificate could not be read',
    `encryptionFailures` SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'How many attempts in a row have failed while switching encryption on, without the certificate being blamed',
    `jobLastRanAt`       DATETIME      DEFAULT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): when the hosting company''s scheduler last called the job''s own address (cron/mail-queue) with the right token. Written by that page only: a run of the queue made by any other page does not count. Empty when the scheduler never has',
    PRIMARY KEY (`routeKey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='What is known to be wrong with a mail route, and when the mail queue job last ran (#592). See _core/MailRoutes.php.';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'mail.queue.retryHours',     '24', '24', 0),
    (NULL, 'mail.queue.maxAgeHours',    '48', '48', 0),
    (NULL, 'mail.queue.keepFailedDays', '7',  '7',  0),
    (NULL, 'mail.queue.holdDays',       '7',  '7',  0),
    (NULL, 'mail.smtp.certCheck',       'on', 'on', 0),
    (NULL, 'mail.smtp.certCheckOffAt',  '',   '',   0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- The scheduled job's address. Not protected by sign-in: the job checks the
-- maintenance token itself, like every other scheduled job.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('cron/mail-queue', 'cron/mail-queue.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('216_mail_queue.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- Migration 217 (#604): one answer to "which time zone?". Its changes are
-- above: `tblEvents`.`eventTimezone` is gone and `timezone` has no default,
-- the `site.timezone` setting is replaced by the mark `site.timezoneKeptAt`,
-- and three column comments say what each zone column is.
INSERT INTO `tblMigrations` (`filename`) VALUES ('217_one_time_zone_answer.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- Migration 218 (#514 part 9): who has been told that imported events are
-- waiting for approval. Its one table, tblExternalApprovalNotices, is above,
-- straight after tblExternalEventApprovals.
INSERT INTO `tblMigrations` (`filename`) VALUES ('218_external_approval_notices.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- Migration 219 (#610): a text held for quiet hours can be sent afterwards.
-- Its two columns and its key are written inline in tblSmsMessage above. Its
-- other step, which records texts held before it as not sent, has nothing to
-- do in a new database and is in the migration only.
INSERT INTO `tblMigrations` (`filename`) VALUES ('219_held_texts.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- Migration 220 (#622): the activity log and the consent log keep a
-- fingerprint of the browser session, never its identifier, and the activity
-- log keeps a short list of facts, never a copy of the session. The three
-- column comments that say so are written inline above (tblActivityLogs,
-- tblConsentLog). The two statements below are the rest of it, and BOTH ARE
-- WRITTEN WITH A TEST, for one reason: this script is not only run on an
-- empty database. The installer's "carry on with what is there" choice runs
-- it over an OLDER database and then runs every numbered migration. A mark
-- written here without a test goes in first, and the migration then takes
-- the older database for already done (met on 13 October 2026, #604).
--
-- 1. "Every activity record has been gone through" (the word all), ONLY
--    where the activity log is empty. Portal\Core\ActivityLogCleaner cleans
--    the records written before #622 and keeps "how far" in this setting. A
--    new database has no such record, so it is told so here and its health
--    page asks nobody to clean anything. An older database holds records:
--    nothing is written, and the cleaner starts at the first one.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`)
SELECT NULL, 'activityLog.cleanedThrough', 'all', '', 0
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `tblActivityLogs` LIMIT 1)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

-- 2. The record that migration 220 has run, ONLY where no two-step backup
--    code exists. Migration 220 deletes every backup code made before it,
--    once, and "once" is decided by this very record: while it is absent the
--    codes are deleted, and once it is there they never are again. A new
--    database holds no code, so there is nothing to delete and the record is
--    written here. An older database with codes gets NO record here; the
--    migration then deletes them and records itself.
--    WHAT THE TEST CANNOT SEE: nothing. A database with no backup code has
--    nothing for that step to do, whatever its age.
INSERT INTO `tblMigrations` (`filename`)
SELECT '220_activity_log_fingerprints.sql'
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `tblTotpBackupCodes` LIMIT 1)
ON DUPLICATE KEY UPDATE `filename` = `filename`;


-- 221 — every activity record of a signed-in person names them in its own
--    column (#626). Recorded here only where NOTHING needs linking: a record
--    needs it when it names nobody and still holds session details. A fresh
--    install has no records at all, so there is nothing to do and the record
--    is written. An older database that has some gets NO record here; the
--    migration then puts the cleaner's "how far" mark back to the start and
--    records itself, so the cleaning really happens.
--    WHY THE TEST IS NOT "IS THE LOG EMPTY": a log can hold plenty of records
--    and still have nothing to link (every one already names its person), and
--    a log can hold exactly one record that needs it. Asking the real question
--    is what makes the two files agree in every case.
INSERT INTO `tblMigrations` (`filename`)
SELECT '221_activity_log_account_column.sql'
  FROM DUAL
 WHERE NOT EXISTS (
           SELECT 1 FROM `tblActivityLogs`
            WHERE `userID` IS NULL
              AND `sessionDataSnapshot` IS NOT NULL
              AND `sessionDataSnapshot` <> ''
            LIMIT 1
       )
ON DUPLICATE KEY UPDATE `filename` = `filename`;


-- 222 — portal-wide e-mail templates can no longer be duplicated (#594).
--    Recorded UNCONDITIONALLY, unlike 220 and 221 above, and that is the
--    difference worth understanding: those two do work that must happen only
--    once, so their record IS the test of whether it has happened. Migration
--    222 does not. Everything in it is a plain statement of how the table
--    should look — remove surplus copies, add a worked-out column, add a key —
--    and running it against a database that already looks that way does
--    nothing at all. A database built from this file has the column and the
--    key already (see tblEmailTemplates above) and holds no duplicate to
--    remove, so there is genuinely nothing left for the migration to do.
--    WHY IT MATTERS THAT THIS IS HERE: without the record, a database built
--    from this install script alone sees 222 as still waiting, and
--    Maintenance::isActive() then closes the portal for an upgrade that has
--    nothing to do. `tools/audit-checks/check_schema_seed_parity.py` is what
--    notices a missing record — and note that it REPORTS rather than fails,
--    so a clean run of the audit scripts does not prove this block is
--    complete. Read what it prints.
INSERT INTO `tblMigrations` (`filename`) VALUES ('222_email_templates_global_uniqueness.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;


-- 223 — a claimant can correct a claim nobody has decided on (#651).
--    Recorded UNCONDITIONALLY, like 222 above: migration 223 does nothing but
--    seed two addresses into tblRoutes, both of which this file already seeds
--    (see the Expenses block), so there is genuinely nothing left for it to do
--    against a database built from here. It does no once-only work, so its
--    record does not need to be a test of anything.
--    THIS WAS LEFT OUT WHEN THE MIGRATION WAS WRITTEN, on 28 October 2026, and
--    an independent check found it before the work was committed. The harm is
--    exactly the one described for 222: without this row a brand-new
--    installation sees 223 as still waiting and the Upgrade page offers an
--    upgrade that has nothing to do. `check_schema_seed_parity.py` named it in
--    its printed output while still exiting 0 — which is precisely what the
--    note above warns about, and the warning was not heeded. Run the audit
--    scripts and READ THEM; an exit code of 0 is not the whole answer.
INSERT INTO `tblMigrations` (`filename`) VALUES ('223_expenses_edit_routes.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
INSERT INTO `tblMigrations` (`filename`) VALUES ('224_event_attendance_person_uniqueness.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- 📋 Migration 225 (#569): the fifteen app switches above are already seeded
--    ON in this script, and `notifications.deliveryReady` is no longer seeded
--    at all, so a brand-new installation is already in the state migration 225
--    brings an existing one to. This row says so, or the Upgrade page would
--    offer a fresh install an upgrade with nothing to do.
INSERT INTO `tblMigrations` (`filename`) VALUES ('225_default_apps_on.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- 📋 Migration 226 (#569): `tblOffboarding.dataDisposition` above already
--    includes 'erase', and `offboarding.erasureMode` is already seeded, so
--    again a fresh install needs nothing from that migration.
INSERT INTO `tblMigrations` (`filename`) VALUES ('226_offboarding_erasure.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- 📋 Migration 227 (#569): the two `calendar.repeat.*` settings and the two
--    /admin/settings/repeats routes are already seeded above, so a fresh
--    install needs nothing from that migration either.
INSERT INTO `tblMigrations` (`filename`) VALUES ('227_repeating_events.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- 📋 Migration 228 (#569): the two `backup.schedule.*` settings and the three
--    addresses are already seeded above, so a fresh install needs nothing from
--    that migration either.
INSERT INTO `tblMigrations` (`filename`) VALUES ('229_transcription_reachable.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;
INSERT INTO `tblMigrations` (`filename`) VALUES ('228_backup_download_import_schedule.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;
-- 📋 230 repairs events left with NO STATUS AT ALL (the empty string), which a
--    pre-#593 install could store when something sent the word `archived` that
--    the column has never had. A fresh database seeds no events and creates the
--    column correctly, so there is nothing here to repair (#676).
INSERT INTO `tblMigrations` (`filename`) VALUES ('230_event_status_repair.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 231_organisation_address_per_site.sql (#677) ────────────────────────
-- The organisation's postal address, map position and what3words address are
-- EACH ORGANISATION'S OWN from 30 October 2026. They used to be written with
-- nothing in `siteID`, so one organisation's address was every organisation's,
-- on a page called Organisation settings.
--
-- This is the SAME statement as the migration, word for word, so an upgraded
-- database and a fresh one cannot drift. On a fresh install it moves NOTHING
-- since #942: all nine keys are seeded empty, and empty values are
-- deliberately not copied. (It used to give the seeded organisation its own
-- `org.address.countryCode` of 'GB', the one key seeded with a value. The
-- installer now writes the country it asks for into the INSTALLATION's row,
-- at the finish, after this has run, so the organisation follows it.)
--
-- `portal.support.email` is NOT copied down, here or in the migration. It is
-- per-organisation WITH A FALLBACK to the installation's value (owner,
-- 30 October 2026), and a fallback only works while the installation's row is
-- the one left standing.

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`)
SELECT `src`.`siteID`,
       `src`.`settingKey`,
       `src`.`settingValue`,
       `src`.`defaultValue`,
       `src`.`isSensitive`
  FROM (
           SELECT `s`.`siteID`      AS `siteID`,
                  `inst`.`settingKey`   AS `settingKey`,
                  `inst`.`settingValue` AS `settingValue`,
                  `inst`.`defaultValue` AS `defaultValue`,
                  `inst`.`isSensitive`  AS `isSensitive`
             FROM (
                      SELECT `settingKey`, `settingValue`, `defaultValue`, `isSensitive`
                        FROM `tblSettings`
                       WHERE `siteID` IS NULL
                         AND `settingKey` IN (
                             'org.address.line1',
                             'org.address.line2',
                             'org.address.city',
                             'org.address.region',
                             'org.address.postcode',
                             'org.address.countryCode',
                             'org.latitude',
                             'org.longitude',
                             'org.what3words'
                         )
                         AND `settingValue` <> ''
                  ) AS `inst`
            CROSS JOIN `tblSites` AS `s`
       ) AS `src`
-- `settingID`, not `settingKey`, and the REASON matters because the first
-- version of this comment stated a false one. It claimed a table-qualified
-- left side was also ERROR 1064. It is not: measured on MySQL 8.0.36,
-- `ON DUPLICATE KEY UPDATE `tblSettings`.`settingKey` = …` is accepted. The
-- 1064 in that earlier draft came from the CROSS JOIN described above, not
-- from the qualification, and the two were run together and confused.
--
-- The real reason is simply ambiguity: unqualified `settingKey` matches a
-- column of the derived table as well, which is ERROR 1052. `settingID`
-- exists only on the target table, so it needs no qualifying and cannot be
-- ambiguous, and setting it to itself is a true no-op. That is what makes the
-- migration safe to run twice AND what protects an organisation that has
-- already set its own value from being overwritten.
ON DUPLICATE KEY UPDATE `settingID` = `settingID`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('231_organisation_address_per_site.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 232_series_repattern.sql (#669) ─────────────────────────────────────
-- Nothing to do here: the `patternStart` column is in the `tblEvents` block
-- above and the `calendar/manage/series-repattern` address is in the route
-- seeds, so a fresh install already has both. The mark is written
-- UNCONDITIONALLY — there is no "do this once" work to test for, unlike
-- migration 220's — and it is only here so the installer's replay of every
-- numbered migration finds nothing left to do.
INSERT INTO `tblMigrations` (`filename`) VALUES ('232_series_repattern.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 233_restore_held_rows.sql (#694) ────────────────────────────────────
-- Nothing to do here: `tblRestoreHeldRows` is created in the table block above,
-- so a fresh install already has it. The mark is written UNCONDITIONALLY — the
-- migration only creates a table, so there is no "do this once" work to test
-- for — and it is here so the installer's replay of every numbered migration
-- finds nothing left to do.
INSERT INTO `tblMigrations` (`filename`) VALUES ('233_restore_held_rows.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 234_giving_retention_ceiling.sql (#687) ──────────────────────────
-- Nothing to do here: `giving.retention.maxYears` is seeded with the other
-- giving-retention settings in the block above, with '0' meaning NO ceiling.
-- The mark is written UNCONDITIONALLY — the migration only seeds a setting and
-- never overwrites a ceiling somebody has chosen — and it is here so the
-- installer's replay of every numbered migration finds nothing left to do.
INSERT INTO `tblMigrations` (`filename`) VALUES ('234_giving_retention_ceiling.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 235_drop_dead_stocktake_notes.sql (#708) ────────────────────
-- Nothing to do here: the two dead `notes` columns are simply absent from the
-- `tblAssetStocktakes` and `tblAssetStocktakeItems` blocks above, so a fresh
-- install never has them. The mark is written UNCONDITIONALLY -- there is no
-- "do this once" work to test for, the migration only drops two columns -- and
-- it is here so the installer's replay of every numbered migration finds
-- nothing left to do.
INSERT INTO `tblMigrations` (`filename`) VALUES ('235_drop_dead_stocktake_notes.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 236_rate_limit_addresses.sql (#712) ────────────────────────
-- Nothing to do here: `tblLiveRateLimits` above already declares
-- `senderFingerprint` rather than `senderIP`, so a fresh install never holds an
-- address in that table and has no rows for the migration to clear. The mark is
-- written UNCONDITIONALLY -- the migration only renames a column and an index
-- and empties a throttle log -- and it is here so the installer's replay of
-- every numbered migration finds nothing left to do.
INSERT INTO `tblMigrations` (`filename`) VALUES ('236_rate_limit_addresses.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 237_webhook_payload_retention.sql (#713) ──────────────────
-- Nothing to do here: `webhooks.payload.retentionDays` is seeded with the other
-- webhook settings in the block above. The mark is written UNCONDITIONALLY --
-- the migration only seeds a setting and never overwrites a period somebody has
-- chosen -- and it is here so the installer's replay of every numbered
-- migration finds nothing left to do.
INSERT INTO `tblMigrations` (`filename`) VALUES ('237_webhook_payload_retention.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 238_expense_receipt_label.sql (#714) ─────────────────────
-- Nothing to do here: `tblExpenseClaimFiles` above already declares `fileLabel`
-- rather than `originalFilename`, so a fresh install never holds an uploader's
-- own filename. The mark is written UNCONDITIONALLY -- the migration renames one
-- column and relabels any row that still carries an uploaded name -- and it is
-- here so the installer's replay of every numbered migration finds nothing left
-- to do.
INSERT INTO `tblMigrations` (`filename`) VALUES ('238_expense_receipt_label.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 239_transcript_retention.sql (#714) ──────────────────────
-- Nothing to do here: `transcription.retentionDays` is seeded with the other
-- transcription settings in the block above. The mark is written
-- UNCONDITIONALLY -- the migration only seeds a setting and never overwrites a
-- period somebody has chosen -- and it is here so the installer's replay of
-- every numbered migration finds nothing left to do.
INSERT INTO `tblMigrations` (`filename`) VALUES ('239_transcript_retention.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 240_free_text_emptiable.sql (#715) ────────────────────────
-- Nothing to do here: the three columns are already declared nullable in the
-- blocks above, so a fresh install can empty them. The mark is written
-- UNCONDITIONALLY -- the migration only relaxes three columns -- and it is here
-- so the installer's replay of every numbered migration finds nothing left to do.
INSERT INTO `tblMigrations` (`filename`) VALUES ('240_free_text_emptiable.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 241_data_controller_role.sql (#724) ────────────────────
-- The FIFTEENTH standard role. Seeded in its OWN block rather than added to
-- the "from 202_roles_per_organisation.sql" seed above, because that block is
-- labelled with the migration it came from and migration 202 never seeded this
-- role: putting it there would make the label untrue, and the next reader would
-- believe upgraded installations already had it.
--
-- `tools/audit-checks/check_role_keys.py` requires this block to exist and to
-- name the key, so the three lists (Roles::STANDARD, the role's own migration,
-- and this fold) cannot drift apart.
--
-- The GRANT in part C of the migration is deliberately NOT repeated here. A
-- database built fresh from this file has no administrator yet — the installer
-- makes the first account at its step 4 (`administrator`), AFTER step 3 has
-- loaded this file and replayed every numbered migration — so there is nobody
-- to grant it to. Same reasoning as migration 202's own fold-in block gives for
-- leaving out its carry-over statements.
--
-- ✅ THE INSTALLER GRANTS IT, at step 4, right after it makes the first
--    administrator — `web/_install/index.php`, beside the `tblUserSites`
--    insert. Look there, not here, for the grant on a fresh install.
--
-- ⚠️ THE WAY THAT GAP WAS NEARLY SHIPPED IS WORTH KEEPING. An earlier version
--    of this comment said "`installFinish()` grants it instead". THERE IS NO
--    SUCH FUNCTION: `grep -rn installFinish web tools --include='*.php'`
--    finds nothing. The command is SCOPED TO PHP FILES on purpose, and that
--    is a lesson rather than fussiness: the earlier note quoted
--    `grep -rn installFinish web tools`, which today finds these very comment
--    lines, so a true claim had been turned into a false one BY BEING WRITTEN
--    DOWN. A claim about code has to be checked against code, and this
--    comment lives in a .sql file.
--
--    So the comment invented a mechanism, and the step order above is why
--    migration 241's own grant reaches nobody on a fresh install either. For
--    a while, therefore, NOBODY would have held this role on a brand-new
--    installation.
--
--    That is not cosmetic. The role's gate asks `Roles::has()` DIRECTLY rather
--    than `App::hasRole()`, so a global administrator with no role row is
--    refused — deliberately — and an erasure request cannot be completed while
--    a line of free text is unreviewed. Nobody holding the role would have
--    meant NO ERASURE REQUEST COULD EVER BE FINISHED on a fresh install: the
--    #499 shape, where "fail closed" was built first and locked members out.
--
--    Found by an independent build reading the step order, not by any check.
--    Nothing here can see it: the fold and the migration are both correct in
--    isolation, and only the ORDER of the installer's steps makes the grant a
--    no-op. If this is ever broken again, the symptom is an erasure request
--    that refuses to close on a new installation and no obvious reason why.
--
--    The backstop, if a grant ever fails anyway: the line the erasure writes
--    when it refuses to close a request says a person holding the Data
--    Controller role has to decide the remaining lines, and that a global
--    administrator grants that role on the roles page. That line is on the
--    request's own report, which is where somebody who has just been refused is
--    already looking.
INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`, `description`, `isStandard`)
SELECT s.`siteID`, 'data_controller', 'Data Controller',
       'Answerable for personal data: reviews the free text an erasure cannot decide about on its own, and decides what goes',
       1
FROM `tblSites` s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblRoles` r
    WHERE r.`siteID` = s.`siteID` AND r.`roleKey` = 'data_controller'
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('241_data_controller_role.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 242_erasure_review.sql (#724) ──────────────────────────────────────
-- Where a human decision about free text is kept, and the two addresses of the
-- review page. See that migration's header for why the table exists, why it
-- holds NO TEXT at all, and why every part of its unique key is NOT NULL
-- (#487: a unique key stands aside for a row with an empty part, and
-- `ON DUPLICATE KEY UPDATE` then adds a second row instead of changing the
-- first).
CREATE TABLE IF NOT EXISTS `tblErasureReviewDecisions` (
    `decisionID`   INT          NOT NULL AUTO_INCREMENT,
    `requestID`    INT          NOT NULL COMMENT 'The erasure request this decision was taken for. A later request about the same person gets a fresh judgement: a decision is about one request, not about a row for ever',
    `tableName`    VARCHAR(64)  NOT NULL COMMENT 'Which table the line is in. Written by the portal from its own catalogue, never from a request',
    `columnName`   VARCHAR(64)  NOT NULL COMMENT 'Which column. Only a column marked `needsReview` in _core/personal-data-catalogue.php can appear here',
    `rowKey`       INT          NOT NULL COMMENT 'The row''s own key value. The key COLUMN is read from information_schema, so no second list of key columns can drift from the schema',
    `decision`     ENUM('empty','keep') NOT NULL COMMENT 'The two answers, and there is no third. An ENUM so the database refuses anything else, and so that no free text can ever reach this column',
    `decidedByID`  INT          DEFAULT NULL COMMENT 'Who decided, or EMPTY when the decider is the person being erased - ErasureReview::record() leaves it out under the same test that masks the audit line. This table IS erased (its catalogue entry unlinks this column), so the reason is not that the record is permanent: it is that the number would sit on the row from the decision until the run nulled it, and a CANCELLED request would leave it there for good',
    `decidedAtUtc` DATETIME     NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP() only - never a time on the server clock, so two installations in different countries agree about the order of things',
    PRIMARY KEY (`decisionID`),
    UNIQUE KEY `uq_errd_item` (`requestID`, `tableName`, `columnName`, `rowKey`),
    KEY `idx_errd_request` (`requestID`),
    CONSTRAINT `fk_errd_request` FOREIGN KEY (`requestID`) REFERENCES `tblErasureRequest`(`requestID`) ON DELETE CASCADE,
    CONSTRAINT `fk_errd_decider` FOREIGN KEY (`decidedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='One line of free text a person looked at during an erasure, and which of the two answers they gave. Holds no text of its own (#724)';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/erasure-requests/review',      'admin/erasure/review.php',      1),
    ('admin/erasure-requests/review-save', 'admin/erasure/review-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('242_erasure_review.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 243_capability_roles.sql (#727) ────────────────────────────────────
-- Which roles open which door, chosen per organisation. See that migration's
-- header for why there are TWO tables (an EMPTY set has to be distinguishable
-- from "never chosen"), why the role is stored by its KEY rather than its
-- number, and why `fk_capmaprole_role` can point at `tblRoles(siteID, roleKey)`
-- at all (MySQL 8.4 refuses a foreign key that does not point at a unique key
-- covering exactly those columns in that order — ERROR 6125, #552).
--
-- NOTHING IS SEEDED FOR ANY ORGANISATION, and that is the design rather than an
-- omission: with no row here `Portal\Core\Capabilities` uses the capability's
-- own `standard` role list, which is the role its gate was hard-coded to before
-- this existed. So a fresh install, and an organisation that never opens the
-- roles page, behave exactly as they did (#499: "fail closed" was built first
-- and locked members out).
CREATE TABLE IF NOT EXISTS `tblCapabilityMap` (
    `mapID`         INT          NOT NULL AUTO_INCREMENT,
    `siteID`        INT          NOT NULL COMMENT 'The organisation whose choice this is. One installation may serve many, and each chooses for itself',
    `capabilityKey` VARCHAR(64)  NOT NULL COMMENT 'A key from Capabilities::CAPABILITIES, e.g. erasure.review. Written by the portal from its own list, never from a request',
    `decidedAtUtc`  DATETIME     NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP() only - never a time on the server clock, so two installations in different countries agree about the order of things',
    `decidedByID`   INT          DEFAULT NULL COMMENT 'Who last chose, or empty where that account has since been removed. Outside the unique key on purpose, so an empty value can never make the key stand aside (#487)',
    PRIMARY KEY (`mapID`),
    UNIQUE KEY `uq_capmap_site_cap` (`siteID`, `capabilityKey`),
    CONSTRAINT `fk_capmap_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_capmap_decider` FOREIGN KEY (`decidedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='One row per organisation per capability, saying that organisation HAS chosen which roles open it. The roles themselves are in tblCapabilityMapRole; a row here with no rows there means "nobody, deliberately" (#727)';

CREATE TABLE IF NOT EXISTS `tblCapabilityMapRole` (
    `mapRoleID` INT         NOT NULL AUTO_INCREMENT,
    `mapID`     INT         NOT NULL COMMENT 'The choice this role belongs to',
    `siteID`    INT         NOT NULL COMMENT 'The organisation, repeated here so the link to tblRoles can be made on (siteID, roleKey) - a role key only means anything inside one organisation',
    `roleKey`   VARCHAR(50) NOT NULL COMMENT 'The role that opens the capability. Holding ANY ONE of a capability''s roles is enough: any-of, never all-of',
    PRIMARY KEY (`mapRoleID`),
    UNIQUE KEY `uq_capmaprole_map_role` (`mapID`, `roleKey`),
    KEY `idx_capmaprole_site_role` (`siteID`, `roleKey`),
    CONSTRAINT `fk_capmaprole_map` FOREIGN KEY (`mapID`) REFERENCES `tblCapabilityMap`(`mapID`) ON DELETE CASCADE,
    CONSTRAINT `fk_capmaprole_role` FOREIGN KEY (`siteID`, `roleKey`) REFERENCES `tblRoles`(`siteID`, `roleKey`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Which roles open one capability for one organisation. A deleted role leaves every set it was in through fk_capmaprole_role, and the roles page refuses to delete a role that is the LAST one in a set (#727)';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'capabilities.locked', '', '', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('243_capability_roles.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 244_transcript_retention_per_site.sql (#722) ───────────────────────
-- Two addresses, and nothing else. No table and no column changes, and no new
-- setting: `transcription.retentionDays` is seeded installation-wide with the
-- other transcription settings above (migration 239, #714), and an
-- organisation's own, SHORTER figure is an ordinary row with a real `siteID`,
-- written by the page below.
--
-- WHY THE PAGE HAD TO EXIST. `TranscriptRetention::daysForSite()` has always
-- honoured a per-organisation row and held it to the installation's ceiling,
-- because such a row can exist without a page to write it — put in by hand, or
-- restored from a backup; a save-time cap alone is not a cap (#668). But
-- nothing could WRITE one: the ordinary settings editor refuses to ADD a
-- per-organisation row for a key the installation already holds, and the
-- transcription admin page writes installation-wide rows only, because one API
-- key pays for every organisation. So the third tier was reachable and
-- unsettable. See that migration's header for the rest.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/settings/transcription',      'admin/settings/transcription/index.php', 1),
    ('admin/settings/transcription/save', 'admin/settings/transcription/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('244_transcript_retention_per_site.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 246_registration_subject.sql (#492 part 3) ─────────────────────────
-- One column and one index, both declared on `tblEventRegistrations` above:
-- `registeredForUserID`, which says who an event registration is FOR rather
-- than who typed it in. Nothing else — no table, no setting, no address.
--
-- WHY IT MATTERS. An erasure DELETES a registration it finds for somebody,
-- rather than merely removing a name, because the row holds the registered
-- person's name, date of birth, allergies and medical notes. Until this column
-- existed the portal recorded only `submittedByUserID` — whoever was signed in
-- when the form was sent — so erasing a volunteer who had registered somebody
-- else's child DELETED that child's registration, and that child's family had
-- asked for nothing. The delete now goes on this column, and the submitter is
-- merely detached.
--
-- THE MIGRATION ALSO COPIES `submittedByUserID` INTO THE NEW COLUMN ONCE, for
-- registrations that already existed: the owner decided on 3 November 2026 that
-- whoever typed one in is treated as the person it is for, because that is true
-- of anyone who registered themselves. THAT COPY IS NOT NEEDED HERE and the
-- mark is written unconditionally all the same, which is safe for one reason
-- worth stating: a database built from this script has the column from the
-- start and no registrations at all, so there is nothing to copy. The
-- migration itself does the copy only on the run that CREATES the column, so
-- the installer's replay of it over this script is a no-op too (measured on
-- MySQL 8.0.36, run twice).

INSERT INTO `tblMigrations` (`filename`) VALUES ('246_registration_subject.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 247_self_service_password.sql (#731) ───────────────────────────────
-- One setting and two addresses, all three declared above: `auth.password.selfAdd`
-- in the auth block and the two `account/add-password…` rows in the address
-- block. No table, no column, nothing dropped.
--
-- WHY IT MATTERS. A member whose account signs in only through Microsoft,
-- Google or a passkey had no route to a password at all, so losing that one way
-- in locked them out for good — and an administrator may not set a password for
-- somebody else (decision D-018, #586). The two addresses are the owner's route
-- out of that: the account's owner adds the password themselves, after proving
-- who they are by a method they really hold.
--
-- The migration's own inserts are no-ops on a database built from this script,
-- which is what makes the installer's replay of it safe: the setting's value is
-- restated as itself rather than overwritten (a customer who has switched it
-- off must stay switched off), and the two addresses are restated to their
-- targets.

INSERT INTO `tblMigrations` (`filename`) VALUES ('247_self_service_password.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 248_translation_reachable.sql (#485, #761) ─────────────────────────
-- One settings row, declared above in the `api.*.enabled` block:
-- `api.translation.content.enabled`. No table, no column, nothing dropped.
--
-- WHY IT MATTERS. Content translation was built and connected to nothing: the
-- engine, the admin page and the member's opt-in all existed, and no address a
-- user could reach called any of them (#485). `ApiRouter` refuses an `api/…`
-- address whose switch row is missing, so that row is what gives the feature a
-- way in at all. The owner decided to finish it on 4 November 2026 (D-049).
--
-- The migration's own insert is a no-op on a database built from this script,
-- which is what makes the installer's replay of it safe: the value is restated
-- as itself rather than forced to 'true', so an administrator who switched the
-- endpoint off stays switched off.

INSERT INTO `tblMigrations` (`filename`) VALUES ('248_translation_reachable.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 249_portal_check_page.sql (#477) ───────────────────────────────────
-- The address for "Check this portal", seeded above beside the health page's.
-- The route row is the work; this is only the record that the migration has
-- been accounted for, so a fresh install does not replay it needlessly.

INSERT INTO `tblMigrations` (`filename`) VALUES ('249_portal_check_page.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 250_translation_spend_per_organisation.sql (#765) ──────────────────
-- The `siteID` column and its index are declared above, on the table itself.

INSERT INTO `tblMigrations` (`filename`) VALUES ('250_translation_spend_per_organisation.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 251_member_language_is_a_choice.sql (#763) ─────────────────────────
-- `tblUsers.locale` is declared above with no default, which is the whole of
-- what that migration changes for a FRESH install. Its other statement empties
-- rows still holding the old `'en'` default, and a fresh install has none.

INSERT INTO `tblMigrations` (`filename`) VALUES ('251_member_language_is_a_choice.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 252_wall_clock_columns_say_so.sql (#777) ───────────────────────────
-- The two comments are declared above, on the columns themselves.

INSERT INTO `tblMigrations` (`filename`) VALUES ('252_wall_clock_columns_say_so.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 253_scheduled_jobs_record_their_runs.sql (#775) ────────────────────
-- `tblScheduledJobRun` is declared above, beside the mail route state it
-- generalises. A fresh install starts with the table EMPTY on purpose: a job
-- with no row reads as "nothing is known yet" rather than as a warning
-- (D-071), and writing a row at install time would say a job had run when
-- nobody knows whether it has.

INSERT INTO `tblMigrations` (`filename`) VALUES ('253_scheduled_jobs_record_their_runs.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 254_translation_counts_requests.sql (#762) ─────────────────────────
-- `tblTranslationUsage` and the `translation.monthCallCap` setting are declared
-- above, beside the rest of translation. The migration's backfill reads the
-- cache, which is empty on a fresh install, so there is nothing to carry here.

INSERT INTO `tblMigrations` (`filename`) VALUES ('254_translation_counts_requests.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 255_outside_services.sql (#778) ────────────────────────────────────
-- The three `privacy.outside.*` settings, `tblUserOutsideServicePref` and the
-- four addresses are declared above, beside the member's translation choice.
-- A fresh install has no member and no organisation row to carry.

INSERT INTO `tblMigrations` (`filename`) VALUES ('255_outside_services.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 256_translation_cache_knows_its_source.sql (#799) ──────────────────
-- The `sourceHash` column is declared above, on `tblContentTranslation`
-- itself. A fresh install has no cached translation, so nothing is carried.

INSERT INTO `tblMigrations` (`filename`) VALUES ('256_translation_cache_knows_its_source.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 257_registration_retention_ceiling.sql (#816) ──────────────────────
-- The `events.registrationRetentionMaxDays` setting is seeded above, beside the
-- registration period it bounds (the "from 191" block). The page that sets
-- both is reached at these two addresses.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/settings/registrations',      'admin/settings/registrations/index.php', 1),
    ('admin/settings/registrations/save', 'admin/settings/registrations/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('257_registration_retention_ceiling.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 258_events_show_on_website.sql (#493, P1) ──────────────────────────
-- The three `tblEvents` columns are declared above, on the table itself. A
-- fresh install has no event, so nothing is carried. Here: the installation's
-- rule for copied-in events (D-080/D-081, the stricter 'event' as the default),
-- the Website Editor role for every organisation that exists (one more is
-- seeded later by `Roles::seedStandardSet()` whenever an organisation is
-- added), and the address of the form that sets the rule.

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'public.events.copiedRule', 'event', 'event', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`, `description`, `isStandard`)
SELECT s.`siteID`, 'website_editor', 'Website Editor',
       'Holds "Choose what appears on the public website": can choose which noticeboard posters are on the public website, and when',
       1
FROM `tblSites` s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblRoles` r
    WHERE r.`siteID` = s.`siteID` AND r.`roleKey` = 'website_editor'
);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/calendar/feeds/website-rule', 'admin/calendar/feeds-website-rule.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('258_events_show_on_website.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 259_new_events_start_members_only.sql (D-079) ───────────────────────
-- `tblEvents.isPublic` is declared above with DEFAULT 0. Nothing to carry: a
-- fresh install has no event.
INSERT INTO `tblMigrations` (`filename`) VALUES ('259_new_events_start_members_only.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 260_noticeboard_posters_on_public_website.sql (#493, P2a) ───────────
-- The three `tblNoticeboardPosters` columns are declared above, on the table
-- itself. A fresh install has no poster. Here: the address of the page that
-- sets them.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/website', 'noticeboard/website.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('260_noticeboard_posters_on_public_website.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 261_noticeboard_foyer_slideshow.sql (#493, P2b; D-086) ──────────────
CREATE TABLE IF NOT EXISTS `tblNoticeboardFoyer` (
    `siteID`    INT       NOT NULL COMMENT 'The ONE organisation this foyer link shows (#493 P2b). One link per organisation.',
    `token`     CHAR(48)  NOT NULL COMMENT 'The secret in the foyer slideshow''s address: 48 lower-case hex characters from random_bytes(24). Replacing it stops the old address at once. Checked only by Portal\\Core\\NoticeboardFoyer.',
    `createdAt` DATETIME  NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'A moment on the database server''s clock: when this link was made or last replaced. Nothing compares it; who did it is in the activity log.',
    `slideSeconds` TINYINT DEFAULT NULL COMMENT 'How many seconds this foyer screen shows each slide, 6 to 30. NULL = twelve, as every screen did before this column (#1257, B1).',
    `showQr` TINYINT NOT NULL DEFAULT 0 COMMENT '1 = a small QR code in the corner of a slide whose notice is already on the public website (never for any other notice). 0 = none (#1257, B1).',
    PRIMARY KEY (`siteID`),
    UNIQUE KEY `uq_foyer_token` (`token`),
    CONSTRAINT `fk_foyer_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='The noticeboard foyer slideshow''s secret link, one per organisation (#493 P2b)';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'noticeboard.foyer.permitted', 'public', 'public', 0),
    (NULL, 'noticeboard.foyer.shows',     'public', 'public', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/foyer',       'noticeboard/foyer.php',       0),
    ('noticeboard/foyer/setup', 'noticeboard/foyer-setup.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('261_noticeboard_foyer_slideshow.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 262_public_website_setup.sql (#493, P3; D-085, D-093, D-094, D-095) ─
-- The optional public address per organisation (no two may share one; since
-- migration 276, no two may share an APPROVED one — D-121), the
-- installation's framing switch ('yes' by default), the Website Set-up role for
-- every organisation that exists (one more is seeded by
-- `Roles::seedStandardSet()` whenever an organisation is added; granted to
-- nobody), and the three addresses of Admin → Public website.
CREATE TABLE IF NOT EXISTS `tblPublicHosts` (
    `siteID`       INT          NOT NULL COMMENT 'The ONE organisation this public address belongs to (#493 P3, D-095). One address per organisation.',
    `hostName`     VARCHAR(253) NOT NULL COMMENT 'The public address for the organisation''s public pages: a host name only, lower case, letters a to z, digits, hyphens and dots (a name with other letters in its xn-- form). Checked by Portal\\Core\\PublicWebsiteSetup::checkPublicHost(), and again whenever it is read.',
    `changedAtUtc` DATETIME     NOT NULL COMMENT 'A moment in UTC, written with UTC_TIMESTAMP(): when this address was last set. Nothing compares it; who set it is in the activity log.',
    -- The two approval columns come from migration 263 (D-101); a fresh
    -- install gets them here, in the table's final shape, and 263's guarded
    -- ALTERs replay as no-ops.
    `approvedAtUtc` DATETIME    NULL DEFAULT NULL COMMENT 'A moment in UTC, written with UTC_TIMESTAMP(): when the installation''s global administrator approved this public address (D-101). NULL = not approved, and then the address does NOTHING: it is not the public door. Saving or changing the address empties it.',
    `approvedByID` INT          NULL DEFAULT NULL COMMENT 'FK to tblUsers: the installation''s global administrator who approved this public address (D-101); NULL when not approved, or when that account is gone. Who approved or withdrew is also in the activity log.',
    -- #895, D-121 (migration 276): a name is unique only once APPROVED. Any
    -- number of organisations may REQUEST one name; the installation's global
    -- administrator approves one, and the database refuses a second approval.
    -- `approvedHost` is empty for a row only requested, and a unique key
    -- stands aside for an empty value (#487) — which is exactly the rule
    -- wanted here. VIRTUAL because nothing needs it stored (migration 276
    -- says why the usual STORED objection, ERROR 1215, does not apply).
    `approvedHost` VARCHAR(253) AS (IF(`approvedAtUtc` IS NULL, NULL, `hostName`)) VIRTUAL COMMENT 'Worked out by the database (#895, D-121): the host name while the address is APPROVED, and empty while it is only requested. Exists so uq_public_host_approved can make an approved name unique while letting any number of organisations request one. VIRTUAL: it is worked out from two columns of the same row and never needs storing; the unique key keeps its own copy.',
    PRIMARY KEY (`siteID`),
    UNIQUE KEY `uq_public_host_approved` (`approvedHost`),
    KEY `idx_public_host_name` (`hostName`),
    CONSTRAINT `fk_public_host_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_public_host_approver` FOREIGN KEY (`approvedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Each organisation''s optional public address for its public pages; several may request one name, only one may be approved for it (#493 P3, D-095, D-121)';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'public.frame.permitted', 'yes', 'yes', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`, `description`, `isStandard`)
SELECT s.`siteID`, 'website_setup', 'Website Set-up',
       'Holds "Set up the public website": records the main website and public address, and chooses which outside websites may show the public pages in a frame',
       1
FROM `tblSites` s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblRoles` r
    WHERE r.`siteID` = s.`siteID` AND r.`roleKey` = 'website_setup'
);

-- A hand-made role of this key that NOBODY holds is marked standard; one that
-- somebody holds is left as it is (migration 262's header says why).
UPDATE `tblRoles` r
   SET r.`isStandard` = 1
 WHERE r.`roleKey` = 'website_setup' AND r.`isStandard` <> 1
   AND NOT EXISTS (SELECT 1 FROM `tblUserRoles` ur WHERE ur.`roleID` = r.`roleID`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/public-website',       'admin/public-website/index.php', 1),
    ('admin/public-website/save',  'admin/public-website/save.php',  1),
    ('admin/public-website/check', 'admin/public-website/check.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('262_public_website_setup.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 263_public_door.sql (#493, P4a; D-056, D-087, D-097) ───────────────
-- Each organisation's public door name. A row means the door is ON; no row
-- means it is off, which is how every organisation starts (D-097). The
-- installation's D-087 limit for test copies is seeded 'testers', the stricter;
-- the organisation's own choice is not seeded (no row means 'testers').
CREATE TABLE IF NOT EXISTS `tblPublicDoorNames` (
    `siteID`       INT      NOT NULL COMMENT 'The ONE organisation whose public door this is (#493 P4a, D-097). A row here means the door is switched ON; no row means it is off.',
    `publicName`   CHAR(24) NOT NULL COMMENT 'The organisation''s public name in its door addresses (/w/{name}/...): 24 lower-case hex characters made by the portal from random_bytes(12), never typed by anybody. Not a secret: it is pasted into public websites. Replacing it stops every old copy at once. Checked again by Portal\\Core\\PublicWebsiteSetup whenever it is read.',
    `changedAtUtc` DATETIME NOT NULL COMMENT 'A moment in UTC, written with UTC_TIMESTAMP(): when the door was turned on or its name last replaced. Nothing compares it; who did it is in the activity log.',
    PRIMARY KEY (`siteID`),
    UNIQUE KEY `uq_public_door_name` (`publicName`),
    CONSTRAINT `fk_public_door_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Each organisation''s public door name; a row means the door is on (#493 P4a, D-097)';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'public.door.testCopies.permitted', 'testers', 'testers', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

-- D-101: the two approval columns of tblPublicHosts are declared in that
-- table's CREATE above, so a fresh install has the final shape; migration 263
-- adds them to an existing database with information_schema guards.

INSERT INTO `tblMigrations` (`filename`) VALUES ('263_public_door.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 264_old_widget_removed.sql (#493, P4b; D-084) ───────────────────────
-- The old countdown widget's two public addresses are gone (the door's script,
-- /w/{name}/door.js, is the countdown now), and the `widget` address 189
-- removed is removed again for a database restored from before 189. Each is
-- matched on BOTH the address and its target. The seed block for migration
-- 111 above no longer adds the two countdown rows; this DELETE is for an older
-- database that already holds them. See the migration for the full reasoning.
DELETE FROM `tblRoutes`
WHERE `routeKey` = 'widget/countdown.json'
  AND `targetFile` = 'widget/countdown-json.php';

DELETE FROM `tblRoutes`
WHERE `routeKey` = 'widget/countdown'
  AND `targetFile` = 'widget/countdown-preview.php';

DELETE FROM `tblRoutes`
WHERE `routeKey` = 'widget'
  AND `targetFile` = 'calendar/widget.php';

INSERT INTO `tblMigrations` (`filename`) VALUES ('264_old_widget_removed.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 268_newsletter_links.sql (#620) ────────────────────────────────────
-- The links each newsletter contains. The click counter's link carries a
-- random token for one of these rows and forwards ONLY to the address stored
-- there, never to an address the request names. See the migration for why a
-- stored list and not a signature, and what happens to links already sent.
CREATE TABLE IF NOT EXISTS `tblNewsletterLink` (
    `linkID`       INT           NOT NULL AUTO_INCREMENT,
    `newsletterID` INT           NOT NULL COMMENT 'The newsletter this link is in. A token is honoured only together with this number.',
    `linkToken`    CHAR(32)      NOT NULL COMMENT 'Random, 32 lower-case hex characters from random_bytes(16), made by Newsletter::linkToken(). The counted link in the e-mail carries this, never the address.',
    `targetUrl`    VARCHAR(2048) NOT NULL COMMENT 'The http or https address the newsletter links to, exactly as it was in the newsletter (HTML entities decoded). Checked again by Newsletter::isForwardable() whenever it is read.',
    `targetHash`   CHAR(64)      NOT NULL COMMENT 'SHA-256 of targetUrl, in hex: what the unique key compares, because a 2048-character column is too long to index.',
    `createdAt`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the link was first recorded, by the server clock. Nothing compares it.',
    PRIMARY KEY (`linkID`),
    UNIQUE KEY `uq_nll_token` (`linkToken`),
    UNIQUE KEY `uq_nll_newsletter_target` (`newsletterID`, `targetHash`),
    CONSTRAINT `fk_nll_newsletter` FOREIGN KEY (`newsletterID`) REFERENCES `tblNewsletter` (`newsletterID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='The links each newsletter contains; the click counter forwards only to these (#620)';

INSERT INTO `tblMigrations` (`filename`) VALUES ('268_newsletter_links.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 269_expense_approver_role_description.sql (#648) ───────────────────
-- The "from 202" block above seeds the Expense Approver role with migration
-- 202's sentence, "Approves or rejects expense claims", which was never true on
-- its own and stopped describing the role at all with #648 (D-103). Rewritten
-- here only where it is still that sentence, exactly as the migration does.
UPDATE `tblRoles`
   SET `description` = 'Downloads the expense claims spreadsheet for the departments they approve for. Deciding and opening claims comes from being a department''s lead or approver.'
 WHERE `roleKey` = 'approver'
   AND `description` = 'Approves or rejects expense claims';

INSERT INTO `tblMigrations` (`filename`) VALUES ('269_expense_approver_role_description.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 270_sign_in_version.sql (#598) ──────────────────────────────────────
-- The column (tblUsers.signInVersion) and the two tblActivityLogs indexes
-- are written into their CREATE TABLE statements above; this is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('270_sign_in_version.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 271_attendance_reports_permission.sql (#529; D-106) ─────────────────
-- Who sees an organisation's attendance totals is a PERMISSION now
-- (`attendance.reports`), shipped pointing at this new standard role, which
-- nobody holds until an organisation grants it. The three-choice setting it
-- replaces is deleted here, after the "from 200" block above seeded it, so a
-- fresh install ends exactly where an upgraded one does. See the migration.
INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`, `description`, `isStandard`)
SELECT s.`siteID`, 'attendance_coordinator', 'Attendance Coordinator',
       'Holds "See the attendance totals": opens the attendance reports page and the attendance spreadsheet download',
       1
FROM `tblSites` s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblRoles` r
    WHERE r.`siteID` = s.`siteID` AND r.`roleKey` = 'attendance_coordinator'
);

UPDATE `tblRoles` r
   SET r.`isStandard` = 1
 WHERE r.`roleKey` = 'attendance_coordinator' AND r.`isStandard` <> 1
   AND NOT EXISTS (SELECT 1 FROM `tblUserRoles` ur WHERE ur.`roleID` = r.`roleID`);

DELETE FROM `tblSettings` WHERE `settingKey` = 'attend.reports.visibleTo';

INSERT INTO `tblMigrations` (`filename`) VALUES ('271_attendance_reports_permission.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 272_worker_name_kept_on_care_records.sql (#703; D-016, D-110, D-111) ─
-- Five columns, each declared in its own table above: `tblCareVisit`'s
-- `visitedByName`, `tblDbsChecks`' `recordedByName`, `tblCareCase`'s
-- `openedByName`, and `tblKidCheckins`' `checkedInByName` and
-- `checkedOutByName`; and a true comment on `tblCareVisit.visitedByID`. They
-- hold the NAME of the worker who made a pastoral visit, recorded a DBS check,
-- opened a care case or checked a child in or out, written when the record is
-- made, and an erasure KEEPS them (the owner's decisions D-016, D-110, D-111;
-- D-113 keeps the account number beside them). The migration also copies
-- names into records that already existed; a database built from this script
-- has no such records, so there is nothing to copy here, and the migration's
-- copy touches only empty names when the installer replays it.

INSERT INTO `tblMigrations` (`filename`) VALUES ('272_worker_name_kept_on_care_records.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 273_no_built_in_time_zone.sql (#782) ───────────────────────────────
-- tblLivestreamSchedule.timezone and tblVenues.timezone are written above with
-- no default, and portal.sabbath.timezone is seeded empty; this is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('273_no_built_in_time_zone.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 274_no_built_in_place.sql (#935) ───────────────────────────────────
-- tblVenues.countryCode is written above with no default, and
-- portal.sabbath.location_lat / location_lng are seeded empty; this is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('274_no_built_in_place.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 275_group_meeting_place_map_agreement.sql (#809; D-120, D-123) ─────
-- Written above in the tables themselves: tblSmallGroups.hostUserID (the
-- member whose home the usual meeting place is, D-124), placeEnteredByID (who
-- typed it in, a record only), placeMapAgreed (that HOST's agreement to a map)
-- and notAHome (marked "not anybody's home", D-128), with the links
-- fk_sg_host and fk_sg_place_enterer; the table tblSmallGroupPlaces (the homes
-- a group takes turns meeting in, each with the same four columns of its own);
-- and tblSmallGroupMeetings.placeID with fk_sgmt_place (which of those a
-- meeting was held in). Every existing group
-- starts with nobody recorded and no agreement, so no map, which is the safe
-- reading; a database built from this script has no existing groups. Below:
-- the two addresses that add, change and remove a place.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('small-groups/place',        'small-groups/place.php',        1),
    ('small-groups/place-save',   'small-groups/place-save.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('275_group_meeting_place_map_agreement.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 276_public_address_unique_on_approval.sql (#895, D-121) ────────────
-- tblPublicHosts is written above in its final shape: the worked-out column
-- `approvedHost`, the unique key on it, and an ordinary key on `hostName` in
-- place of the old unique one. This is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('276_public_address_unique_on_approval.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 277_public_events_without_end_time.sql (#882, D-129) ───────────────
-- How long an event with no end time stays on the public website's list:
-- 'day' (until the end of its day on its own clock) or a number of minutes.
-- The installation's row is the default; an organisation's own row is its
-- choice, made on Admin, Public website. See the migration.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'public.events.noEndListedFor', 'day', 'day', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('277_public_events_without_end_time.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 278_expense_receipt_route.sql (#867) ───────────────────────────────
-- The `expenses/receipt` address is written above, in the Expenses block of
-- the routes; this is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('278_expense_receipt_route.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 279_no_built_in_country.sql (#942, D-133) ──────────────────────────
-- tblSmallGroups.countryCode is written above with an EMPTY default, and
-- org.address.countryCode is seeded empty; this is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('279_no_built_in_country.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 282_no_built_in_currency.sql (#966, D-133) ─────────────────────────
-- The nine `currency` columns are written above with NO default, org.currency
-- is seeded empty, and the four per-app currency settings are not seeded at
-- all. The migration's other two steps (carrying an old installation's one
-- currency into org.currency, and deleting the four old keys) have nothing to
-- act on in a fresh install; this is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('282_no_built_in_currency.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 283_every_amount_keeps_its_currency.sql (#966, D-139) ─────────────
-- Every money table above carries a `currency` beside its amount, and an
-- expense line its quotedCurrency and quotedLineTotal. A fresh install holds no
-- rows for the migration's fills to act on; this is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('283_every_amount_keeps_its_currency.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 286_erasure_by_visitor_address.sql (#964, D-140) ──────────────────
-- tblErasureRequest.subjectKind is written above, in the GDPR erasure block.
-- Every request that already exists is an account's, which is the column's
-- default; this is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('286_erasure_by_visitor_address.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 287_scheduled_jobs_count_unfinished_runs.sql (#817) ───────────────
-- tblScheduledJobRun.unfinishedSinceUtc and .unfinishedRuns are written above,
-- in the table itself. A fresh install starts with the table EMPTY (D-071), so
-- the migration's carry-over of an existing unfinished run has nothing to act
-- on; this is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('287_scheduled_jobs_count_unfinished_runs.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 288_email_log_site_comment.sql (#1040) ─────────────────────────────
-- tblEmailLog.siteID's comment is written above, in the table itself; the
-- migration rewrites only that comment on a database that already exists.
-- This is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('288_email_log_site_comment.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 289_task_reminder_wall_clock_comment.sql (#1041) ───────────────────
-- tblTasks.reminderDate's comment is written above, in the table itself; the
-- migration rewrites only that comment on a database that already exists.
-- This is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('289_task_reminder_wall_clock_comment.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 290_geocode_cache_keeps_no_address.sql (#1037) ─────────────────────
-- tblGeocodeCache is written above without queryText and formatted. A fresh
-- install holds no cache rows for the migration's delete to act on. The
-- migration also seeds how long a remembered map answer is kept (D-182),
-- installation-wide, a year by default; each organisation may choose a
-- shorter figure on Admin, Maintenance, Retention (GeocodeCacheRetention).
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'geo.cache.retentionDays', '365', '365', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);
INSERT INTO `tblMigrations` (`filename`) VALUES ('290_geocode_cache_keeps_no_address.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 292_expense_claim_pdf_route.sql (#954) ─────────────────────────────
-- The `expenses/claim-pdf` address is written above, in the Expenses block of
-- the routes; this is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('292_expense_claim_pdf_route.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 294_sso_new_accounts_setting.sql (#1042) ───────────────────────────
-- One setting (`auth.sso.createAccounts`, in the auth block) and one address
-- (`admin/integrations/sso-accounts-save`, beside the other Integrations
-- addresses), both declared above. Nothing else.
INSERT INTO `tblMigrations` (`filename`) VALUES ('294_sso_new_accounts_setting.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 295_network_address_period.sql (#1019) ─────────────────────────────
-- The setting is seeded above beside the activity log's, and the two column
-- comments are written in their tables; this is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('295_network_address_period.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 296_publisher_website_setting.sql (#863) ───────────────────────────
-- The `product.publisherUrl` row is seeded above, beside the other product
-- brand settings; this is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('296_publisher_website_setting.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 297_account_merge_preview.sql (#1064, D-185) ───────────────────────
-- The address of Admin, Users, Merge two accounts: a preview that counts what
-- merging a duplicate account would move and changes nothing. The permission it
-- needs, `accounts.merge`, is declared in code (Portal\Core\Capabilities) and
-- needs no row until an organisation re-points it.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/users/merge', 'admin/users/merge.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);
INSERT INTO `tblMigrations` (`filename`) VALUES ('297_account_merge_preview.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 299_account_merge_requests.sql (#1064, D-190) ──────────────────────
-- A merge completes only when the person agrees from BOTH accounts. The request
-- and its two sides; the same text as the migration, which must agree.
CREATE TABLE IF NOT EXISTS `tblAccountMergeRequest` (
    `requestID`        INT          NOT NULL AUTO_INCREMENT,
    `siteID`           INT          NOT NULL COMMENT 'The organisation the administrator started the request in',
    `requestedByID`    INT          DEFAULT NULL COMMENT 'The administrator who started it. Never one of the two accounts (refused)',
    `requestedAtUtc`   DATETIME     NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(): when it was started',
    `expiresAtUtc`     DATETIME     NOT NULL COMMENT 'A MOMENT IN UTC: after this nobody can agree to it (AccountMerge::REQUEST_DAYS)',
    `notBeforeUtc`     DATETIME     NOT NULL COMMENT 'A MOMENT IN UTC: nobody can agree to it before this, 7 days after the start notice was sent (D-200, AccountMerge::WAIT_DAYS)',
    `status`           ENUM('waiting','completed','cancelled') NOT NULL DEFAULT 'waiting' COMMENT 'waiting: open. completed: merged. cancelled: by either account or an administrator',
    `browserTokenHash` CHAR(64)     DEFAULT NULL COMMENT 'SHA-256 of the random token the FIRST agreement put in a cookie; the token itself is never stored. Emptied on completion',
    `movedSignIns`     TINYINT(1)   DEFAULT NULL COMMENT 'Whether the person ticked to bring the duplicate''s Microsoft or Google sign-ins and passkeys. NULL until completed',
    `cancelledBy`      ENUM('person','administrator') DEFAULT NULL COMMENT 'Who cancelled it, when it was cancelled',
    `finishedAtUtc`    DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC: when it was completed or cancelled',
    PRIMARY KEY (`requestID`),
    KEY `idx_amr_site_status` (`siteID`, `status`),
    CONSTRAINT `fk_amr_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_amr_requester` FOREIGN KEY (`requestedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='A request to merge two accounts that belong to one person; completes only when the person agrees from both (#1064, D-190)';

CREATE TABLE IF NOT EXISTS `tblAccountMergeSide` (
    `sideID`          INT        NOT NULL AUTO_INCREMENT,
    `requestID`       INT        NOT NULL COMMENT 'The request this side belongs to',
    `userID`          INT        NOT NULL COMMENT 'One of the two accounts',
    `side`            ENUM('kept','duplicate') NOT NULL COMMENT 'kept: the account that stays. duplicate: the one merged into it and closed',
    `confirmedAtUtc`  DATETIME   DEFAULT NULL COMMENT 'A MOMENT IN UTC: when the person, signed in as this account with a fresh proof, agreed. Cleared when the other side restarts',
    `formerEmail`     VARCHAR(255) DEFAULT NULL COMMENT 'The DUPLICATE side only, written when the merge completes: the e-mail address it held before it was closed, so an erasure of the kept account can still find mail sent to that address (send log, waiting mail). Emptied when that erasure request closes (GdprEraser::closeRequest), never earlier, so a retried run can still search by it',
    `formerEarlierEmails` MEDIUMTEXT DEFAULT NULL COMMENT 'The DUPLICATE side only, written when the merge completes: the JSON list of addresses it had held before its last one (tblUsers.earlierEmails), to which start notices went. Kept for the same reason as formerEmail and emptied at the same point, when the erasure request closes; the account row''s own list is emptied at merge',
    PRIMARY KEY (`sideID`),
    UNIQUE KEY `uq_ams_request_side` (`requestID`, `side`),
    UNIQUE KEY `uq_ams_request_user` (`requestID`, `userID`),
    KEY `idx_ams_user` (`userID`),
    CONSTRAINT `fk_ams_request` FOREIGN KEY (`requestID`) REFERENCES `tblAccountMergeRequest` (`requestID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ams_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='The two accounts of a merge request, and when each agreed (#1064)';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/users/merge/start',  'admin/users/merge-start.php',  1),
    ('admin/users/merge/cancel', 'admin/users/merge-cancel.php', 1),
    ('account/merge',            'account/merge.php',            1),
    ('account/merge/save',       'account/merge-save.php',       1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);
INSERT INTO `tblMigrations` (`filename`) VALUES ('299_account_merge_requests.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 298_member_limits.sql (#989, #992; D-171, D-172) ───────────────────
-- tblRotaSwapRequest.createdAtUtc is written above, in the table itself. A
-- fresh install holds no requests for the migration to leave empty. Here: the
-- three limits, installation-wide, each at its built-in default (one open swap
-- request waiting per duty, ten swap requests per member per day, and 10,000.00
-- as the largest online gift, which was the fixed figure before), and the two
-- addresses of Admin, Settings, Member limits, where an organisation may set a
-- lower figure and a global administrator the installation's.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'rota.swap.maxOpenPerDuty',   '1',       '1',       0),
    (NULL, 'rota.swap.maxRequestsPerDay', '10',     '10',      0),
    (NULL, 'giving.online.maxGift',      '1000000', '1000000', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/settings/member-limits',      'admin/settings/member-limits/index.php', 1),
    ('admin/settings/member-limits/save', 'admin/settings/member-limits/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);
INSERT INTO `tblMigrations` (`filename`) VALUES ('298_member_limits.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 300_suggestion_cancelled_or_postponed_while_waiting.sql (#1081; D-197, D-198)
-- tblEvents.cancelledWhileWaiting and postponedWhileWaiting are written above,
-- in the table itself. A fresh install holds no suggestions for the migration
-- to mark. This is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('300_suggestion_cancelled_or_postponed_while_waiting.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 301_exchange_rates.sql (#993; D-173, D-192) ────────────────────────
-- The three tables, the `exchangeRates.fetch` setting and the two addresses are
-- written above, beside the translation tables; this is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('301_exchange_rates.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 302_provider_spend_in_its_own_currency.sql (#993; D-173, D-192, D-194) ──
INSERT INTO `tblMigrations` (`filename`) VALUES ('302_provider_spend_in_its_own_currency.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 303_event_place_not_a_home.sql (#1088; D-120, D-128, D-183) ────────
-- tblEvents.locationNotAHome is written above, in the table itself. This is
-- the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('303_event_place_not_a_home.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 305_membership_leaving_date.sql (#934; D-211) ──────────────────────
-- tblUserSites.leftAtUtc is written above, in the table itself. This is the
-- record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('305_membership_leaving_date.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 306_two_job_tokens_secret.sql (#1154) ──────────────────────────────
-- The two seed rows above now carry the secret mark. This is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('306_two_job_tokens_secret.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 307_local_transcription_program.sql (#1172) ────────────────────────
-- The two local-route seed rows above carry the new shipped values. This is
-- the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('307_local_transcription_program.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 308_noticeboard_revision_overlay_deleted_at.sql (#1162) ─────────────
-- The three columns are in tblNoticeboardPosters' CREATE TABLE above.
INSERT INTO `tblMigrations` (`filename`) VALUES ('308_noticeboard_revision_overlay_deleted_at.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 309_calendar_pages.sql ─────────────────────────────────────────────
-- The route seeds above already leave out the removed overrides handler. This
-- is the record. (308 belongs to another piece of work.)
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('calendar/year-planner', 'calendar/year-planner.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = 1;

INSERT INTO `tblMigrations` (`filename`) VALUES ('309_calendar_pages.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 310_sign_in_address_limit.sql (people sweep P8) ────────────────────
-- The seed row above carries the new shipped value (25). This is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('310_sign_in_address_limit.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 311_remove_unread_passkey_setting.sql (people sweep P10) ───────────
-- `auth.passkeySupport` is no longer seeded. This is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('311_remove_unread_passkey_setting.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 312_admin_two_step_setting.sql (D-241) ─────────────────────────────
-- The seed row is above, with the other sign-in settings. This is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('312_admin_two_step_setting.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 315_service_plan_editor_permission.sql ──────────────────────────────
-- Who may change or publish a service plan is a permission
-- (`serviceplans.edit`), shipped pointing at this new standard role, which
-- nobody holds until an organisation grants it. See the migration.
INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`, `description`, `isStandard`)
SELECT s.`siteID`, 'service_plan_editor', 'Service Plan Editor',
       'Holds "Edit and publish service plans": creates and changes the run sheet for a service, and can put it on the public web',
       1
FROM `tblSites` s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblRoles` r
    WHERE r.`siteID` = s.`siteID` AND r.`roleKey` = 'service_plan_editor'
);

UPDATE `tblRoles` r
   SET r.`isStandard` = 1
 WHERE r.`roleKey` = 'service_plan_editor' AND r.`isStandard` <> 1
   AND NOT EXISTS (SELECT 1 FROM `tblUserRoles` ur WHERE ur.`roleID` = r.`roleID`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('315_service_plan_editor_permission.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 338_document_link_permission.sql (D-250) ─────────────────────────────
INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`, `description`, `isStandard`)
SELECT s.`siteID`, 'document_linker', 'Document Linker',
       'Holds "Link files into Documents": connects their own OneDrive or Google Drive and adds a link to one of their files to the Documents library',
       1
FROM `tblSites` s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblRoles` r
    WHERE r.`siteID` = s.`siteID` AND r.`roleKey` = 'document_linker'
);

UPDATE `tblRoles` r
   SET r.`isStandard` = 1
 WHERE r.`roleKey` = 'document_linker' AND r.`isStandard` <> 1
   AND NOT EXISTS (SELECT 1 FROM `tblUserRoles` ur WHERE ur.`roleID` = r.`roleID`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('338_document_link_permission.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 320_project_pledge_cancel.sql (money sweep P5) ─────────────────────
-- The two columns and their key are in tblProjectPledge above. This is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('320_project_pledge_cancel.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 321_giving_entry_refunded.sql (money sweep P8) ─────────────────────
-- The column is in tblGivingEntry above. This is the record.
INSERT INTO `tblMigrations` (`filename`) VALUES ('321_giving_entry_refunded.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 322_expense_dead_settings.sql (money sweep P9) ─────────────────────
DELETE FROM `tblSettings` WHERE `settingKey` IN (
    'expenses.allowMultipleApprovers', 'expenses.autoGeneratePDF',
    'expenses.showInlineLogsInDashboard', 'expenses.reminder.throttleHours',
    'expenses.email.fromAddress', 'expenses.email.fromName',
    'expenses.email.replyTo', 'expenses.replyToEmail'
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('322_expense_dead_settings.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 327_visitor_dead_settings.sql (#1221) ──────────────────────────────
DELETE FROM `tblSettings` WHERE `settingKey` IN (
    'visitors.coordinator_role',
    'visitors.followup_followup_days',
    'visitors.followup_final_days'
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('327_visitor_dead_settings.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 328_expense_approver_reminder.sql (#1222) ──────────────────────────
-- The column is in tblExpenseClaims above. The setting comes AFTER 322's
-- delete on purpose: 322 removed it while nothing read it.
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
SELECT 'expenses.reminder.throttleHours', '48', 0, '48'
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `tblSettings` WHERE `settingKey` = 'expenses.reminder.throttleHours' AND `siteID` IS NULL
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('328_expense_approver_reminder.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 326_invite_resend_and_sign_in_notice.sql ───────────────────────────
-- The route is in the invitations' own block above. The notice is seeded EMPTY:
-- empty means "show the portal's usual sentence", and an organisation that
-- writes its own gets its own row. A value already there is never touched.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.signin.notice', '', '', 0)
ON DUPLICATE KEY UPDATE `settingKey` = `settingKey`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('326_invite_resend_and_sign_in_notice.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── the two tblEvents venue links that migration 179 adds (#594 item 4) ─────
-- WHY THESE ARE HERE AND NOT BESIDE tblEvents. `tblEvents` is declared near the
-- top of this file; `tblVenues` and `tblVenueRooms` are declared about seven
-- thousand lines BELOW it. A foreign key cannot name a table that does not
-- exist yet, so these two cannot be written inline without reordering the whole
-- file — which is a far bigger change than the gap deserves.
--
-- THE GAP THEY CLOSE. Migration 179 adds `fk_event_venue` and `fk_event_room`.
-- This file did not, so a database built from the install script ALONE lacked
-- both, while one upgraded through the migrations had them. The end-to-end
-- harness named exactly that difference in `KNOWN_REPLAY_ONLY_LINKS`, and its
-- own comment says to delete a line from that list when the difference is
-- fixed. This is the same gap `fk_att_sess_event` was for #554, closed the same
-- way in the "from 210_upgrade_gaps.sql" block above.
--
-- WHY EACH ONE NEEDS AN UPDATE IN FRONT OF IT, which is the #554 lesson rather
-- than caution: the installer's "carry on with the existing database" choice
-- runs this file over a database that may already hold an event pointing at a
-- venue or room somebody has since deleted. Without the UPDATE the ALTER is
-- error 1452, and the installer stops at the first error in this file — so a
-- customer choosing "carry on" would be stopped by a row nobody can see. Both
-- columns are already `DEFAULT NULL` and the link is `ON DELETE SET NULL`, so
-- emptying a pointer that names nothing is the same thing the database would
-- have done itself had the link existed when the venue was deleted. On a
-- brand-new database both UPDATEs find nothing.
--
-- `updatedAt` = `updatedAt` keeps the row's "last changed" date, which
-- `ON UPDATE CURRENT_TIMESTAMP` would otherwise move for a change nobody made.

SET @fk_exists := (
    SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA          = DATABASE()
      AND TABLE_NAME            = 'tblEvents'
      AND COLUMN_NAME           = 'venueID'
      AND REFERENCED_TABLE_NAME = 'tblVenues'
);

SET @sql := IF(@fk_exists = 0,
    'UPDATE `tblEvents` SET `venueID` = NULL, `updatedAt` = `updatedAt` WHERE `venueID` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `tblVenues` WHERE `tblVenues`.`venueID` = `tblEvents`.`venueID`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@fk_exists = 0,
    'ALTER TABLE `tblEvents` ADD CONSTRAINT `fk_event_venue` FOREIGN KEY (`venueID`) REFERENCES `tblVenues`(`venueID`) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @fk_exists := (
    SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA          = DATABASE()
      AND TABLE_NAME            = 'tblEvents'
      AND COLUMN_NAME           = 'roomID'
      AND REFERENCED_TABLE_NAME = 'tblVenueRooms'
);

SET @sql := IF(@fk_exists = 0,
    'UPDATE `tblEvents` SET `roomID` = NULL, `updatedAt` = `updatedAt` WHERE `roomID` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `tblVenueRooms` WHERE `tblVenueRooms`.`roomID` = `tblEvents`.`roomID`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@fk_exists = 0,
    'ALTER TABLE `tblEvents` ADD CONSTRAINT `fk_event_room` FOREIGN KEY (`roomID`) REFERENCES `tblVenueRooms`(`roomID`) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- =============================================================================
-- 316: the public welcome form for visitors needs a robot check
-- =============================================================================
-- Adds the setting `visitors.public_capture_needs_robot_check`, on by default.
-- While it is on, /visit refuses to take anything until a bot check (Admin,
-- Captcha) is set up. Setting it to 0 opens the form without one. The code
-- treats a missing row as on, so files that arrive before this runs are safe.
-- Safe to run twice: an existing row is left as it is.
-- =============================================================================
INSERT IGNORE INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'visitors.public_capture_needs_robot_check', '1', '1', 0);

INSERT IGNORE INTO `tblMigrations` (`filename`) VALUES ('316_visitor_form_needs_robot_check.sql');

-- =============================================================================
-- 317: the address /worship
-- =============================================================================
-- Only /worship/plans was registered, so /worship answered "page not found".
-- It now opens the same list. Safe to run twice.
-- =============================================================================
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('worship', 'worship/plans.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT IGNORE INTO `tblMigrations` (`filename`) VALUES ('317_worship_address.sql');

-- =============================================================================
-- 323: Admin, Scheduled jobs
-- =============================================================================
-- The page where a global administrator makes each scheduled job's token and
-- is given the lines to paste into the hosting panel. Safe to run twice.
-- =============================================================================
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/scheduled-jobs',      'admin/scheduled-jobs/index.php', 1),
    ('admin/scheduled-jobs/save', 'admin/scheduled-jobs/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT IGNORE INTO `tblMigrations` (`filename`) VALUES ('323_scheduled_jobs_page_route.sql');

-- =============================================================================
-- 324: the address an organisation's uploaded logo is served from
-- =============================================================================
-- Admin → Organisations takes a logo file now. The sign-in page shows it to
-- people who are not signed in, so the address is not protected. Safe to run
-- twice.
-- =============================================================================
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('brand/logo', 'brand/logo.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT IGNORE INTO `tblMigrations` (`filename`) VALUES ('324_organisation_logo_route.sql');

-- ── from 329_header_logo_only.sql ───────────────────────────────────────────
-- The column is inline in CREATE TABLE `tblSites` above; an existing database
-- gets it from the migration, which the installer replays.
INSERT IGNORE INTO `tblMigrations` (`filename`) VALUES ('329_header_logo_only.sql');

-- ── from 330_copyright_placeholder.sql (#1225) ──────────────────────────────
-- Nothing to do on a new database: organisation 1 is seeded above with no
-- copyright name, which means "the organisation's name".
INSERT IGNORE INTO `tblMigrations` (`filename`) VALUES ('330_copyright_placeholder.sql');
INSERT IGNORE INTO `tblMigrations` (`filename`) VALUES ('331_logo_for_dark_backgrounds.sql');

-- ── from 332_privacy_contact_page.sql (#1236) ──────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/settings/privacy-contact',      'admin/settings/privacy-contact/index.php', 1),
    ('admin/settings/privacy-contact/save', 'admin/settings/privacy-contact/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
SELECT 'privacy.contactPerson', '', 0, ''
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `tblSettings` WHERE `settingKey` = 'privacy.contactPerson' AND `siteID` IS NULL
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('332_privacy_contact_page.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 334_settings_topic_pages.sql (#1240) ──────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('settings/topic-save', 'settings/topic-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('334_settings_topic_pages.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 335_settings_topic_access.sql (#1240) ─────────────────────────────
CREATE TABLE IF NOT EXISTS `tblCapabilityUserGrant` (
    `grantID`       INT         NOT NULL AUTO_INCREMENT,
    `siteID`        INT         NOT NULL COMMENT 'The organisation the person was given it in',
    `capabilityKey` VARCHAR(64) NOT NULL COMMENT 'A key from Capabilities::CAPABILITIES that declares userGrantable, e.g. settings.topic.church',
    `userID`        INT         NOT NULL COMMENT 'The person it was given to',
    `grantedByID`   INT         DEFAULT NULL COMMENT 'The administrator who gave it, or empty where that account has since been erased or removed',
    `grantedAtUtc`  DATETIME    NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP()',
    PRIMARY KEY (`grantID`),
    UNIQUE KEY `uq_capusergrant_site_cap_user` (`siteID`, `capabilityKey`, `userID`),
    KEY `idx_capusergrant_user_site` (`userID`, `siteID`),
    KEY `idx_capusergrant_granter` (`grantedByID`),
    CONSTRAINT `fk_capusergrant_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_capusergrant_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_capusergrant_membership` FOREIGN KEY (`userID`, `siteID`) REFERENCES `tblUserSites`(`userID`, `siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_capusergrant_granter` FOREIGN KEY (`grantedByID`) REFERENCES `tblUsers`(`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='A capability given to one named person in one organisation. Today only the settings.topic.* capabilities can be (#1240)';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('settings/topic-access', 'settings/topic-access.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('335_settings_topic_access.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 336_first_run_choose_apps.sql (#1238) ─────────────────────────────
INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
SELECT 'portal.first_run.steps.choose_apps', '0', 0, '0'
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `tblSettings` WHERE `settingKey` = 'portal.first_run.steps.choose_apps' AND `siteID` IS NULL
);

INSERT INTO `tblMigrations` (`filename`) VALUES ('336_first_run_choose_apps.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 337_linked_files.sql ──────────────────────────────────────────────
-- 🔑 A person's own connection. One row per person, per organisation, per company
--    (UNIQUE below), so connecting again replaces the keys rather than adding a
--    second row. The keys are encrypted with the same routine as every other
--    secret in the portal (encrypt_setting). Deleting the person deletes the row
--    (fk_fla_user), and so does the erasure routine (GdprEraser::catalogue()).
CREATE TABLE IF NOT EXISTS `tblFileLinkAccount` (
    `accountID`               INT          NOT NULL AUTO_INCREMENT,
    `siteID`                  INT          NOT NULL COMMENT 'The organisation the person connected it in',
    `userID`                  INT          NOT NULL COMMENT 'The person whose own account this is',
    `provider`                VARCHAR(20)  NOT NULL COMMENT 'microsoft or google',
    `providerAccountID`       VARCHAR(190) NOT NULL DEFAULT '' COMMENT 'The company''s own number for the account (Microsoft: the drive; Google: the permission id)',
    `accountLabel`            VARCHAR(255) DEFAULT NULL COMMENT 'What the person is shown to know which account it is: the name or e-mail address the company gave',
    `refreshTokenEnc`         TEXT         NOT NULL COMMENT 'Encrypted. Lets the portal ask for a new short-lived key without the person present',
    `accessTokenEnc`          TEXT         DEFAULT NULL COMMENT 'Encrypted. The short-lived key itself',
    `accessTokenExpiresAtUtc` DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC, written with gmdate()',
    `scopes`                  VARCHAR(500) DEFAULT NULL COMMENT 'What the company says the person agreed to',
    `createdAt`               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`accountID`),
    UNIQUE KEY `uq_fla_site_user_provider` (`siteID`, `userID`, `provider`),
    KEY `idx_fla_user` (`userID`),
    CONSTRAINT `fk_fla_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_fla_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='A person''s own connection to Microsoft or Google, so they can pick a file to link into Documents';

-- 🔗 A document that is a link. The file itself is never copied: only its address
--    is kept, here, beside the ordinary tblDocuments row that holds the title,
--    the category and who added it. Deleting the document deletes this row.
CREATE TABLE IF NOT EXISTS `tblDocumentLinks` (
    `linkID`              INT           NOT NULL AUTO_INCREMENT,
    `documentID`          INT           NOT NULL,
    `siteID`              INT           NOT NULL,
    `provider`            VARCHAR(20)   NOT NULL COMMENT 'microsoft or google',
    `webUrl`              VARCHAR(2000) NOT NULL COMMENT 'The address the company gave for opening the file',
    `providerItemID`      VARCHAR(255)  NOT NULL COMMENT 'The company''s own number for the file, kept so the sharing check can be run again',
    `sharingVerdict`      VARCHAR(20)   NOT NULL DEFAULT 'unknown' COMMENT 'anyone, organisation, people or unknown: who could open it when it was last checked',
    `sharingCheckedAtUtc` DATETIME      NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP()',
    `createdAt`           DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`linkID`),
    UNIQUE KEY `uq_doclink_document` (`documentID`),
    KEY `idx_doclink_site` (`siteID`),
    CONSTRAINT `fk_doclink_document` FOREIGN KEY (`documentID`) REFERENCES `tblDocuments`(`documentID`) ON DELETE CASCADE,
    CONSTRAINT `fk_doclink_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='For a document that is a link to a file at Microsoft or Google: where it is, and who could open it when checked';

-- 🛣️ The pages. Clean addresses; the files they point at are under web/_apps/.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('documents/link',                   'documents/link/index.php',               1),
    ('documents/link/microsoft',         'documents/link/microsoft.php',           1),
    ('documents/link/google',            'documents/link/google.php',              1),
    ('documents/link/select',            'documents/link/select.php',              1),
    ('documents/link/confirm',           'documents/link/confirm.php',             1),
    ('documents/link/recheck',           'documents/link/recheck.php',             1),
    ('account/integrations/files',            'account/integrations/files.php',            1),
    ('account/integrations/files/connect',    'account/integrations/files-connect.php',    1),
    ('account/integrations/files/callback',   'account/integrations/files-callback.php',   1),
    ('account/integrations/files/disconnect', 'account/integrations/files-disconnect.php', 1),
    ('admin/integrations/files',         'admin/integrations/files/index.php',     1),
    ('admin/integrations/files/save',    'admin/integrations/files/save.php',      1),
    ('help/linked-files',                'help/linked-files.php',                  0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

-- ⚙️ The installation-wide settings. Linking is OFF until a global administrator
--    switches it on and types in each company's app details. The two secrets are
--    marked sensitive so they are stored encrypted and never shown back.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'fileLinks.enabled',                '0',      '0',      0),
    (NULL, 'fileLinks.microsoft.clientID',     '',       '',       0),
    (NULL, 'fileLinks.microsoft.clientSecret', '',       '',       1),
    (NULL, 'fileLinks.microsoft.tenant',       'common', 'common', 0),
    (NULL, 'fileLinks.google.clientID',        '',       '',       0),
    (NULL, 'fileLinks.google.clientSecret',    '',       '',       1),
    (NULL, 'fileLinks.google.apiKey',          '',       '',       0),
    (NULL, 'fileLinks.google.appID',           '',       '',       0),
    (NULL, 'fileLinks.mode',                   'named',  'named',  0),
    (NULL, 'fileLinks.wideAcknowledged',       '0',      '0',      0),
    (NULL, 'fileLinks.orgMode',                '',       '',       0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('337_linked_files.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- =============================================================================
-- Emergency shutdown (migration 340)
-- =============================================================================

INSERT IGNORE INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/maintenance/emergency', 'admin/maintenance/emergency.php', 1);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'portal.emergency.active', '0', '0', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('340_emergency_shutdown.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('390_document_links.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- 🖼️ Custom logos (migration 350): table and routes are above.
INSERT INTO `tblMigrations` (`filename`) VALUES ('350_custom_logos.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 420_api_user_role.sql (D-250) ───────────────────────────────────────
-- Who may read the API documentation is a permission (`api.docs`), shipped
-- pointing at this new standard role, which nobody holds until an organisation
-- grants it. See the migration.
INSERT INTO `tblRoles` (`siteID`, `roleKey`, `roleName`, `description`, `isStandard`)
SELECT s.`siteID`, 'api_user', 'API User',
       'Holds "Read the API documentation": can open the API documentation page and read how to use the API',
       1
FROM `tblSites` s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblRoles` r
    WHERE r.`siteID` = s.`siteID` AND r.`roleKey` = 'api_user'
);

UPDATE `tblRoles` r
   SET r.`isStandard` = 1
 WHERE r.`roleKey` = 'api_user' AND r.`isStandard` <> 1
   AND NOT EXISTS (SELECT 1 FROM `tblUserRoles` ur WHERE ur.`roleID` = r.`roleID`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('420_api_user_role.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 450_address_suggest.sql ─────────────────────────────────────────────
-- (the setting and route are seeded above; this block carries only the mark)
INSERT INTO `tblMigrations` (`filename`) VALUES ('450_address_suggest.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 421_api_docs_app.sql (D-250) ────────────────────────────────────────
-- The on/off switch of the "API documentation" app. Ships ON.
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'api-docs.enabled', '1', '1', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('421_api_docs_app.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 430_help_user_guides.sql ────────────────────────────────────────────
-- Ten in-app help guides written for everyday users. Open, like the other help pages.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('help/signing-in',                'help/signing-in.php',                0),
    ('help/my-account',                'help/my-account.php',                0),
    ('help/phone-and-offline',         'help/phone-and-offline.php',         0),
    ('help/finding-things',            'help/finding-things.php',            0),
    ('help/news-and-updates',          'help/news-and-updates.php',          0),
    ('help/people-and-community',      'help/people-and-community.php',      0),
    ('help/serving-and-planning',      'help/serving-and-planning.php',      0),
    ('help/files-and-media',           'help/files-and-media.php',           0),
    ('help/giving-and-pledges',        'help/giving-and-pledges.php',        0),
    ('help/children-visitors-and-care','help/children-visitors-and-care.php',0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('430_help_user_guides.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 440_help_admin_guides.sql ───────────────────────────────────────────
-- Ten in-app help guides written for administrators. Protected, like help/admin-first-steps.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('help/admin-people-and-roles',    'help/admin-people-and-roles.php',    1),
    ('help/admin-settings',            'help/admin-settings.php',            1),
    ('help/admin-apps',                'help/admin-apps.php',                1),
    ('help/admin-branding',            'help/admin-branding.php',            1),
    ('help/admin-sign-in',             'help/admin-sign-in.php',             1),
    ('help/admin-integrations',        'help/admin-integrations.php',        1),
    ('help/admin-api-and-alerts',      'help/admin-api-and-alerts.php',      1),
    ('help/admin-safety',              'help/admin-safety.php',              1),
    ('help/admin-privacy',             'help/admin-privacy.php',             1),
    ('help/admin-running-the-portal',  'help/admin-running-the-portal.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('440_help_admin_guides.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 400_directory_sync.sql ─────────────────────────────────────────────
-- 🗂️ Directory sync (migration 400). `tblDirectorySync` is one row per
--    organisation: whether the sync is off, preview only or on, the most
--    switch-offs one run may make, and COUNTS from the last run (never a name
--    or an e-mail address). A missing row means off.
CREATE TABLE IF NOT EXISTS `tblDirectorySync` (
    `siteID`          INT         NOT NULL,
    `syncMode`        VARCHAR(8)  NOT NULL DEFAULT 'off' COMMENT 'off | preview | on',
    `switchOffCap`    INT         NOT NULL DEFAULT 20 COMMENT 'The most people one run may switch off; past it the run switches off nobody. 1 to 100',
    `lastSeenCount`   INT         DEFAULT NULL COMMENT 'How many directory people the last good read returned; a read under half of it is refused',
    `lastRunAt`       DATETIME    DEFAULT NULL COMMENT 'When the last run finished, on the database clock',
    `lastOutcome`     VARCHAR(20) DEFAULT NULL COMMENT 'A fixed word: done, preview, empty, shrunk, over_cap, no_token, no_permission, unreachable, bad_answer, not_set_up, could_not_read',
    `lastSwitchedOff` INT         NOT NULL DEFAULT 0,
    `lastWouldSwitchOff` INT      NOT NULL DEFAULT 0,
    `lastHeldBack`    INT         NOT NULL DEFAULT 0 COMMENT 'Administrators and kept-on people listed for a human instead',
    `runningSince`    DATETIME    DEFAULT NULL COMMENT 'Set while a run is going, so two cannot overlap; a claim older than ten minutes is ignored',
    `syncProvider`    VARCHAR(10) NOT NULL DEFAULT 'ms365' COMMENT 'Which company directory this organisation compares with: ms365 or google (D-260)',
    `nightly`         TINYINT(1)  NOT NULL DEFAULT 1 COMMENT 'Also run by itself every night, while the sync is in Preview or On (D-260)',
    `lastRunBy`       VARCHAR(8)  DEFAULT NULL COMMENT 'hand or nightly: who started the last run',
    `lastHandRunAt`   DATETIME    DEFAULT NULL COMMENT 'When a person last ran this sync by hand, on the database clock; a nightly run in mode on acts only once this is set',
    `graceHours`      INT         NOT NULL DEFAULT 24 COMMENT 'Hours a person must have been missing or switched off in the directory, across runs, before the sync switches them off; 0 = at once (migration 462)',
    `createAccounts`  TINYINT(1)  NOT NULL DEFAULT 0 COMMENT '1 = an administrator may press Create accounts on a hand run''s report (migration 463)',
    PRIMARY KEY (`siteID`),
    CONSTRAINT `fk_dirsync_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 🧠 The portal's memory about one person it has matched to the directory:
--    `seen` (found switched on there), `switched_off` (the sync switched their
--    membership off, because of `cause`) or `kept_on` (an administrator
--    switched them back on, so the sync leaves them alone until the
--    directory's answer for them changes).
CREATE TABLE IF NOT EXISTS `tblDirectorySyncPerson` (
    `personID` INT         NOT NULL AUTO_INCREMENT,
    `siteID`   INT         NOT NULL,
    `userID`   INT         NOT NULL,
    `syncState` VARCHAR(12) NOT NULL DEFAULT 'seen' COMMENT 'seen | switched_off | kept_on',
    `cause`    VARCHAR(10) DEFAULT NULL COMMENT 'disabled | missing; empty for seen',
    `changedAt` DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the portal last changed this note, on the database clock',
    `absentSince` DATETIME DEFAULT NULL COMMENT 'When a run in mode On first saw this person missing or switched off in the directory, on the database clock; empty while they are fine (migration 462)',
    PRIMARY KEY (`personID`),
    UNIQUE KEY `uq_dirsyncperson` (`siteID`, `userID`),
    KEY `idx_dirsyncperson_user` (`userID`),
    CONSTRAINT `fk_dirsyncperson_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_dirsyncperson_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers`(`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/directory-sync',      'admin/integrations/directory-sync/index.php', 1),
    ('admin/integrations/directory-sync/save', 'admin/integrations/directory-sync/save.php',  1),
    ('admin/integrations/directory-sync/run',  'admin/integrations/directory-sync/run.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('400_directory_sync.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 460_google_directory.sql and 461_directory_sync_nightly_job.sql (D-260) ──
-- 🔑 The Google service account: the key file is a SECRET, the administrator's address is not.
--    (The four new columns of `tblDirectorySync` are in its CREATE TABLE above.)
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'auth.google.directory.serviceKey', '', '', 1),
    (NULL, 'auth.google.directory.adminEmail', '', '', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/google-directory',      'admin/integrations/google-directory/index.php', 1),
    ('admin/integrations/google-directory/save', 'admin/integrations/google-directory/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('460_google_directory.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ⏰ The nightly directory sync job: token seeded EMPTY (an empty stored token always answers 403).
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'directorysync.cron_token', '', '', 1)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('cron/directory-sync', 'cron/directory-sync.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('461_directory_sync_nightly_job.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 462_directory_sync_grace.sql ──
-- (The two new columns, `tblDirectorySync`.`graceHours` and `tblDirectorySyncPerson`.`absentSince`, are in their CREATE TABLEs above.)
INSERT INTO `tblMigrations` (`filename`) VALUES ('462_directory_sync_grace.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 463_directory_sync_create_accounts.sql ──
-- (`tblDirectorySync`.`createAccounts` is in its CREATE TABLE above.)
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/directory-sync/create', 'admin/integrations/directory-sync/create.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('463_directory_sync_create_accounts.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 481_sso_groups_installation_allowed.sql ──
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'auth.ssoGroups.installationAllowed', 'true', 'true', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('481_sso_groups_installation_allowed.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 482_sso_grant_key_per_provider.sql ──
-- (`uq_ssograntstate` now includes `provider` in its CREATE TABLE above.)
INSERT INTO `tblMigrations` (`filename`) VALUES ('482_sso_grant_key_per_provider.sql')
    ON DUPLICATE KEY UPDATE `filename` = `filename`;


-- ── from 483_sso_group_gate.sql ──
CREATE TABLE IF NOT EXISTS `tblSsoGroupAllow` (
    `allowID`     INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL COMMENT 'The organisation this list belongs to',
    `provider`    VARCHAR(20)  NOT NULL DEFAULT 'ms365' COMMENT 'Which sign-in carries the group list. Only ms365 is supported',
    `groupKey`    VARCHAR(64)  NOT NULL COMMENT 'The directory group''s object ID (a GUID, lower case)',
    `groupLabel`  VARCHAR(100) DEFAULT NULL COMMENT 'The administrator''s own name for the group, for reading only',
    `createdByID` INT          DEFAULT NULL COMMENT 'The administrator who added it; empty once that account is erased',
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`allowID`),
    UNIQUE KEY `uq_ssoga_site_group` (`siteID`, `provider`, `groupKey`),
    KEY `idx_ssoga_creator` (`createdByID`),
    CONSTRAINT `fk_ssoga_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_ssoga_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Directory groups whose members may sign in with Microsoft, per organisation';

INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `defaultValue`)
SELECT 'auth.sso.groupGate.enabled', '0', 0, '0'
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `tblSettings` WHERE `settingKey` = 'auth.sso.groupGate.enabled' AND `siteID` IS NULL
);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/sso-gate',      'admin/integrations/sso-gate/index.php', 1),
    ('admin/integrations/sso-gate/save', 'admin/integrations/sso-gate/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('483_sso_group_gate.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 488_sso_test_sign_in.sql ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/sso-guide/test', 'admin/integrations/sso-guide/test.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('488_sso_test_sign_in.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 489_shared_libraries.sql ──
CREATE TABLE IF NOT EXISTS `tblSharedLibrary` (
    `libraryID`   INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL COMMENT 'The organisation this library belongs to',
    `provider`    VARCHAR(10)  NOT NULL COMMENT 'microsoft (a SharePoint site library) or google (a shared drive)',
    `label`       VARCHAR(100) NOT NULL COMMENT 'The administrator''s own name for it, for reading only',
    `libraryRef`  VARCHAR(300) NOT NULL COMMENT 'Microsoft: the SharePoint site address. Google: the shared drive ID',
    `libraryName` VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'Microsoft: the document library on that site (empty for Google)',
    `signInMode`  VARCHAR(10)  NOT NULL DEFAULT 'service' COMMENT 'service (one service account, preferred) or admin (an administrator''s own connected account)',
    `access`      VARCHAR(10)  NOT NULL DEFAULT 'read' COMMENT 'read, or write (needed later for backups and recordings)',
    `createdByID` INT          DEFAULT NULL COMMENT 'The administrator who added it; empty once that account is erased',
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`libraryID`),
    UNIQUE KEY `uq_sharedlib_ref` (`siteID`, `provider`, `libraryRef`, `libraryName`),
    KEY `idx_sharedlib_creator` (`createdByID`),
    CONSTRAINT `fk_sharedlib_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_sharedlib_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='SharePoint libraries and Google shared drives an administrator has named, per organisation';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/shared-libraries',      'admin/integrations/shared-libraries/index.php', 1),
    ('admin/integrations/shared-libraries/save', 'admin/integrations/shared-libraries/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('489_shared_libraries.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 492_sign_out_and_force_password_pages.sql ──
-- The column mustChangePasswordAt is in tblLocalAccounts above.
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/maintenance/sign-everyone-out',   'admin/maintenance/sign-everyone-out.php',   1),
    ('admin/maintenance/force-new-passwords', 'admin/maintenance/force-new-passwords.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('492_sign_out_and_force_password_pages.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 491_encryption_key_page.sql ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/maintenance/encryption-key',      'admin/maintenance/encryption-key.php',      1),
    ('admin/maintenance/encryption-key/save', 'admin/maintenance/encryption-key-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('491_encryption_key_page.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 493_linked_files_mode.sql ──
INSERT INTO `tblMigrations` (`filename`) VALUES ('493_linked_files_mode.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 494_rota_feed_token.sql ──
CREATE TABLE IF NOT EXISTS `tblRotaFeedToken` (
    `tokenID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL COMMENT 'The organisation whose duties the link lists',
    `userID`       INT          NOT NULL COMMENT 'The person whose duties the link lists; a person has at most one link per organisation',
    `tokenHash`    CHAR(64)     NOT NULL COMMENT 'SHA-256 fingerprint of the secret link. The link itself is shown once, to the member, and never stored (D-272)',
    `createdAtUtc` DATETIME     NOT NULL COMMENT 'A moment, in UTC: written from UTC_TIMESTAMP() by RotaFeed',
    PRIMARY KEY (`tokenID`),
    UNIQUE KEY `uq_rft_site_user` (`siteID`, `userID`),
    UNIQUE KEY `uq_rft_hash` (`tokenHash`),
    KEY `idx_rft_user` (`userID`),
    CONSTRAINT `fk_rft_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_rft_user` FOREIGN KEY (`userID`) REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='A member''s secret link to a calendar of their own rota duties (D-272). Written only by Portal\\Core\\RotaFeed.';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('rota.ics',        'rota/feed.php',      0),
    ('rota/feed-save',  'rota/feed-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('494_rota_feed_token.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 495_booking_day_list.sql ──
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'resources.dayList.mode',    'times', 'times', 0),
    (NULL, 'resources.dayList.orgMode', '',      '',      0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('495_booking_day_list.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 496_noticeboards.sql ──
CREATE TABLE IF NOT EXISTS `tblNoticeboards` (
    `boardID`      INT          NOT NULL AUTO_INCREMENT,
    `siteID`       INT          NOT NULL COMMENT 'The organisation the board belongs to. A board is never shared across organisations.',
    `name`         VARCHAR(80)  NOT NULL COMMENT 'The board''s name as members see it.',
    `kind`         ENUM('board','aggregate') NOT NULL DEFAULT 'board' COMMENT 'board holds notices of its own; aggregate holds none and shows the notices other boards of this organisation have shared out (#1257, D-268).',
    `isDefault`    TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'The organisation''s one default board: where a notice with no board number lives, and what an address with no board name opens.',
    `defaultSite`  INT AS (IF(`isDefault` = 1, `siteID`, NULL)) VIRTUAL COMMENT 'Worked out by the database: the organisation number on the default board and empty otherwise, so the unique key below allows only one default per organisation (a unique key ignores empty values). VIRTUAL, not STORED, as tblSettings.siteScope.',
    `audience`      ENUM('members','managers','roles') NOT NULL DEFAULT 'members' COMMENT 'Who may see the board: every member of the organisation, only its managers, or holders of the roles in tblNoticeboardAudienceRoles.',
    `onPublicDoor` TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'The board may be shown on the organisation''s public website and foyer screen. Narrows what the public door shows, never widens it.',
    `isArchived`   TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'An archived board is hidden everywhere and keeps its notices. The default board cannot be archived.',
    `sortOrder`    INT          NOT NULL DEFAULT 0,
    `autoEvents`   TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'The board automatically carries notices for upcoming calendar events of the categories in autoEventCategories (#1257, D-278). Only where the installation and organisation allow it (noticeboard.autoEventsAllowed).',
    `autoEventCategories` TEXT  DEFAULT NULL COMMENT 'Which event categories are carried automatically, as text (a JSON list of category numbers) read only by NoticeboardEvents. NULL = none.',
    `colourWall`    CHAR(7)     DEFAULT NULL COMMENT 'A colour as #rrggbb in lower case, or NULL for the board''s usual look. Re-checked on every read by NoticeboardColours.',
    `colourHeading` CHAR(7)     DEFAULT NULL COMMENT 'As colourWall.',
    `colourAccent`  CHAR(7)     DEFAULT NULL COMMENT 'As colourWall.',
    `colourText`    CHAR(7)     DEFAULT NULL COMMENT 'As colourWall.',
    `createdByID`  INT          DEFAULT NULL COMMENT 'Who made the board; empty where that account has since been erased.',
    `updatedByID`  INT          DEFAULT NULL COMMENT 'Who last changed the board; empty where that account has since been erased.',
    `createdAt`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'A moment on the database server''s clock. Nothing compares it.',
    `updatedAtUtc` DATETIME     DEFAULT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP(), when the board was last changed.',
    PRIMARY KEY (`boardID`),
    UNIQUE KEY `uq_nboard_id_site` (`boardID`, `siteID`),
    UNIQUE KEY `uq_nboard_default_site` (`defaultSite`),
    KEY `idx_nboard_site` (`siteID`, `isArchived`, `sortOrder`),
    CONSTRAINT `fk_nboard_site`    FOREIGN KEY (`siteID`)      REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nboard_creator` FOREIGN KEY (`createdByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL,
    CONSTRAINT `fk_nboard_updater` FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Noticeboards: several per organisation (#1257, D-268). Read and written only through Portal\\Core\\NoticeboardBoards.';

CREATE TABLE IF NOT EXISTS `tblNoticeboardManagers` (
    `managerID`    INT       NOT NULL AUTO_INCREMENT,
    `boardID`      INT       NOT NULL,
    `siteID`       INT       NOT NULL COMMENT 'The organisation of the board and of the person''s membership (the two must agree).',
    `userID`       INT       NOT NULL COMMENT 'The person named as a manager of this board.',
    `grantedByID`  INT       DEFAULT NULL COMMENT 'The administrator or noticeboard.manage holder who named them; empty where that account has since been erased.',
    `grantedAtUtc` DATETIME  NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP().',
    PRIMARY KEY (`managerID`),
    UNIQUE KEY `uq_nbmgr_board_user` (`boardID`, `userID`),
    KEY `idx_nbmgr_user_site` (`userID`, `siteID`),
    KEY `idx_nbmgr_granter` (`grantedByID`),
    CONSTRAINT `fk_nbmgr_board`      FOREIGN KEY (`boardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbmgr_user`       FOREIGN KEY (`userID`)            REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbmgr_membership` FOREIGN KEY (`userID`, `siteID`)  REFERENCES `tblUserSites` (`userID`, `siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbmgr_granter`    FOREIGN KEY (`grantedByID`)       REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='People named as managers of one noticeboard (#1257). Only administrators and noticeboard.manage holders add them.';

CREATE TABLE IF NOT EXISTS `tblNoticeboardCategories` (
    `categoryID` INT         NOT NULL AUTO_INCREMENT,
    `boardID`    INT         NOT NULL,
    `siteID`     INT         NOT NULL,
    `name`       VARCHAR(40) NOT NULL COMMENT 'The category as members see it. A notice stores this word in tblNoticeboardPosters.category.',
    `sortOrder`  INT         NOT NULL DEFAULT 0,
    `isArchived` TINYINT(1)  NOT NULL DEFAULT 0 COMMENT 'An archived category is no longer offered for new notices.',
    PRIMARY KEY (`categoryID`),
    UNIQUE KEY `uq_nbcat_board_name` (`boardID`, `name`),
    KEY `idx_nbcat_site` (`siteID`),
    CONSTRAINT `fk_nbcat_board` FOREIGN KEY (`boardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='The categories one noticeboard offers (#1257).';

CREATE TABLE IF NOT EXISTS `tblNoticeboardAudienceRoles` (
    `boardID` INT         NOT NULL,
    `siteID`  INT         NOT NULL,
    `roleKey` VARCHAR(50) NOT NULL COMMENT 'A role key in this organisation (tblRoles.roleKey). A board whose audience is roles is seen by holders of any of these.',
    PRIMARY KEY (`boardID`, `roleKey`),
    KEY `idx_nbaud_site` (`siteID`),
    CONSTRAINT `fk_nbaud_board` FOREIGN KEY (`boardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='The roles that may see a noticeboard whose audience is roles (#1257). Nothing here is about a person.';

CREATE TABLE IF NOT EXISTS `tblNoticeboardAggregateSources` (
    `aggregateBoardID` INT NOT NULL COMMENT 'The combined board.',
    `sourceBoardID`    INT NOT NULL COMMENT 'A board whose shared notices it may show.',
    `siteID`           INT NOT NULL COMMENT 'The organisation both boards belong to.',
    PRIMARY KEY (`aggregateBoardID`, `sourceBoardID`),
    KEY `idx_nbsrc_source` (`sourceBoardID`, `siteID`),
    CONSTRAINT `fk_nbsrc_aggregate` FOREIGN KEY (`aggregateBoardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbsrc_source`    FOREIGN KEY (`sourceBoardID`, `siteID`)    REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Which boards a combined noticeboard draws from; none listed means every eligible board of the organisation (#1257).';

-- ── The poster columns ───────────────────────────────────────────────────────
SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'boardID'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `boardID` INT DEFAULT NULL COMMENT ''The board this notice is on (tblNoticeboards.boardID). NULL means the organisation''''s DEFAULT board, on purpose: files arrive before Run migrations, old snapshots and old API callers carry no board, and every writer since writes a real number. Read only through NoticeboardBoards::boardWhere().''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'isPinned'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `isPinned` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''A pinned notice is listed first on its board (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'showFrom'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `showFrom` DATE DEFAULT NULL COMMENT ''The first DAY the notice is shown on its board, inclusive. A calendar date on the ORGANISATION''''s calendar. NULL = no limit. Managers still see it before then (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'showUntil'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `showUntil` DATE DEFAULT NULL COMMENT ''The last DAY the notice is shown on its board, inclusive. A calendar date on the ORGANISATION''''s calendar. NULL = no limit (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'sharedOut'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `sharedOut` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''The board''''s managers allow this notice to appear on a combined (aggregate) board. 0 = not shared (#1257, D-268).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'isFallback'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `isFallback` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''A fallback notice is shown only while the board has no live, in-date, non-fallback notice, so the board is never empty (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'altText'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `altText` VARCHAR(255) NOT NULL DEFAULT '''' COMMENT ''A description of the notice''''s picture, for people who cannot see it (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'details'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `details` TEXT DEFAULT NULL COMMENT ''Longer plain text about the notice, at most a few thousand characters (the limit is applied by NoticeboardPosters::judge). NULL = none (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'isDraft'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `isDraft` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''A draft is kept in the manage section and shown on no surface until it is published (#1257).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'scheduleRule'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `scheduleRule` LONGTEXT DEFAULT NULL COMMENT ''A repeat or day-range rule as JSON text, judged only by NoticeboardSchedule (#1257, D-269). NULL on every notice made before; never compared as text.''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'endTime'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `endTime` TIME DEFAULT NULL COMMENT ''WALL-CLOCK reading: when the notice''''s event ends, on the organisation''''s clock. NULL = no end time (#1257, D-269).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'eventID'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `eventID` INT DEFAULT NULL COMMENT ''The calendar event this notice was sent from, or NULL for an ordinary notice. A linked notice takes its title, time, place and cancelled or ended state from the event whenever it is read (#1257, D-278). ON DELETE SET NULL, not CASCADE: the notice row is a board record with its own picture and revision, so deleting an event row must never delete it behind the board''''s back; a code sweep removes notices whose event is gone.''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'isEventCard'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `isEventCard` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''The notice shows a generated card (name, date, time, place) because the event has no poster or video of its own (#1257, D-278).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'isAllDay'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD COLUMN `isAllDay` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''The notice is for the whole day, so it has no start or end time (#1257, D-269).''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters'
      AND CONSTRAINT_NAME = 'fk_poster_event' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD KEY `idx_poster_event` (`eventID`), ADD CONSTRAINT `fk_poster_event` FOREIGN KEY (`eventID`) REFERENCES `tblEvents` (`eventID`) ON DELETE SET NULL',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

-- scheduleType gains 'range' and 'rule' (D-269); existing rows keep their values.
SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND COLUMN_NAME = 'scheduleType'
      AND COLUMN_TYPE LIKE '%''rule''%'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` MODIFY COLUMN `scheduleType` ENUM(''once'',''weekly'',''range'',''rule'') NOT NULL DEFAULT ''once''',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters' AND INDEX_NAME = 'idx_poster_board'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD KEY `idx_poster_board` (`siteID`, `boardID`, `isDeleted`)',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardPosters'
      AND CONSTRAINT_NAME = 'fk_poster_board' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardPosters` ADD KEY `idx_poster_board_site` (`boardID`, `siteID`), ADD CONSTRAINT `fk_poster_board` FOREIGN KEY (`boardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`)',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

-- ── The foyer link: one per board ────────────────────────────────────────────
-- Old rows keep their secret and become the default board's link (boardID empty).
SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardFoyer' AND COLUMN_NAME = 'boardID'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardFoyer` ADD COLUMN `boardID` INT DEFAULT NULL COMMENT ''The board this link shows. NULL = the organisation''''s default board, on purpose, so every link made before boards existed keeps working (#1257).'' AFTER `siteID`',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardFoyer' AND COLUMN_NAME = 'boardKey'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardFoyer` ADD COLUMN `boardKey` INT AS (COALESCE(`boardID`, 0)) VIRTUAL COMMENT ''Worked out by the database: the board number, or 0 for the default board, so the unique key below binds a link with no board number too (a unique key ignores empty values). VIRTUAL, not STORED.'' AFTER `boardID`',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardFoyer' AND INDEX_NAME = 'uq_foyer_site_board'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardFoyer` ADD UNIQUE KEY `uq_foyer_site_board` (`siteID`, `boardKey`)',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

-- The primary key moves from siteID to a number of its own. The foreign key on
-- siteID is already served by the unique key just above, so dropping the old
-- primary key is allowed.
SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardFoyer' AND COLUMN_NAME = 'foyerID'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardFoyer` DROP PRIMARY KEY, ADD COLUMN `foyerID` INT NOT NULL AUTO_INCREMENT FIRST, ADD PRIMARY KEY (`foyerID`)',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

SET @nb_has := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblNoticeboardFoyer'
      AND CONSTRAINT_NAME = 'fk_foyer_board' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @nb_sql := IF(@nb_has = 0,
    'ALTER TABLE `tblNoticeboardFoyer` ADD KEY `idx_foyer_board` (`boardID`, `siteID`), ADD CONSTRAINT `fk_foyer_board` FOREIGN KEY (`boardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE',
    'DO 0');
PREPARE nb_stmt FROM @nb_sql;
EXECUTE nb_stmt;
DEALLOCATE PREPARE nb_stmt;

-- ── Seeds ────────────────────────────────────────────────────────────────────
-- One default board per organisation, open to every member and allowed on the
-- public door, so what the public website shows does not change.
INSERT INTO `tblNoticeboards` (`siteID`, `name`, `kind`, `isDefault`, `audience`, `onPublicDoor`, `updatedAtUtc`)
SELECT s.`siteID`, 'Noticeboard', 'board', 1, 'members', 1, UTC_TIMESTAMP()
FROM `tblSites` s
WHERE NOT EXISTS (
    SELECT 1 FROM `tblNoticeboards` b WHERE b.`siteID` = s.`siteID` AND b.`isDefault` = 1
);

-- The default board's categories: the nine the board has always offered, plus any
-- other word a notice already uses. Only for a board that has none yet, so a
-- later change by a manager is never undone by running this again.
INSERT INTO `tblNoticeboardCategories` (`boardID`, `siteID`, `name`, `sortOrder`)
SELECT b.`boardID`, b.`siteID`, c.`name`, c.`sortOrder`
FROM `tblNoticeboards` b
JOIN (
              SELECT 'Music' AS `name`, 1 AS `sortOrder`
    UNION ALL SELECT 'Market', 2
    UNION ALL SELECT 'Workshop', 3
    UNION ALL SELECT 'Community', 4
    UNION ALL SELECT 'Family', 5
    UNION ALL SELECT 'Sport', 6
    UNION ALL SELECT 'Arts', 7
    UNION ALL SELECT 'Fundraiser', 8
    UNION ALL SELECT 'Other', 9
) c
WHERE b.`isDefault` = 1
  AND NOT EXISTS (SELECT 1 FROM `tblNoticeboardCategories` x WHERE x.`boardID` = b.`boardID`);

INSERT INTO `tblNoticeboardCategories` (`boardID`, `siteID`, `name`, `sortOrder`)
SELECT b.`boardID`, b.`siteID`, p.`category`, 100
FROM `tblNoticeboards` b
JOIN (SELECT DISTINCT `siteID`, `category` FROM `tblNoticeboardPosters` WHERE `category` <> '') p ON p.`siteID` = b.`siteID`
WHERE b.`isDefault` = 1
  AND p.`category` NOT IN ('Music','Market','Workshop','Community','Family','Sport','Arts','Fundraiser','Other')
  AND NOT EXISTS (SELECT 1 FROM `tblNoticeboardCategories` x WHERE x.`boardID` = b.`boardID` AND x.`name` = p.`category`);

-- Settings for sending a calendar event to a board (#1257, D-278). Installation-wide
-- values; an organisation may only choose the same or stricter (the stricter wins).
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'noticeboard.sendEventRule',     'manager-of-both', 'manager-of-both', 0),
    (NULL, 'noticeboard.eventCardMode',     'generated',       'generated',       0),
    (NULL, 'noticeboard.autoEventsAllowed', '1',               '1',               0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('496_noticeboards.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 497_noticeboard_schedule_page.sql ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/schedule', 'noticeboard/schedule.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('497_noticeboard_schedule_page.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 498_noticeboard_manage_pages.sql ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/manage',            'noticeboard/manage/index.php',      1),
    ('noticeboard/manage/board',      'noticeboard/manage/board.php',      1),
    ('noticeboard/manage/act',        'noticeboard/manage/act.php',        1),
    ('noticeboard/manage/notice',     'noticeboard/manage/notice.php',     1),
    ('noticeboard/manage/remove',     'noticeboard/manage/remove.php',     1),
    ('noticeboard/manage/categories', 'noticeboard/manage/categories.php', 1),
    ('noticeboard/manage/new',        'noticeboard/manage/new.php',        1),
    ('noticeboard/manage/archive',    'noticeboard/manage/archive.php',    1),
    ('noticeboard/manage/settings',   'noticeboard/manage/settings.php',   1),
    ('noticeboard/manage/managers',   'noticeboard/manage/managers.php',   1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('498_noticeboard_manage_pages.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 499_noticeboard_share_page.sql ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/manage/share', 'noticeboard/manage/share.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('499_noticeboard_share_page.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 500_noticeboard_events.sql ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/send-event',    'noticeboard/send-event.php',    1),
    ('noticeboard/manage/events', 'noticeboard/manage/events.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'noticeboard.sendEventRule',      'manager-of-both', 'manager-of-both', 0),
    (NULL, 'noticeboard.sendEventRuleLimit', 'event-editor',    'event-editor',    0),
    (NULL, 'noticeboard.eventCardMode',      'generated',       'generated',       0),
    (NULL, 'noticeboard.autoEventsAllowed',  '1',               '1',               0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('500_noticeboard_events.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 501_noticeboard_suggestions_alerts.sql ──
CREATE TABLE IF NOT EXISTS `tblNoticeboardAlerts` (
    `alertID`         INT        NOT NULL AUTO_INCREMENT,
    `boardID`         INT        NOT NULL,
    `siteID`          INT        NOT NULL COMMENT 'The organisation of the board and of the member''s membership.',
    `userID`          INT        NOT NULL COMMENT 'The member who switched alerts on for this board. A row IS the opt-in: no row, nothing is ever sent.',
    `weeklyEmail`     TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = send this member the weekly round-up e-mail for this board.',
    `pushOnLive`      TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = send this member a push message as a notice on this board goes live.',
    `roundupDay`      TINYINT    DEFAULT NULL COMMENT 'Only where the organisation''s alert mode lets members choose: the weekday of their round-up, 1 = Monday to 7 = Sunday. NULL = the mode''s own day.',
    `lastDigestAtUtc` DATETIME   DEFAULT NULL COMMENT 'A MOMENT IN UTC (UTC_TIMESTAMP()): when this member was last sent the round-up for this board, so it goes at most once in seven days.',
    `createdAtUtc`    DATETIME   NOT NULL COMMENT 'A MOMENT IN UTC, written with UTC_TIMESTAMP().',
    PRIMARY KEY (`alertID`),
    UNIQUE KEY `uq_nbalert_board_user` (`boardID`, `userID`),
    KEY `idx_nbalert_user_site` (`userID`, `siteID`),
    CONSTRAINT `fk_nbalert_board`      FOREIGN KEY (`boardID`, `siteID`) REFERENCES `tblNoticeboards` (`boardID`, `siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbalert_user`       FOREIGN KEY (`userID`)            REFERENCES `tblUsers` (`userID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbalert_membership` FOREIGN KEY (`userID`, `siteID`)  REFERENCES `tblUserSites` (`userID`, `siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Members who asked to be told of new notices on one noticeboard (#1257, D-275). Opt-in: a row is the choice. Written only through Portal\\Core\\NoticeboardAlerts.';

-- ── addresses and settings ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/suggest',             'noticeboard/suggest.php',             1),
    ('noticeboard/manage/suggestions',  'noticeboard/manage/suggestions.php',  1),
    ('noticeboard/manage/rules',        'noticeboard/manage/rules.php',        1),
    ('noticeboard/alerts',              'noticeboard/alerts.php',              1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'noticeboard.suggestRule',      'nobody',  'nobody',  0),
    (NULL, 'noticeboard.suggestRuleLimit', 'members', 'members', 0),
    (NULL, 'noticeboard.alertMode',        'A',       'A',       0),
    (NULL, 'noticeboard.alertModeLocked',  '0',       '0',       0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('501_noticeboard_suggestions_alerts.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 502_noticeboard_event_synced.sql ──
INSERT INTO `tblMigrations` (`filename`) VALUES ('502_noticeboard_event_synced.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 503_noticeboard_foyer_slides_notice_files.sql ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('noticeboard/ics', 'noticeboard/ics.php', 1),
    ('noticeboard/pdf', 'noticeboard/pdf.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('503_noticeboard_foyer_slides_notice_files.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 504_noticeboard_counts.sql ──
CREATE TABLE IF NOT EXISTS `tblNoticeboardCounts` (
    `siteID`   INT NOT NULL COMMENT 'The notice''s organisation.',
    `posterID` INT NOT NULL COMMENT 'The notice (tblNoticeboardPosters.posterID). The rows go with the notice.',
    `day`      DATE NOT NULL COMMENT 'A DAY ON THE ORGANISATION''S OWN CALENDAR (its time zone at the moment of the look), not a UTC day. Nothing finer than the day is kept.',
    `kind`     ENUM('open','page','scan','link','ics') NOT NULL COMMENT 'What kind of look: opened on the board, public page, QR scan, event link followed, calendar file or PDF downloaded.',
    `total`    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'How many times that day. A bare count: no person, internet address, browser, referrer or cookie is stored anywhere (D-279).',
    PRIMARY KEY (`posterID`, `day`, `kind`),
    KEY `idx_nbcount_site_day` (`siteID`, `day`),
    CONSTRAINT `fk_nbcount_site`   FOREIGN KEY (`siteID`)   REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_nbcount_poster` FOREIGN KEY (`posterID`) REFERENCES `tblNoticeboardPosters` (`posterID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Daily view totals per noticeboard notice (#1257, D-279). Numbers only, kept 13 months. Written only through Portal\\Core\\NoticeboardCounts.';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'api.noticeboard.count.enabled', 'true', 'true', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('504_noticeboard_counts.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 505_noticeboard_media_share.sql ──
INSERT INTO `tblMigrations` (`filename`) VALUES ('505_noticeboard_media_share.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 506_stay_signed_in.sql ──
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

-- ── from 507_sign_out_others_route.sql ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('account/sign-out-others', 'auth/account/sign-out-others.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('507_sign_out_others_route.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 508_attendance_service_type_short_code.sql ──
SET @sc_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceServiceTypes' AND COLUMN_NAME = 'shortCode'
);
SET @sc_sql := IF(@sc_has = 0,
    'ALTER TABLE `tblAttendanceServiceTypes` ADD COLUMN `shortCode` VARCHAR(8) DEFAULT NULL COMMENT ''Short code an administrator entered (D-296). NULL = none entered: the portal works one out from the name''''s initials and never stores it.'' AFTER `typeSlug`',
    'DO 0');
PREPARE sc_stmt FROM @sc_sql;
EXECUTE sc_stmt;
DEALLOCATE PREPARE sc_stmt;

UPDATE `tblAttendanceServiceTypes`
   SET `shortCode` = 'SS'
 WHERE `typeSlug` = 'sabbath-school'
   AND `parentID` IS NULL
   AND `shortCode` IS NULL;

INSERT INTO `tblMigrations` (`filename`) VALUES ('508_attendance_service_type_short_code.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 509_attendance_classes.sql ──
-- The columns, index and link are in the CREATE TABLEs above, which do nothing
-- to a table that already exists. The installer's "carry on" choice loads this
-- file over an older database, so each is also added here when missing, BEFORE
-- the age-group fill below names `ageGroup` (without these it stopped with
-- "Unknown column 'ageGroup'"). The statements are migration 509's own: keep
-- the two in step. A fresh install seeds no types, so the fill has nothing to do
-- there; it is for a database that does hold the seeded classes.
-- ── tblAttendanceServiceTypes.recordingMode ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceServiceTypes' AND COLUMN_NAME = 'recordingMode'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceServiceTypes` ADD COLUMN `recordingMode` ENUM(''per-class'',''one-session'') NOT NULL DEFAULT ''per-class'' COMMENT ''How a type that has classes is recorded (D-295): a session per class, or one session with a count for each class.'' AFTER `sortOrder`',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── tblAttendanceServiceTypes.ageGroup ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceServiceTypes' AND COLUMN_NAME = 'ageGroup'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceServiceTypes` ADD COLUMN `ageGroup` ENUM(''children'',''youth'',''adult'') DEFAULT NULL COMMENT ''Age group label on a class (D-295). NULL = none.'' AFTER `recordingMode`',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── tblAttendanceServiceTypes.splitWho ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceServiceTypes' AND COLUMN_NAME = 'splitWho'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceServiceTypes` ADD COLUMN `splitWho` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = counts for this class may be split by who was counted (D-295).'' AFTER `ageGroup`',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── tblAttendanceCounts.classTypeID ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceCounts' AND COLUMN_NAME = 'classTypeID'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceCounts` ADD COLUMN `classTypeID` INT DEFAULT NULL COMMENT ''FK to tblAttendanceServiceTypes: the class this line counts. Filled only when the session is for the parent type (D-295).'' AFTER `sortOrder`',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── tblAttendanceCounts.who ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceCounts' AND COLUMN_NAME = 'who'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceCounts` ADD COLUMN `who` ENUM(''members'',''leaders'',''helpers'') DEFAULT NULL COMMENT ''Who was counted on a split class line (D-295). NULL = not split.'' AFTER `classTypeID`',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── the index the link needs, named so a fresh install and an upgrade agree ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceCounts' AND INDEX_NAME = 'idx_att_count_class'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceCounts` ADD KEY `idx_att_count_class` (`classTypeID`)',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── the link: a class with lines counted against it cannot be deleted ──
SET @ac_has := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblAttendanceCounts'
      AND CONSTRAINT_NAME = 'fk_att_count_class' AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @ac_sql := IF(@ac_has = 0,
    'ALTER TABLE `tblAttendanceCounts` ADD CONSTRAINT `fk_att_count_class` FOREIGN KEY (`classTypeID`) REFERENCES `tblAttendanceServiceTypes` (`serviceTypeID`) ON DELETE RESTRICT',
    'DO 0');
PREPARE ac_stmt FROM @ac_sql;
EXECUTE ac_stmt;
DEALLOCATE PREPARE ac_stmt;

-- ── age groups for the classes migration 009 seeded (once only) ──
UPDATE `tblAttendanceServiceTypes`
   SET `ageGroup` = CASE `typeSlug`
        WHEN 'ss-babies' THEN 'children' WHEN 'ss-beginner' THEN 'children'
        WHEN 'ss-kindergarten' THEN 'children' WHEN 'ss-primary' THEN 'children'
        WHEN 'ss-powerpoints' THEN 'children' WHEN 'ss-realtime-faith' THEN 'children'
        WHEN 'ss-cornerstone' THEN 'youth' WHEN 'ss-youth' THEN 'youth'
        WHEN 'ss-adult' THEN 'adult' WHEN 'ss-baptismal' THEN 'adult'
        ELSE `ageGroup` END
 WHERE `parentID` IS NOT NULL
   AND `ageGroup` IS NULL
   AND `typeSlug` IN ('ss-babies','ss-beginner','ss-kindergarten','ss-primary','ss-powerpoints',
                      'ss-realtime-faith','ss-cornerstone','ss-youth','ss-adult','ss-baptismal')
   AND NOT EXISTS (SELECT 1 FROM `tblMigrations` m WHERE m.`filename` = '509_attendance_classes.sql');

INSERT INTO `tblMigrations` (`filename`) VALUES ('509_attendance_classes.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 510_attendance_report_formats.sql ──
CREATE TABLE IF NOT EXISTS `tblAttendanceReportFormats` (
    `formatID`    INT          NOT NULL AUTO_INCREMENT,
    `siteID`      INT          NOT NULL COMMENT 'FK to tblSites.siteID: the owning organisation; a format never spans organisations',
    `builtInKey`  VARCHAR(40)  DEFAULT NULL COMMENT 'NULL = a format this organisation made. Otherwise the key of a ready-made format (D-297) whose on/off state this row records; its design is in code and `definition` stays NULL. Unique per organisation; the key stands aside for NULL, which is right here (#487).',
    `formatName`  VARCHAR(150) NOT NULL DEFAULT '' COMMENT 'The organisation''s own name for the format (empty on a ready-made format row)',
    `definition`  JSON         DEFAULT NULL COMMENT 'The design: known words and bounded numbers only, never SQL. Checked again on every use (AttendanceReportFormats::validate). NULL on a ready-made format row.',
    `versionNo`   INT          NOT NULL DEFAULT 1 COMMENT 'Goes up by one at each save; the form carries the number it was opened with, so two people saving at once are told apart',
    `isActive`    TINYINT(1)   NOT NULL DEFAULT 1 COMMENT '0 = switched off: not offered, and refused if asked for by address',
    `updatedByID` INT          DEFAULT NULL COMMENT 'FK to tblUsers; emptied when that person is erased',
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`formatID`),
    UNIQUE KEY `uq_attfmt_builtin` (`siteID`, `builtInKey`),
    KEY `idx_attfmt_updater` (`updatedByID`),
    CONSTRAINT `fk_attfmt_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites` (`siteID`) ON DELETE CASCADE,
    CONSTRAINT `fk_attfmt_updater` FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Attendance report formats an organisation made, and the on/off state of the ready-made ones (D-297).';

CREATE TABLE IF NOT EXISTS `tblAttendanceReportFormatVersions` (
    `versionID`   INT          NOT NULL AUTO_INCREMENT,
    `formatID`    INT          NOT NULL COMMENT 'FK to tblAttendanceReportFormats; deleted with the format',
    `versionNo`   INT          NOT NULL COMMENT 'The format''s versionNo at the time this copy was filed',
    `formatName`  VARCHAR(150) NOT NULL DEFAULT '',
    `definition`  JSON         DEFAULT NULL,
    `updatedByID` INT          DEFAULT NULL COMMENT 'FK to tblUsers: who saved this version; emptied when that person is erased',
    `createdAt`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`versionID`),
    UNIQUE KEY `uq_attfmtver_format_no` (`formatID`, `versionNo`),
    KEY `idx_attfmtver_updater` (`updatedByID`),
    CONSTRAINT `fk_attfmtver_format` FOREIGN KEY (`formatID`) REFERENCES `tblAttendanceReportFormats` (`formatID`) ON DELETE CASCADE,
    CONSTRAINT `fk_attfmtver_updater` FOREIGN KEY (`updatedByID`) REFERENCES `tblUsers` (`userID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
COMMENT='Earlier versions of an attendance report format, kept so one can be used again (D-297).';

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('attendance/report/pdf',           'attendance/report/pdf.php',           1),
    ('attendance/report/csv',           'attendance/report/csv.php',           1),
    ('attendance/report/formats',       'attendance/report/formats.php',       1),
    ('attendance/report/formats/save',  'attendance/report/formats-save.php',  1),
    ('help/attendance',                 'help/attendance.php',                 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('510_attendance_report_formats.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 511_denomination_page.sql ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/settings/denomination',      'admin/settings/denomination/index.php', 1),
    ('admin/settings/denomination/save', 'admin/settings/denomination/save.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('511_denomination_page.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 512_denomination_help.sql ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('help/denomination', 'help/denomination.php', 0)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('512_denomination_help.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 513_public_holidays.sql ──
SET @ph_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'holidaySource');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `holidaySource` ENUM(''uk-official'',''official-address'',''data-service'',''general-list'') DEFAULT NULL COMMENT ''NULL = an ordinary calendar; otherwise this row is the organisation''''s public-holiday source (D-288)'' AFTER `updatedAt`',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

SET @ph_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'holidayCountry');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `holidayCountry` CHAR(2) DEFAULT NULL COMMENT ''Public holidays: the country chosen (two capital letters)'' AFTER `holidaySource`',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

SET @ph_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'holidayRegion');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `holidayRegion` VARCHAR(40) DEFAULT NULL COMMENT ''Public holidays: the nation or region chosen, or empty'' AFTER `holidayCountry`',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

SET @ph_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'holidayMapping');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `holidayMapping` TEXT DEFAULT NULL COMMENT ''Public holidays, described data service only: where in its answer the date and the name are (JSON)'' AFTER `holidayRegion`',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

SET @ph_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'holidayImportedFor');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `holidayImportedFor` CHAR(64) DEFAULT NULL COMMENT ''Public holidays: fingerprint of source, place and address at the last complete import'' AFTER `holidayMapping`',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

SET @ph_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'holidaySlot');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `holidaySlot` TINYINT GENERATED ALWAYS AS (IF(`holidaySource` IS NULL, NULL, 1)) VIRTUAL COMMENT ''Worked out: 1 for a holiday source, empty otherwise; with siteID it keeps ONE holiday source per organisation'' AFTER `holidayImportedFor`',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

SET @ph_has := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND INDEX_NAME = 'uq_feed_holiday_slot');
SET @ph_sql := IF(@ph_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD UNIQUE KEY `uq_feed_holiday_slot` (`siteID`, `holidaySlot`)',
    'DO 0');
PREPARE ph_stmt FROM @ph_sql;
EXECUTE ph_stmt;
DEALLOCATE PREPARE ph_stmt;

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/calendar/holidays',      'admin/calendar/holidays.php',      1),
    ('admin/calendar/holidays/save', 'admin/calendar/holidays-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('513_public_holidays.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 514_uk_government_services.sql ──
INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'ukgov.bankHolidays.withheld', '0', '0', 0),
    (NULL, 'ukgov.govUkSearch.withheld', '0', '0', 0),
    (NULL, 'ukgov.govUkContent.withheld', '0', '0', 0),
    (NULL, 'ukgov.osNames.withheld', '0', '0', 0),
    (NULL, 'ukgov.osPlaces.withheld', '0', '0', 0),
    (NULL, 'ukgov.bankHolidays.enabled', '0', '0', 0),
    (NULL, 'ukgov.govUkSearch.enabled', '0', '0', 0),
    (NULL, 'ukgov.govUkContent.enabled', '0', '0', 0),
    (NULL, 'ukgov.osNames.enabled', '0', '0', 0),
    (NULL, 'ukgov.osPlaces.enabled', '0', '0', 0),
    (NULL, 'ukgov.osPlaces.shareWithOrganisations', '0', '0', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/uk-services',      'admin/integrations/uk-services/index.php', 1),
    ('admin/integrations/uk-services/save', 'admin/integrations/uk-services/save.php',  1),
    ('admin/integrations/uk-services/test', 'admin/integrations/uk-services/test.php',  1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('514_uk_government_services.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 515_govuk_documents.sql ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('documents/govuk',         'documents/govuk/index.php',   1),
    ('documents/govuk/save',    'documents/govuk/save.php',    1),
    ('documents/govuk/recheck', 'documents/govuk/recheck.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('515_govuk_documents.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 516_help_uk_services.sql ──
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('help/uk-services', 'help/uk-services.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('516_help_uk_services.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 517_church_list.sql ──
CREATE TABLE IF NOT EXISTS `tblChurchListEntry` (
    `listKey`      VARCHAR(20)  NOT NULL COMMENT 'Which published list (adventist)',
    `entryCode`    VARCHAR(20)  NOT NULL COMMENT 'The church''s own code for the body',
    `unitID`       INT UNSIGNED NOT NULL COMMENT 'The body''s unit number',
    `parentUnitID` INT UNSIGNED DEFAULT NULL COMMENT 'The unit number directly above; empty for the top',
    `kindCode`     VARCHAR(12)  NOT NULL COMMENT 'Kind code (AG, AD, AUC, ALC and so on)',
    `entryName`    VARCHAR(200) NOT NULL COMMENT 'Official name, as published',
    `treePath`     VARCHAR(255) NOT NULL COMMENT 'Unit numbers from the top down, |1||2|',
    PRIMARY KEY (`listKey`, `entryCode`),
    UNIQUE KEY `uq_churchlist_unit` (`listKey`, `unitID`),
    KEY `idx_churchlist_name` (`listKey`, `entryName`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='The one copy of the Adventist church''s published organisation list (D-298). Replaced whole.';

CREATE TABLE IF NOT EXISTS `tblChurchListFetch` (
    `listKey`        VARCHAR(20) NOT NULL,
    `lastAttemptUtc` DATETIME    DEFAULT NULL COMMENT 'A real moment, UTC',
    `lastSuccessUtc` DATETIME    DEFAULT NULL COMMENT 'A real moment, UTC',
    `nextDueUtc`     DATETIME    DEFAULT NULL COMMENT 'A real moment, UTC',
    `leaseUntilUtc`  DATETIME    DEFAULT NULL COMMENT 'A real moment, UTC: one run asks at a time',
    `lastProblem`    VARCHAR(30) NOT NULL DEFAULT '' COMMENT 'A fixed word, never the reply',
    `entryCount`     INT         NOT NULL DEFAULT 0,
    PRIMARY KEY (`listKey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='When the church organisation list was last asked for (D-298).';

CREATE TABLE IF NOT EXISTS `tblChurchListMatch` (
    `siteID`        INT          NOT NULL,
    `listKey`       VARCHAR(20)  NOT NULL,
    `entryCode`     VARCHAR(20)  NOT NULL,
    `unitID`        INT UNSIGNED NOT NULL,
    `matchKind`     ENUM('belongs','self') NOT NULL,
    `showMembers`   TINYINT      NOT NULL DEFAULT 0,
    `acceptedJson`  MEDIUMTEXT   NOT NULL COMMENT 'The accepted chain, top first (church-list-accepted.schema.json)',
    `keptOursHash`  CHAR(64)     DEFAULT NULL COMMENT 'The difference the administrator chose to keep theirs over',
    `acceptedAtUtc` DATETIME     NOT NULL COMMENT 'A real moment, UTC',
    PRIMARY KEY (`siteID`),
    CONSTRAINT `fk_churchlistmatch_site` FOREIGN KEY (`siteID`) REFERENCES `tblSites`(`siteID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
  COMMENT='What each organisation accepted from the church organisation list (D-298).';

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'churchlist.adventist.withheld', '0', '0', 0),
    (NULL, 'churchlist.adventist.enabled', '0', '0', 0),
    (NULL, 'our-place.enabled', '1', '1', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/integrations/church-list',      'admin/integrations/church-list/index.php', 1),
    ('admin/integrations/church-list/save', 'admin/integrations/church-list/save.php',  1),
    ('our-place',                           'our-place/index.php',                      1),
    ('help/church-list',                    'help/church-list.php',                     1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('517_church_list.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 518_liturgical_calendar.sql ──
SET @lc_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'litcalNation');
SET @lc_sql := IF(@lc_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `litcalNation` VARCHAR(2) DEFAULT NULL COMMENT ''NULL = not a liturgical calendar; otherwise the national calendar chosen (D-299)'' AFTER `holidaySlot`',
    'SELECT 1');
PREPARE lc_stmt FROM @lc_sql;
EXECUTE lc_stmt;
DEALLOCATE PREPARE lc_stmt;

SET @lc_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'litcalLocale');
SET @lc_sql := IF(@lc_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `litcalLocale` VARCHAR(10) DEFAULT NULL COMMENT ''Liturgical calendar: fr_CA, or empty for the calendar''''s own language'' AFTER `litcalNation`',
    'SELECT 1');
PREPARE lc_stmt FROM @lc_sql;
EXECUTE lc_stmt;
DEALLOCATE PREPARE lc_stmt;

SET @lc_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'litcalDetail');
SET @lc_sql := IF(@lc_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `litcalDetail` ENUM(''main'',''feasts'') DEFAULT NULL COMMENT ''Liturgical calendar: main days only, or feasts and memorials too'' AFTER `litcalLocale`',
    'SELECT 1');
PREPARE lc_stmt FROM @lc_sql;
EXECUTE lc_stmt;
DEALLOCATE PREPARE lc_stmt;

SET @lc_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'litcalImportedFor');
SET @lc_sql := IF(@lc_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `litcalImportedFor` CHAR(64) DEFAULT NULL COMMENT ''Liturgical calendar: fingerprint of the choice the last import was made for'' AFTER `litcalDetail`',
    'SELECT 1');
PREPARE lc_stmt FROM @lc_sql;
EXECUTE lc_stmt;
DEALLOCATE PREPARE lc_stmt;

SET @lc_has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME = 'litcalSlot');
SET @lc_sql := IF(@lc_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD COLUMN `litcalSlot` TINYINT GENERATED ALWAYS AS (IF(`litcalNation` IS NULL, NULL, 1)) VIRTUAL COMMENT ''Worked out: 1 for a liturgical calendar, empty otherwise; with siteID it keeps ONE per organisation'' AFTER `litcalImportedFor`',
    'SELECT 1');
PREPARE lc_stmt FROM @lc_sql;
EXECUTE lc_stmt;
DEALLOCATE PREPARE lc_stmt;

SET @lc_has := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblExternalFeeds' AND INDEX_NAME = 'uq_feed_litcal_slot');
SET @lc_sql := IF(@lc_has = 0,
    'ALTER TABLE `tblExternalFeeds` ADD UNIQUE KEY `uq_feed_litcal_slot` (`siteID`, `litcalSlot`)',
    'SELECT 1');
PREPARE lc_stmt FROM @lc_sql;
EXECUTE lc_stmt;
DEALLOCATE PREPARE lc_stmt;

CREATE TABLE IF NOT EXISTS `tblLiturgicalAnswer` (
    `nation`         CHAR(2)      NOT NULL COMMENT 'CA, IT, NL, US or VA',
    `localeKey`      VARCHAR(10)  NOT NULL DEFAULT '' COMMENT 'fr_CA, or empty for the calendar''s own language',
    `yearNo`         SMALLINT     NOT NULL,
    `lastAttemptUtc` DATETIME     DEFAULT NULL COMMENT 'UTC moment the service was last asked',
    `lastSuccessUtc` DATETIME     DEFAULT NULL COMMENT 'UTC moment of the answer stored',
    `lastProblem`    VARCHAR(30)  DEFAULT NULL COMMENT 'One fixed word; never the address or the answer',
    `entriesJson`    MEDIUMTEXT   DEFAULT NULL COMMENT 'The days kept (web/_core/data/liturgical-answer.schema.json)',
    PRIMARY KEY (`nation`, `localeKey`, `yearNo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'litcal.catholic.withheld', '0', '0', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('admin/calendar/liturgical',      'admin/calendar/liturgical.php',      1),
    ('admin/calendar/liturgical/save', 'admin/calendar/liturgical-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('518_liturgical_calendar.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 519_upgrade_automatic.sql (#1248) ─────────────────────────────────
INSERT IGNORE INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`)
VALUES (NULL, 'portal.upgrade.automatic', '1', '1', 0);

INSERT INTO `tblMigrations` (`filename`) VALUES ('519_upgrade_automatic.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 520_expense_receipt_add.sql (#868) ────────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('expenses/edit/receipt-save', 'expenses/edit/receipt-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('520_expense_receipt_add.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 521_two_step_code_once.sql (#624; the column is in tblUsers above) ──
INSERT INTO `tblMigrations` (`filename`) VALUES ('521_two_step_code_once.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 522_task_series_day.sql (#1061; the column is in tblTasks above) ──
INSERT INTO `tblMigrations` (`filename`) VALUES ('522_task_series_day.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 523_profile_photo_routes.sql (#798) ───────────────────────────────
INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('account/photo',      'auth/account/photo.php',      1),
    ('account/photo/save', 'auth/account/photo-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('523_profile_photo_routes.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

-- ── from 524_announcement_email.sql (#1224; columns are in tblAnnouncements above) ──
INSERT INTO `tblMigrations` (`filename`) VALUES ('524_announcement_email.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;

INSERT INTO `tblMigrations` (`filename`) VALUES ('525_settings_history_index.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
