<?php
// Path: tools/ukgov/tests/stands-alone-fixtures/planted_variable-by-name--built-up-globals.php
// A PLANTED FILE for stands-alone.php. It is never run and is not part of the library.
// It holds, on purpose, one way of reaching outside the library that the check must catch.

declare(strict_types=1);

namespace MWBM\UkServices;
$settings = ${'GLO' . 'BALS'}['SETTINGS'];
