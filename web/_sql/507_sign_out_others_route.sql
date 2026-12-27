-- Path: _sql/507_sign_out_others_route.sql
-- Migration 507: the address for "Sign out everywhere else" on the Account page (D-286).
-- It was left out of 506 on purpose: a route pointing at a file that does not exist yet fails check_route_targets.
-- Protected (a signed-in person only). Safe to run twice: the route insert updates in place.

INSERT INTO `tblRoutes` (`routeKey`, `targetFile`, `isProtected`)
VALUES ('account/sign-out-others', 'auth/account/sign-out-others.php', 1)
ON DUPLICATE KEY UPDATE `targetFile` = VALUES(`targetFile`);

INSERT INTO `tblMigrations` (`filename`) VALUES ('507_sign_out_others_route.sql')
ON DUPLICATE KEY UPDATE `filename` = `filename`;
