-- =============================================================================
-- Migration 307: the local transcription route names its program and model (#1172)
--
-- Path: web/_sql/307_local_transcription_program.sql
--
-- WHY. The seeded program path, /usr/local/bin/whisper, never worked: whisper.cpp's
-- program is called whisper-cli, it needs a model file named with -m, and the old
-- command also passed its temporary output path as if it were another recording.
-- That is established from whisper.cpp's own README and source, not by running
-- it. The route now runs ONLY a program named whisper-cli, with a model file
-- named by a second setting, both changed only on Admin, Transcription.
--
-- WHAT IT DOES.
--   1. Adds the setting `transcription.local.modelPath`, installation-wide,
--      empty, so the route stays off until a global administrator names a file.
--   2. Empties `transcription.local.binPath` (value and shipped default) where it
--      still holds the old seeded '/usr/local/bin/whisper', which was never a
--      real choice. Any path somebody typed themselves is left exactly as it is.
--
-- SAFE TO RUN TWICE. The insert is skipped when the row exists (the settings
-- table has a unique key over the key and the organisation, with the
-- installation's NULL organisation worked out as -1), and the two updates only
-- touch rows still holding the old value.
--
-- @package    Portal\Database
-- @author     MWBM Partners Ltd (t/a MWservices)
-- @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
-- @license    All Rights Reserved
-- @version    1.0.0
-- @link       https://github.com/MWBMPartners/WebMS-Intra/issues/1172
-- =============================================================================

INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES
    (NULL, 'transcription.local.modelPath', '', '', 0)
ON DUPLICATE KEY UPDATE `defaultValue` = VALUES(`defaultValue`);

UPDATE `tblSettings`
SET `settingValue` = ''
WHERE `settingKey` = 'transcription.local.binPath'
  AND `settingValue` = '/usr/local/bin/whisper';

UPDATE `tblSettings`
SET `defaultValue` = ''
WHERE `settingKey` = 'transcription.local.binPath'
  AND `defaultValue` = '/usr/local/bin/whisper';

INSERT INTO `tblMigrations` (`filename`) VALUES ('307_local_transcription_program.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
