<?php
// Path: tools/ukgov/tests/stands-alone-fixtures/planted_function-not-allowed--in-another-namespace.php
// A PLANTED FILE for stands-alone.php. It is never run and is not part of the library.
// It holds, on purpose, one way of reaching outside the library that the check must catch.

declare(strict_types=1);

namespace MWBM\UkServices;
$name = \Portal\Helpers\siteName();
