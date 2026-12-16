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
