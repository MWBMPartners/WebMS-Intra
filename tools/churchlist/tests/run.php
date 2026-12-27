<?php
// Path: tools/churchlist/tests/run.php
/**
 * -----------------------------------------------------------------------------
 * The church list library's own test 🧪
 * -----------------------------------------------------------------------------
 * Proves `web/_core/churchlist/` with no database, web server or network: a
 * pretend `Fetcher` hands back saved answers.
 *
 *   php tools/churchlist/tests/run.php               the whole test, planted faults included
 *   php tools/churchlist/tests/run.php --lib=FOLDER  run the proofs against another copy
 *
 * `REAL-entity-lookup-type-a.json` is the real answer of 26 December 2026 (five
 * fields kept). `REAL-entity-lookup.json` is a real answer that also holds
 * closed bodies and schools, and MUST be refused. The other answers are made
 * here by damaging a small HAND-MADE list.
 *
 * Planted faults: the library is copied to a scratch folder, one edit is made,
 * and the proofs must go red. The real files are never changed.
 *
 * @package   MWBM\ChurchList\Tests
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(2);
}

use MWBM\ChurchList\Chain;
use MWBM\ChurchList\OrgList;
use MWBM\Connections\Answer;
use MWBM\Connections\Fetcher;

$root    = dirname(__DIR__, 3);
$lib     = $root . '/web/_core';
$isChild = false;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--lib=') === true) {
        $lib     = substr($arg, 6);
        $isChild = true;
    }
}
require $lib . '/churchlist/autoload.php';

$fails = 0;
$count = 0;
$check = static function (string $label, bool $ok) use (&$fails, &$count): void {
    $count++;
    if ($ok !== true) {
        $fails++;
        echo '  FAIL ' . $label . PHP_EOL;
    }
};

$fixtures = $root . '/tools/fixtures/churchlist';

// A small HAND-MADE list: world church > division > union > two conferences.
$item = static fn (string $code, int $unit, string $kind, string $name, string $path): array
    => ['entityName' => $name, 'entityTypeCode' => $kind, 'orgMastCode' => $code, 'orgUnitId' => $unit, 'orgUnitTreePath' => $path];
$items = [
    $item('AAAAAA', 1, 'AG', 'World', '|1|'),
    $item('BBBBBB', 2, 'AD', 'Division', '|1||2|'),
    $item('CCCCCC', 3, 'AUC', 'Union', '|1||2||3|'),
    $item('DDDDDD', 4, 'ALC', 'Conference', '|1||2||3||4|'),
    $item('EEEEEE', 5, 'ALM', 'Mission', '|1||2||3||5|'),
];
$body = static fn (array $list, ?int $total = null): string
    => (string) json_encode(['totalCount' => $total ?? count($list), 'items' => $list]);
$refused = static fn (string $json): bool => OrgList::parse($json)->ok === false;

$good = OrgList::parse($body($items));
$check('the hand-made list is read', $good->ok === true && count($good->data) === 5);

$real = OrgList::parse((string) file_get_contents($fixtures . '/REAL-entity-lookup-type-a.json'));
$check('the real answer of 26 December is read, all 992', $real->ok === true && count($real->data) === 992);
$check('the older real answer with closed bodies and schools is refused',
    $refused((string) file_get_contents($fixtures . '/REAL-entity-lookup.json')));

// Damage, one rule at a time.
$change = static function (int $i, string $key, mixed $value) use ($items): array {
    $copy          = $items;
    $copy[$i][$key] = $value;
    return $copy;
};
$drop = static function (int $i, string $key) use ($items): array {
    $copy = $items;
    unset($copy[$i][$key]);
    return $copy;
};
$cases = [
    'not JSON'                  => '<html>busy</html>',
    'cut short'                 => substr($body($items), 0, -10),
    'no items'                  => $body([], 0),
    'wrong totalCount'          => $body($items, 6),
    'a missing field'           => $body($drop(3, 'orgMastCode')),
    'a code of the wrong shape' => $body($change(3, 'orgMastCode', 'AB-123')),
    'a repeated code'           => $body($change(4, 'orgMastCode', 'dddddd')),
    'a repeated unit number'    => $body($change(4, 'orgUnitId', 4)),
    'a number sent as text'     => $body($change(3, 'orgUnitId', '4')),
    'an empty name'             => $body($change(3, 'entityName', ' ')),
    'a name too long'           => $body($change(3, 'entityName', str_repeat('n', 201))),
    'a path not ending in itself' => $body($change(3, 'orgUnitTreePath', '|1||2||3|')),
    'a loop in the path'        => $body($change(3, 'orgUnitTreePath', '|1||4||3||4|')),
    'a missing ancestor'        => $body([$items[0], $items[1], $items[3], $items[4]]),
    'two tops'                  => $body(array_merge($items, [$item('FFFFFF', 6, 'AG', 'Other', '|6|')])),
    'a top that is not AG'      => $body($change(0, 'entityTypeCode', 'AD')),
];
foreach ($cases as $label => $json) {
    $check('refused: ' . $label, $refused($json));
}

// Only the five fields come out, and a hostile extra is dropped.
$extra = $items;
$extra[3]['contactEmail'] = 'person@example.org';
$extra[3]['entityName']   = "<script>\nalert(1)</script>";
$read = OrgList::parse($body($extra));
$check('an extra field does not survive', $read->ok === true && str_contains(var_export($read->data, true), 'person@example.org') === false);

$byUnit = [];
foreach ($good->data as $entry) {
    $byUnit[$entry->unit] = $entry;
}
$chain = Chain::build($byUnit, $byUnit[4]);
$check('the chain runs from the top to the body',
    $chain !== null && array_column($chain, 'code') === ['AAAAAA', 'BBBBBB', 'CCCCCC', 'DDDDDD']);
unset($byUnit[2]);
$check('a chain with a missing body is refused', Chain::build($byUnit, $byUnit[4]) === null);

// The chain's keys are exactly the schema's.
$schema = json_decode((string) file_get_contents($root . '/web/_core/data/church-list-accepted.schema.json'), true);
$check('the chain keys match the schema', $chain !== null && array_keys($chain[0]) === $schema['items']['required']);

// The fetch asks for the one address, follows no redirect and keeps a fault.
$fetcher = new class implements Fetcher {
    public ?string $url = null;
    public int $redirects = -1;
    public ?Answer $answer = null;

    public function get(string $url, int $maxBytes, int $seconds, int $redirects, array $headers = []): Answer
    {
        $this->url       = $url;
        $this->redirects = $redirects;
        return $this->answer;
    }
};
$fetcher->answer = new Answer(200, $body($items));
$out = (new OrgList($fetcher))->fetch();
$check('asks the one address with no redirect', $fetcher->url === OrgList::ADDRESS && $fetcher->redirects === 0 && $out->ok === true);
foreach ([500, 429, 302] as $status) {
    $fetcher->answer = new Answer($status, $body($items));
    $check('a ' . $status . ' answer is a failure', (new OrgList($fetcher))->fetch()->ok === false);
}

if ($isChild === true) {
    echo 'proofs ran: ' . $count . ' failed: ' . $fails . PHP_EOL;
    exit($fails === 0 ? 0 : 1);
}
echo $count . ' checks, ' . $fails . ' failed' . PHP_EOL;

// Planted faults.
$plants = [
    'no totalCount test'  => ['churchlist/src/OrgList.php', '$total !== count($items)', 'false'],
    'no ancestor test'    => ['churchlist/src/OrgList.php', 'if (isset($units[$step]) !== true) {', 'if (false) {'],
    'no loop test'        => ['churchlist/src/OrgList.php', '|| count(array_unique($path)) !== count($path)', ''],
    'no repeat test'      => ['churchlist/src/OrgList.php', 'isset($codes[$upper]) === true || ', ''],
    'no single-top test'  => ['churchlist/src/OrgList.php', '$tops === 1 ?', '$tops >= 1 ?'],
    'follows redirects'   => ['churchlist/src/OrgList.php', 'public const REDIRECTS = 0;', 'public const REDIRECTS = 3;'],
    'leaf dropped'        => ['churchlist/src/Chain.php', 'foreach ($leaf->path as $unit) {', 'foreach (array_slice($leaf->path, 0, -1) as $unit) {'],
];
$copyTree = static function (string $from, string $to) use (&$copyTree): void {
    @mkdir($to, 0700, true);
    foreach ((array) glob($from . '/*') as $path) {
        is_dir($path) === true ? $copyTree($path, $to . '/' . basename($path)) : copy($path, $to . '/' . basename($path));
    }
};
$remove = static function (string $dir) use (&$remove): void {
    foreach ((array) glob($dir . '/*') as $path) {
        is_dir($path) === true ? $remove($path) : unlink($path);
    }
    @rmdir($dir);
};
foreach ($plants as $name => [$file, $find, $with]) {
    $scratch = sys_get_temp_dir() . '/churchlist-plant-' . getmypid();
    $copyTree($lib . '/churchlist', $scratch . '/churchlist');
    $copyTree($lib . '/connections', $scratch . '/connections');
    $source = (string) file_get_contents($scratch . '/' . $file);
    if (substr_count($source, $find) !== 1) {
        echo '  FAIL plant "' . $name . '": its text is not in the file exactly once' . PHP_EOL;
        $fails++;
    } else {
        file_put_contents($scratch . '/' . $file, str_replace($find, $with, $source));
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg('--lib=' . $scratch) . ' 2>&1', $output, $code);
        $reached = str_contains(implode("\n", $output), 'proofs ran: ' . $count . ' ');
        if ($code === 0 || $reached !== true) {
            echo '  FAIL plant "' . $name . '" was not caught cleanly' . PHP_EOL;
            $fails++;
        } else {
            echo '  ok   plant caught: ' . $name . PHP_EOL;
        }
    }
    $remove($scratch);
}

echo ($fails === 0 ? 'the run reached its end: all passed' : 'the run reached its end: ' . $fails . ' failed') . PHP_EOL;
exit($fails === 0 ? 0 : 1);
