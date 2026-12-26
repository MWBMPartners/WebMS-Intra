<?php
// Path: tools/ukgov/tests/stands-alone-fixtures/planted_request-variable--after-an-attribute.php
// A PLANTED FILE for stands-alone.php. It is never run and is not part of the library.
// It holds, on purpose, one way of reaching outside the library that the check must catch.

declare(strict_types=1);

namespace MWBM\UkServices;

function planted(#[\SensitiveParameter] string $ignored): string
{
    return (string) $_GET['host'];
}
