-- =============================================================================
-- 520: adding a receipt to an expense claim after sending it (#868, D-304)
-- =============================================================================
-- Only an address. Safe to run twice.
-- =============================================================================

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`) VALUES
    ('expenses/edit/receipt-save', 'expenses/edit/receipt-save.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`), `isProtected` = VALUES(`isProtected`);
