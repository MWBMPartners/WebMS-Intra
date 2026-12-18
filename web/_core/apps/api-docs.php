<?php
// Path: _core/apps/api-docs.php
/**
 * The API documentation app card (D-250): the browsable Swagger UI page at
 * /api-docs and the description of the API at /openapi.json. Shipped ON, so an
 * installation that already uses the page sees no change. Who may open it is
 * decided by Portal\Core\ApiDescriptionAccess: administrators, and anybody an
 * organisation gives the permission "Read the API documentation" (the "API
 * User" role). Switched off, the page and the signed-in way into the
 * description answer "page not found"; a program sending an API key to
 * /openapi.json is not affected.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */
declare(strict_types=1);
return [
    'slug'        => 'api-docs',
    'name'        => 'API documentation',
    'description' => 'A browsable guide to every address and field of the portal\'s API, with a Swagger UI page to try them out. Open to administrators and to people given the "API User" role.',
    'icon'        => 'fa-solid fa-book',
    'color'       => '#0d9488',
    'category'    => 'integrations',
    'industries'  => [],
    'route'       => 'api-docs',
    'settingKey'  => 'api-docs.enabled',
    'isCore'      => false,
    'version'     => '1.0.0',
];
