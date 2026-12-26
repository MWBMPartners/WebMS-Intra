<?php
// Path: tools/ukgov/tests/run.php
/**
 * -----------------------------------------------------------------------------
 * The UK services library's own test 🧪
 * -----------------------------------------------------------------------------
 * Proves `web/_core/ukgov/` (and the `web/_core/connections/` it stands on)
 * with no database, no web server, no outside network and no file of the
 * portal. It is tested the way it will be used once lifted out: a pretend
 * `Fetcher` stands in for the internet and hands back saved answers.
 *
 *   php tools/ukgov/tests/run.php                 the whole test, planted faults included
 *   php tools/ukgov/tests/run.php --no-plants     leave out the planted faults (quicker)
 *   php tools/ukgov/tests/run.php --lib=FOLDER    run the proofs against another copy (FOLDER holds ukgov/ and connections/)
 *
 * ⚠️ ALMOST EVERY ANSWER USED HERE IS HAND-MADE (`tools/fixtures/ukgov/HANDMADE-*`,
 * and its README). The machine this was written on could not reach the real
 * services, so for those nothing shows that GOV.UK or Ordnance Survey answer in
 * that shape, only that the library reads it correctly and refuses damage.
 * The plan calls the saving of a real answer "Gate 0". It was part done on
 * 25 December 2026 (#1272): the GOV.UK content answers (live, moved, withdrawn)
 * are read from `REAL-*.json` below. There is no Ordnance Survey success answer.
 *
 * HOW IT IS BUILT: one file playing two parts.
 *   1. THE ORGANISER (as you start it). Runs the proofs in a process of their
 *      own, runs the stand-alone check, and then PLANTS faults: for each, it
 *      copies the libraries to a scratch folder, makes ONE edit to the copy,
 *      and demands that the proof meant to catch it goes red. The real
 *      libraries are never touched; their files are hashed before and after
 *      to show it, and the scratch folder is removed.
 *   2. THE PROOFS (this file started again with `--cases`). Runs the library.
 *
 * A CRASH MUST NOT LOOK LIKE A PASS. The proofs end by printing how many ran;
 * the organiser refuses the run unless that line is there AND the number is
 * the number expected. The last line of a good run is "the run reached its
 * end: ...".
 *
 * @package   MWBM\UkServices\Tests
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

use MWBM\Connections\Answer;
use MWBM\Connections\Fetcher;
use MWBM\Connections\Outcome;
use MWBM\Connections\Reading;
use MWBM\UkServices\BankHolidays;
use MWBM\UkServices\Catalogue;
use MWBM\UkServices\GovUkContent;
use MWBM\UkServices\GovUkPath;
use MWBM\UkServices\GovUkSearch;
use MWBM\UkServices\Nation;
use MWBM\UkServices\OsNames;
use MWBM\UkServices\OsPlaces;
use MWBM\UkServices\Postcode;

/** How many proofs the cases part must report. Change it when a proof is added or removed. */
const EXPECTED_PROOFS = 175;

$arguments = array_slice($argv, 1);
$lib = dirname(__DIR__, 3) . '/web/_core';
$mode = 'organiser';
$plants = true;
foreach ($arguments as $argument) {
    if (strncmp($argument, '--lib=', 6) === 0) {
        $lib = substr($argument, 6);
    } elseif ($argument === '--cases') {
        $mode = 'cases';
    } elseif ($argument === '--no-plants') {
        $plants = false;
    } else {
        fwrite(STDERR, "usage: php run.php [--no-plants] [--lib=FOLDER]\n");
        exit(1);
    }
}
exit($mode === 'cases' ? runCases($lib) : organise($lib, $plants));

// ============================================================================
// 🎬 Part 1: the organiser
// ============================================================================

function organise(string $lib, bool $plants): int
{
    $fixtures = dirname(__DIR__, 3) . '/tools/fixtures/ukgov';
    $before = hashLibrary($lib);
    $failed = 0;

    // The proofs, in a process of their own.
    [$code, $output] = runProgram([PHP_BINARY, __FILE__, '--cases', '--lib=' . $lib]);
    echo $output;
    if ($code !== 0 || preg_match('/the proofs reached their end: (\d+) of (\d+) passed/', $output, $found) !== 1 || (int) $found[1] !== EXPECTED_PROOFS || (int) $found[2] !== EXPECTED_PROOFS) {
        echo 'FAIL the proofs did not all pass, or did not report ' . EXPECTED_PROOFS . " of " . EXPECTED_PROOFS . ".\n";
        $failed++;
    }

    // The stand-alone check.
    [$code, $output] = runProgram([PHP_BINARY, __DIR__ . '/stands-alone.php', '--root=' . $lib]);
    $standsAlone = $code === 0 && strpos($output, 'the check reached its end') !== false;
    echo ($standsAlone ? 'ok   ' : 'FAIL ') . "U15 the libraries reach for nothing outside themselves, and the check fires on each planted file\n";
    if ($standsAlone !== true) {
        echo $output;
        $failed++;
    }

    if ($plants === true) {
        $failed += plantFaults($lib);
    }

    // The real libraries must be exactly as they were.
    $after = hashLibrary($lib);
    $same = $before === $after;
    echo ($same ? 'ok   ' : 'FAIL ') . "the libraries are byte for byte what they were before the planted faults (" . count($before) . " files)\n";
    if ($same !== true) {
        $failed++;
    }
    if (is_dir($fixtures) !== true) {
        echo "FAIL the fixtures folder is missing\n";
        $failed++;
    }
    echo 'the run reached its end: ' . ($failed === 0 ? 'everything passed' : "$failed part(s) FAILED") . "\n";

    return $failed === 0 ? 0 : 1;
}

/**
 * Every planted fault: [file under ukgov/ or connections/, text found once, what replaces it, the proof that must go red].
 * A proof id of U15 means the stand-alone check must go red instead.
 *
 * @return list<array{0:string,1:string,2:string,3:string,4:string}> [name, file, from, to, proof]
 */
function planted(): array
{
    $addNothing = static fn (string $php): string => $php;
    return [
        ['follow redirects for Ordnance Survey Names', 'ukgov/src/OsNames.php', '$this->fetcher, $address, self::MAX_BYTES, self::SECONDS, 0)', '$this->fetcher, $address, self::MAX_BYTES, self::SECONDS, 2)', 'U05'],
        ['follow redirects for Ordnance Survey Places', 'ukgov/src/OsPlaces.php', '$this->fetcher, $address, self::MAX_BYTES, self::SECONDS, 0)', '$this->fetcher, $address, self::MAX_BYTES, self::SECONDS, 1)', 'U05'],
        ['a longer wait for Ordnance Survey', 'ukgov/src/OsNames.php', 'public const SECONDS = 8;', 'public const SECONDS = 60;', 'U05'],
        ['put the address in the outcome when the fetch throws', 'connections/src/Reading.php', "return Outcome::failed(Outcome::UNREACHABLE);\n        }\n        \$failure", "return Outcome::success(\$address);\n        }\n        \$failure", 'U04'],
        ['accept any text that looks shaped like a postcode', 'ukgov/src/Postcode.php', 'return preg_match(self::PATTERN, $standard) === 1 ? $standard : null;', 'return $standard;', 'U06'],
        ['test with some other postcode than the public example', 'ukgov/src/OsPlaces.php', 'return $this->nationOf(Postcode::EXAMPLE, $key);', "return \$this->nationOf('B1 1AA', \$key);", 'U16'],
        ['let a path begin with a second slash', 'ukgov/src/GovUkPath.php', "strpos(\$path, '//') === false", 'true', 'U11'],
        ['let a path climb with two dots', 'ukgov/src/GovUkPath.php', "strpos(\$path, '..') === false && ", '', 'U11'],
        ['leave control characters in text taken from an answer', 'connections/src/Reading.php', "\$clean = preg_replace('/[\\x00-\\x1F\\x7F]+/u', ' ', \$value);", '$clean = $value;', 'U10'],
        ['let one bad bank holiday entry through', 'ukgov/src/BankHolidays.php', 'Reading::isRealDay($date) !== true || $title', 'false || $title', 'U03'],
        ['accept a bank holiday list with a missing nation', 'ukgov/src/BankHolidays.php', "if (is_array(\$list) !== true || is_array(\$list['events'] ?? null) !== true || \$list['events'] === [] || array_is_list(\$list['events']) !== true) {\n                return Outcome::failed(Outcome::NOT_UNDERSTOOD);\n            }", "if (is_array(\$list) !== true) {\n                continue;\n            }", 'U03'],
        ['copy an address out of the Places answer', 'ukgov/src/OsPlaces.php', "'count' => count(\$results)]", "'count' => count(\$results), 'first' => (\$results[0]['DPA']['ADDRESS'] ?? '')]", 'U08'],
        ['guess a country the reader has no word for', 'ukgov/src/OsNames.php', "\$nation = Nation::fromName(\$entry['COUNTRY'] ?? null);\n            if (\$nation === null) {", "\$nation = Nation::fromName(\$entry['COUNTRY'] ?? null) ?? 'england';\n            if (\$nation === null) {", 'U07'],
        ['count a place that is not the postcode asked about', 'ukgov/src/OsNames.php', "&& Postcode::normalise(\$entry['NAME1']) === \$asked;", '&& true;', 'U07'],
        ['read a refused key as an unreachable service', 'connections/src/Reading.php', '$answer->status === 401, $answer->status === 403 => Outcome::failed(Outcome::KEY_REFUSED),', '$answer->status === 401, $answer->status === 403 => Outcome::failed(Outcome::UNREACHABLE),', 'U04'],
        ['show a search hit whose link leaves GOV.UK', 'ukgov/src/GovUkSearch.php', "if (GovUkPath::isSafe(\$hit['link'] ?? null) !== true || \$title === '') {", "if (\$title === '') {", 'U10'],
        ['read the HTML of a GOV.UK page', 'ukgov/src/GovUkContent.php', "'updatedAt'   => \$updatedText,", "'updatedAt'   => \$updatedText, 'body' => (\$data['details']['body'] ?? ''),", 'U11'],
        ['believe a page that is not the page asked about', 'ukgov/src/GovUkContent.php', " || (\$data['base_path'] ?? null) !== \$path", '', 'U11'],
        ['allow an answer to nest without limit', 'connections/src/Reading.php', 'private const MAX_DEPTH = 32;', 'private const MAX_DEPTH = 100000;', 'U13'],
        ['mark a service that is not built as built', 'ukgov/src/Catalogue.php', "'name' => 'GOV.UK Notify',\n            'family' => 'GOV.UK website',\n            'built' => false,", "'name' => 'GOV.UK Notify',\n            'family' => 'GOV.UK website',\n            'built' => true,", 'U12'],
        ['let any text be a key', 'ukgov/src/OsKeyText.php', "if (preg_match('/^[A-Za-z0-9_-]{8,128}\\z/', \$key) !== 1) {", 'if (false) {', 'U09'],
        ['let a bare failure word through unchanged', 'connections/src/Outcome.php', "if (\$word === self::OK || isset(self::SENTENCES[\$word]) !== true) {", 'if (false) {', 'U13'],
        ['name a portal class in the library', 'ukgov/src/Nation.php', "public static function all(): array\n    {", "public static function all(): array\n    {\n        \\Portal\\Core\\Site::id();", 'U15'],
        ['call getenv in the library', 'ukgov/src/Nation.php', "public static function all(): array\n    {", "public static function all(): array\n    {\n        getenv('HOME');", 'U15'],
        ['read the request in the library', 'ukgov/src/Postcode.php', "public static function area(string \$text): string\n    {", "public static function area(string \$text): string\n    {\n        \$x = \$_SERVER['HTTP_HOST'];", 'U15'],
        ['log the address with error_log', 'ukgov/src/OsNames.php', "\$got = Reading::body(\$this->fetcher, \$address,", "error_log(\$address);\n        \$got = Reading::body(\$this->fetcher, \$address,", 'U15'],
        ['open a database connection in the library', 'ukgov/src/OsPlaces.php', "public function __construct(private readonly Fetcher \$fetcher)\n    {", "public function __construct(private readonly Fetcher \$fetcher)\n    {\n        \$db = new \\mysqli('x');", 'U15'],
    ];
}

/** @return int How many planted faults were NOT caught. */
function plantFaults(string $lib): int
{
    $missed = 0;
    $applied = 0;
    $scratch = sys_get_temp_dir() . '/ukgov-plants-' . bin2hex(random_bytes(6));
    foreach (planted() as $number => [$name, $file, $from, $to, $proof]) {
        $copy = $scratch . '/' . $number . '/_core';
        copyTree($lib . '/ukgov', $copy . '/ukgov');
        copyTree($lib . '/connections', $copy . '/connections');
        $path = $copy . '/' . $file;
        $text = (string) file_get_contents($path);
        if (substr_count($text, $from) !== 1) {
            echo "FAIL plant: \"$name\" could not be applied: the text to change was found " . substr_count($text, $from) . " times, not once ($file)\n";
            $missed++;
            continue;
        }
        file_put_contents($path, str_replace($from, $to, $text));
        $applied++;
        if ($proof === 'U15') {
            [$code, $output] = runProgram([PHP_BINARY, __DIR__ . '/stands-alone.php', '--root=' . $copy]);
            $red = $code !== 0 && strpos($output, 'Findings: 0') === false && strpos($output, 'proved itself') !== false;
        } else {
            [$code, $output] = runProgram([PHP_BINARY, __FILE__, '--cases', '--lib=' . $copy]);
            // A proof may have lettered parts (U05, U05b, U05c): any of them going red counts.
            $red = $code !== 0 && preg_match('/^FAIL ' . $proof . '[a-z]? /m', $output) === 1;
        }
        echo ($red ? 'ok   ' : 'FAIL ') . "plant: \"$name\" turns $proof red\n";
        if ($red !== true) {
            $missed++;
        }
    }
    removeTree($scratch);
    echo "planted faults applied: $applied of " . count(planted()) . "; caught: " . ($applied - $missed) . "\n";
    if (is_dir($scratch) === true) {
        echo "FAIL the scratch folder was not removed\n";
        $missed++;
    }

    return $missed;
}

/** @return array<string,string> every file of the two libraries, with a hash of its contents */
function hashLibrary(string $lib): array
{
    $hashes = [];
    foreach (['ukgov', 'connections'] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($lib . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() === true) {
                $hashes[$folder . '/' . substr($file->getPathname(), strlen($lib . '/' . $folder) + 1)] = hash_file('sha256', $file->getPathname());
            }
        }
    }
    ksort($hashes);

    return $hashes;
}

function copyTree(string $from, string $to): void
{
    mkdir($to, 0700, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
        $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        if ($item->isDir() === true) {
            mkdir($target, 0700, true);
        } else {
            copy($item->getPathname(), $target);
        }
    }
}

function removeTree(string $folder): void
{
    if (is_dir($folder) !== true) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() === true ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($folder);
}

/** @return array{0:int,1:string} exit code and everything it printed */
function runProgram(array $command): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (is_resource($process) !== true) {
        return [1, "could not start a program\n"];
    }
    $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output];
}

// ============================================================================
// 🧪 Part 2: the proofs
// ============================================================================

/**
 * A pretend fetcher: hands back what the test scripted and remembers what was
 * asked. (An anonymous class made on demand, because a named class that
 * implements the library's interface cannot be declared until the library is
 * loaded, which happens inside runCases().)
 */
function pretend(): object
{
    return new class () implements Fetcher {
        /** @var list<array{address:string,maxBytes:int,seconds:int,redirects:int}> */
        public array $asked = [];
        public ?Answer $reply = null;
        public ?\Throwable $throw = null;

        public function get(string $address, int $maxBytes, int $seconds, int $redirects): Answer
        {
            $this->asked[] = ['address' => $address, 'maxBytes' => $maxBytes, 'seconds' => $seconds, 'redirects' => $redirects];
            if ($this->throw !== null) {
                throw $this->throw;
            }

            return $this->reply ?? new Answer(0, '', 'unreachable');
        }
    };
}

function runCases(string $lib): int
{
    require $lib . '/ukgov/autoload.php';
    $fixtures = dirname(__DIR__, 3) . '/tools/fixtures/ukgov';
    $passed = 0;
    $ran = 0;
    $note = static function (bool $ok, string $id, string $what) use (&$passed, &$ran): void {
        $ran++;
        if ($ok === true) {
            $passed++;
        }
        echo ($ok === true ? 'ok   ' : 'FAIL ') . "$id $what\n";
    };
    $fixture = static fn (string $name): string => (string) file_get_contents($fixtures . '/HANDMADE-' . $name . '.json');
    $reply = static function (object $fetcher, int $status, string $body, string $reason = ''): object {
        $fetcher->reply = new Answer($status, $body, $reason);
        $fetcher->asked = [];
        $fetcher->throw = null;
        return $fetcher;
    };
    $key = 'SECRETKEY1234abcd';

    // ---- U01 loading ------------------------------------------------------
    $note(interface_exists(Fetcher::class) === true && class_exists(OsPlaces::class) === true, 'U01', 'the autoloader finds the library classes and the connections classes it stands on');
    $note(class_exists('MWBM\\UkServices\\..\\Postcode') === false && class_exists('MWBM\\UkServices\\Nope') === false, 'U01b', 'a class name cannot walk out of the folder, and a missing class is simply absent');

    // ---- U02/U03 bank holidays -------------------------------------------
    $good = BankHolidays::parse($fixture('bank-holidays'));
    $note($good->ok === true && array_keys((array) $good->data) === BankHolidays::NATIONS, 'U02', 'the saved bank holidays answer is read: the three nations, in order');
    $note($good->ok === true && count($good->data['england-and-wales']) === 4 && $good->data['england-and-wales'][3]['notes'] === 'Substitute day' && $good->data['northern-ireland'][1]['bunting'] === false, 'U02b', 'its entries keep date, title, notes and bunting');
    $entries = BankHolidays::entriesFor((array) $good->data, 'scotland');
    $note(count($entries) === 3 && array_keys($entries[0]) === ['date', 'title', 'notes'] && $entries[0]['date'] === '2026-01-02' && BankHolidays::entriesFor((array) $good->data, 'atlantis') === [], 'U02c', 'entriesFor() gives the holidays feature its own shape (date, title, notes), and nothing for an unknown nation');
    $raw = json_decode($fixture('bank-holidays'), true);
    $bad = static fn (callable $change): Outcome => BankHolidays::parse((string) json_encode($change($raw)));
    $cases = [
        'one entry with an impossible date' => static function (array $d): array { $d['scotland']['events'][1]['date'] = '2026-02-30'; return $d; },
        'one entry with no title' => static function (array $d): array { $d['scotland']['events'][1]['title'] = '  '; return $d; },
        'one entry that is not an object' => static function (array $d): array { $d['scotland']['events'][1] = 'x'; return $d; },
        'one entry with a date as a number' => static function (array $d): array { $d['scotland']['events'][1]['date'] = 20260101; return $d; },
        'a missing nation' => static function (array $d): array { unset($d['scotland']); return $d; },
        'a nation with no events' => static function (array $d): array { $d['scotland']['events'] = []; return $d; },
        'the wrapped form the real answer does not have' => static function (array $d): array { return ['divisions' => $d]; },
        'the events as an object, not a list' => static function (array $d): array { $d['scotland']['events'] = ['a' => $d['scotland']['events'][0]]; return $d; },
    ];
    foreach ($cases as $what => $change) {
        $outcome = $bad($change);
        $note($outcome->ok === false && $outcome->word === 'not-understood', 'U03', "bank holidays: $what is refused whole, never half used");
    }
    $text = $fixture('bank-holidays');
    foreach ([
        'a cut-off answer' => substr($text, 0, (int) (strlen($text) / 2)),
        'an empty answer' => '',
        'a web page' => '<html><body>Sorry, we are down.</body></html>',
        'a bare number' => '42',
        'the word null' => 'null',
        'a list' => '[]',
    ] as $what => $body) {
        $outcome = BankHolidays::parse($body);
        $note($outcome->ok === false && $outcome->word === 'not-understood', 'U03', "bank holidays: $what is refused");
    }
    $fetcher = $reply(pretend(), 200, $fixture('bank-holidays'));
    $viaFetch = (new BankHolidays($fetcher))->fetch();
    $note($viaFetch->ok === true && count($fetcher->asked) === 1 && $fetcher->asked[0]['address'] === 'https://www.gov.uk/bank-holidays.json' && $fetcher->asked[0]['redirects'] <= 2 && $fetcher->asked[0]['maxBytes'] === 1048576, 'U03b', 'fetch() asks exactly the one fixed address, at most two redirects, with a size limit');
    $notUtf = (new BankHolidays($reply(pretend(), 200, "{\"a\":\"\xB1\xB2\"}")))->fetch();
    $note($notUtf->ok === false && $notUtf->word === 'not-understood', 'U03c', 'an answer that is not valid text is refused');

    // ---- U04 what a failed fetch becomes ---------------------------------
    $statuses = [[401, 'key-refused'], [403, 'key-refused'], [404, 'not-found'], [410, 'not-found'], [422, 'not-valid'], [400, 'not-valid'], [429, 'too-many'], [500, 'unreachable'], [503, 'unreachable'], [302, 'not-understood'], [204, 'not-understood']];
    foreach ($statuses as [$status, $word]) {
        $outcome = (new BankHolidays($reply(pretend(), $status, '')))->fetch();
        $note($outcome->ok === false && $outcome->word === $word, 'U04', "HTTP $status becomes \"$word\" (got \"" . $outcome->word . '")');
    }
    foreach ([['too-slow', 'too-slow'], ['unreachable', 'unreachable'], ['too-big', 'not-understood'], ['', 'unreachable'], ['something-else', 'unreachable']] as [$reason, $word]) {
        $outcome = (new BankHolidays($reply(pretend(), 0, '', $reason)))->fetch();
        $note($outcome->ok === false && $outcome->word === $word, 'U04', "no reply with reason \"$reason\" becomes \"$word\"");
    }
    // A fetcher that throws, with the address (and so a key) in its message.
    $fetcher = pretend();
    $fetcher->throw = new RuntimeException('could not reach https://api.os.uk/x?key=' . $key);
    $thrown = (new OsNames($fetcher))->nationOf('SW1A 2AA', $key);
    $note($thrown->ok === false && $thrown->word === 'unreachable' && strpos(var_export($thrown, true) . $thrown->sentence(), $key) === false && strpos(var_export($thrown, true), 'api.os.uk') === false, 'U04', 'a fetcher that throws gives "unreachable", and nothing of its message (address, key) is kept');

    // ---- U05 redirects, size, time ---------------------------------------
    $os = $reply(pretend(), 200, $fixture('os-names-found'));
    (new OsNames($os))->nationOf('SW1A 2AA', $key);
    $note(count($os->asked) === 1 && $os->asked[0]['redirects'] === 0 && $os->asked[0]['seconds'] <= 8 && $os->asked[0]['maxBytes'] <= 1048576, 'U05', 'Ordnance Survey Names is asked with NO redirects, at most 8 seconds and a size limit (the key is in the address)');
    $os = $reply(pretend(), 200, $fixture('os-places-england'));
    (new OsPlaces($os))->nationOf('SW1A 2AA', $key);
    $note(count($os->asked) === 1 && $os->asked[0]['redirects'] === 0 && $os->asked[0]['seconds'] <= 8 && $os->asked[0]['maxBytes'] <= 1048576, 'U05b', 'Ordnance Survey Places is asked with NO redirects, at most 8 seconds and a size limit');
    $gov = $reply(pretend(), 200, $fixture('search'));
    (new GovUkSearch($gov))->find('gift aid');
    $note($gov->asked[0]['redirects'] <= 2 && $gov->asked[0]['seconds'] <= 15, 'U05c', 'GOV.UK Search is asked with at most two redirects and 15 seconds');

    // ---- U06 postcodes ---------------------------------------------------
    foreach (['SW1A 2AA' => 'SW1A 2AA', 'sw1a2aa' => 'SW1A 2AA', '  sw1a  2aa ' => null, 'EH1 1YZ' => 'EH1 1YZ', 'M1 1AE' => 'M1 1AE', 'B33 8TH' => 'B33 8TH', 'CR2 6XH' => 'CR2 6XH', 'DN55 1PT' => 'DN55 1PT', 'BT1 5GS' => 'BT1 5GS', 'GIR 0AA' => 'GIR 0AA'] as $in => $want) {
        $note(Postcode::normalise($in) === $want, 'U06', 'postcode "' . $in . '" is ' . ($want === null ? 'refused' : 'read as ' . $want));
    }
    $notPostcodes = ['', ' ', '10 Downing Street SW1A 2AA', 'SW1A 2AA, London', '10 SW1A 2AA', 'ZZ99 9ZZ', 'SW1A', 'SW1A 2A', 'SW1A 2AAA', 'A1 1AA1', "SW1A\n2AA", 'SW1A-2AA', 'SW1A 2AA; DROP', 'QW1A 2AA', 'SW1A 2CC', '<b>SW1A</b>', "SW1A\x002AA"];
    foreach ($notPostcodes as $text) {
        $note(Postcode::normalise($text) === null, 'U06', 'not a postcode: ' . json_encode($text));
    }
    foreach (['OsNames', 'OsPlaces'] as $class) {
        $fetcher = $reply(pretend(), 200, '{}');
        $service = $class === 'OsNames' ? new OsNames($fetcher) : new OsPlaces($fetcher);
        $outcomes = [];
        foreach (['10 Downing Street, London SW1A 2AA', 'London', '', 'Mrs Smith, SW1A 2AA'] as $wrong) {
            $outcomes[] = $service->nationOf($wrong, $key)->word;
        }
        $note($outcomes === ['not-valid', 'not-valid', 'not-valid', 'not-valid'] && $fetcher->asked === [], 'U06b', "$class refuses a whole address, a town or nothing BEFORE any request is made");
    }

    // ---- U07 Ordnance Survey Names ---------------------------------------
    $parse = static fn (string $body, string $postcode = 'SW1A 2AA'): Outcome => OsNames::parse($body, $postcode);
    $note($parse($fixture('os-names-found'))->data === ['nation' => 'england'], 'U07', 'Names: a postcode in England is england (a named road with the same words is ignored)');
    $note($parse($fixture('os-names-scotland'), 'EH1 1YZ')->data === ['nation' => 'scotland'], 'U07', 'Names: a postcode in Scotland is scotland');
    $none = $parse($fixture('os-names-none'));
    $note($none->ok === true && $none->data === ['nation' => 'none'], 'U07', 'Names: nothing found is "none", a good answer');
    $note($parse($fixture('os-names-found'), 'EH1 1YZ')->data === ['nation' => 'none'], 'U07', 'Names: a postcode other than the one asked about is not counted');
    $unknown = $parse($fixture('os-names-unknown-country'));
    $note($unknown->ok === false && $unknown->word === 'not-understood', 'U07', 'Names: a country the reader has no word for is refused, never guessed');
    $mixedRaw = json_decode($fixture('os-names-found'), true);
    $mixedRaw['results'][1]['GAZETTEER_ENTRY'] = ['NAME1' => 'SW1A 2AA', 'LOCAL_TYPE' => 'Postcode', 'COUNTRY' => 'Wales'];
    $note($parse((string) json_encode($mixedRaw))->data === ['nation' => 'mixed'], 'U07', 'Names: two different countries for one postcode is "mixed"');
    foreach (['an answer with no header' => '{"results":[]}', 'results that are not a list' => '{"header":{},"results":{"a":1}}', 'a result with no entry' => '{"header":{},"results":[{"x":1}]}', 'not JSON' => 'nope', 'a web page' => '<html></html>'] as $what => $body) {
        $outcome = $parse($body);
        $note($outcome->ok === false && $outcome->word === 'not-understood', 'U07', "Names: $what is refused");
    }
    foreach (['england' => 'England', 'wales' => 'Wales', 'northern-ireland' => 'Northern Ireland', 'outside-uk' => 'Isle of Man'] as $nation => $country) {
        $raw2 = json_decode($fixture('os-names-found'), true);
        $raw2['results'] = [['GAZETTEER_ENTRY' => ['NAME1' => 'SW1A 2AA', 'LOCAL_TYPE' => 'Postcode', 'COUNTRY' => $country]]];
        $note($parse((string) json_encode($raw2))->data === ['nation' => $nation], 'U07', "Names: $country is $nation");
    }

    // ---- U08 Ordnance Survey Places --------------------------------------
    $places = OsPlaces::parse($fixture('os-places-england'));
    $note($places->ok === true && $places->data === ['nation' => 'england', 'count' => 2], 'U08', 'Places: two addresses in England is england, with a count');
    $mixed = OsPlaces::parse($fixture('os-places-mixed'));
    $note($mixed->ok === true && $mixed->data['nation'] === 'mixed', 'U08', 'Places: England and Wales together is "mixed"');
    $unknownCode = OsPlaces::parse($fixture('os-places-unknown-code'));
    $note($unknownCode->ok === false && $unknownCode->word === 'not-understood', 'U08', 'Places: an unknown country letter is refused, never guessed');
    $note(OsPlaces::parse($fixture('os-places-none'))->data === ['nation' => 'none', 'count' => 0], 'U08', 'Places: nothing found is "none"');
    $dump = json_encode($places->data) . var_export($places, true);
    $note(strpos($dump, 'DOWNING') === false && strpos($dump, '100023336956') === false && strpos($dump, 'ADDRESS') === false && strpos($dump, 'SW1A') === false, 'U08', 'Places: NO address text, house number or property number is copied out of the answer');
    foreach (['E' => 'england', 'W' => 'wales', 'S' => 'scotland', 'N' => 'northern-ireland', 'L' => 'outside-uk', 'M' => 'outside-uk', 'J' => 'none', 'e' => 'england'] as $code => $nation) {
        $raw3 = json_decode($fixture('os-places-england'), true);
        $raw3['results'] = [['DPA' => ['COUNTRY_CODE' => $code]]];
        $note(OsPlaces::parse((string) json_encode($raw3))->data['nation'] === $nation, 'U08', "Places: country letter $code is $nation");
    }
    $raw4 = json_decode($fixture('os-places-england'), true);
    $raw4['results'] = [['DPA' => ['COUNTRY_CODE' => 'J']], ['DPA' => ['COUNTRY_CODE' => 'E']]];
    $note(OsPlaces::parse((string) json_encode($raw4))->data['nation'] === 'england', 'U08', 'Places: a record with no country (J) is left out, not counted as abroad');
    foreach (['no header' => '{"results":[]}', 'not JSON' => 'x', 'a result with no DPA' => '{"header":{},"results":[{"LPI":{}}]}'] as $what => $body) {
        $note(OsPlaces::parse($body)->word === 'not-understood', 'U08', "Places: $what is refused");
    }

    // ---- U09 the key ------------------------------------------------------
    $leaks = 0;
    $seen = [];
    foreach (['names', 'places'] as $which) {
        foreach ([[200, $fixture($which === 'names' ? 'os-names-found' : 'os-places-england'), ''], [401, 'denied', ''], [403, '', ''], [404, '', ''], [429, '', ''], [500, '', ''], [200, 'not json', ''], [0, '', 'too-slow'], [0, '', 'unreachable'], [0, '', 'too-big']] as [$status, $body, $why]) {
            $fetcher = $reply(pretend(), $status, $body, $why);
            $service = $which === 'names' ? new OsNames($fetcher) : new OsPlaces($fetcher);
            $outcome = $service->nationOf('SW1A 2AA', $key);
            $seen[] = $outcome->word;
            $whole = var_export($outcome, true) . $outcome->sentence() . json_encode($outcome->data);
            if (strpos($whole, $key) !== false || strpos($whole, 'api.os.uk') !== false || strpos($whole, 'key=') !== false) {
                $leaks++;
            }
        }
    }
    $note($leaks === 0 && count($seen) === 20, 'U09', 'the key (and the address it travels in) appears in NO outcome, whatever the answer: ' . count($seen) . ' answers tried');
    $fetcher = $reply(pretend(), 200, $fixture('os-names-found'));
    (new OsNames($fetcher))->nationOf('sw1a2aa', $key);
    $address = $fetcher->asked[0]['address'] ?? '';
    $note(strncmp($address, 'https://api.os.uk/search/names/v1/find?', 39) === 0 && strpos($address, 'key=' . $key) !== false && strpos($address, 'SW1A%202AA') !== false && substr_count($address, '&') === 2, 'U09b', 'the key goes to the fetcher INSIDE the address, with the standard postcode, and nothing else is added');
    $fetcher = $reply(pretend(), 200, $fixture('os-places-england'));
    (new OsPlaces($fetcher))->nationOf('SW1A 2AA', $key);
    $address = $fetcher->asked[0]['address'] ?? '';
    $note(strncmp($address, 'https://api.os.uk/search/places/v1/postcode?', 44) === 0 && strpos($address, 'key=' . $key) !== false && substr_count($address, '&') === 3, 'U09c', 'Places: likewise (postcode, dataset, most results, key)');
    foreach (['' => 'no-key', '   ' => 'no-key', 'short' => 'key-refused', "abc def ghi jkl" => 'key-refused', 'a&b=c&key=zzzzzzzz' => 'key-refused', "abcd\nefghijkl" => 'key-refused', "abcdefghijkl\n" => 'key-refused', str_repeat('a', 200) => 'key-refused'] as $badKey => $word) {
        $fetcher = $reply(pretend(), 200, '{}');
        $outcome = (new OsNames($fetcher))->nationOf('SW1A 2AA', (string) $badKey);
        $outcome2 = (new OsPlaces($fetcher))->nationOf('SW1A 2AA', (string) $badKey);
        $note($outcome->word === $word && $outcome2->word === $word && $fetcher->asked === [], 'U09d', 'a key that is empty or cannot go safely in an address is refused with "' . $word . '" and no request is made: ' . json_encode(substr((string) $badKey, 0, 20)));
    }

    // ---- U10 GOV.UK search ----------------------------------------------
    $found = GovUkSearch::parse($fixture('search'));
    $note($found->ok === true && count($found->data['hits']) === 2 && $found->data['dropped'] === 2, 'U10', 'Search: two good hits kept, the two with unsafe links dropped and counted');
    $note($found->data['hits'][0]['path'] === '/donating-to-charity/gift-aid' && $found->data['hits'][0]['title'] === 'Donating to charity: Gift Aid' && $found->data['hits'][0]['when'] === '2025-06-03T10:15:00.000+01:00', 'U10', 'Search: a hit gives title, path and date and never a full address');
    $paths = array_column($found->data['hits'], 'path');
    $note(in_array('https://evil.example/phish', $paths, true) === false && strpos(json_encode($found->data), 'evil.example') === false, 'U10', 'Search: a link leaving GOV.UK is never returned');
    $hostile = json_decode($fixture('search'), true);
    $hostile['results'][0]['title'] = "<script>alert(1)</script>\x07Gift\nAid";
    $shown = GovUkSearch::parse((string) json_encode($hostile));
    $note($shown->ok === true && $shown->data['hits'][0]['title'] === "<script>alert(1)</script> Gift Aid", 'U10', 'Search: a title holding script is returned as TEXT (control characters become spaces), for the page to escape');
    $note(Reading::plainText("a\x00b\x1Fc\x7Fd", 10) === 'a b c d' && Reading::plainText(['x'], 5) === '' && Reading::plainText(str_repeat('é', 50), 10) === str_repeat('é', 10), 'U10b', 'plain text: control characters out, not-text gives nothing, cut by characters not bytes');
    $fetcher = $reply(pretend(), 200, $fixture('search'));
    (new GovUkSearch($fetcher))->find('gift aid & "dbs"', 500);
    $address = $fetcher->asked[0]['address'] ?? '';
    $note($address === 'https://www.gov.uk/api/search.json?q=gift%20aid%20%26%20%22dbs%22&count=20', 'U10c', 'Search: the words are encoded into the address, and the number of hits is held to 20 (' . $address . ')');
    foreach (['' => 'empty', '   ' => 'only spaces', str_repeat('x', 101) => 'too long', "gift\naid" => 'a line break', "gift\x00aid" => 'a control character', "\xB1\xB2" => 'not valid text'] as $words => $what) {
        $fetcher = $reply(pretend(), 200, $fixture('search'));
        $outcome = (new GovUkSearch($fetcher))->find((string) $words);
        $note($outcome->word === 'not-valid' && $fetcher->asked === [], 'U10d', "Search: words that are $what are refused before any request");
    }
    $note(GovUkSearch::parse('{"results":{"a":1}}')->word === 'not-understood' && GovUkSearch::parse('{"total":1}')->word === 'not-understood' && GovUkSearch::parse('{"results":[1]}')->word === 'not-understood', 'U10e', 'Search: an answer with no list of results, or a result that is not an object, is refused');

    // ---- U11 GOV.UK content ---------------------------------------------
    $live = GovUkContent::parse($fixture('content-live'), '/bank-holidays');
    $note($live->ok === true && $live->data === ['title' => 'UK bank holidays', 'description' => 'Hand-made description.', 'updatedAt' => '2025-02-28T09:30:00.000+00:00', 'state' => 'live'], 'U11', 'Content: a live page gives title, description, the date GOV.UK gives, and state "live"');
    $note(GovUkContent::parse($fixture('content-withdrawn'), '/bank-holidays')->data['state'] === 'withdrawn', 'U11', 'Content: a withdrawn page says "withdrawn"');
    $note(GovUkContent::parse($fixture('content-redirect'), '/bank-holidays')->data['state'] === 'moved', 'U11', 'Content: a redirect says "moved"');
    $note(GovUkContent::parse($fixture('content-gone'), '/bank-holidays')->word === 'not-found', 'U11', 'Content: a page marked gone is "not-found"');
    // Real answers saved on 25 December 2026 (Gate 0).
    $real = static fn (string $name): string => (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/ukgov/REAL-' . $name . '.json');
    foreach (['content-live' => 'live', 'content-redirect' => 'moved', 'content-withdrawn' => 'withdrawn'] as $name => $state) {
        $body = $real($name);
        $read = GovUkContent::parse($body, (string) (json_decode($body, true, 512)['base_path'] ?? ''));
        $note($read->ok === true && $read->data['state'] === $state, 'U11', "Content: the REAL $state answer is read as $state");
    }
    $note(strpos(json_encode($live->data), 'HTML that must never') === false && array_keys($live->data) === ['title', 'description', 'updatedAt', 'state'], 'U11', 'Content: the page\'s own HTML is never read, so none can reach a screen');
    $note(GovUkContent::parse($fixture('content-live'), '/something-else')->word === 'not-understood', 'U11', 'Content: an answer for a different page than the one asked about is refused');
    $path = static fn (string $p): bool => GovUkPath::isSafe($p);
    $good = ['/bank-holidays', '/donating-to-charity/gift-aid', '/government/collections/dbs-check-requests-guidance-for-employers', '/a.b_c-d~e/f'];
    $badPaths = ['', '/', 'bank-holidays', '//evil.example/x', '/a//b', '/a/../b', '/..', '/a/./..', '/a?x=1', '/a#x', '/a\\b', '/a%2e%2e/b', '/a b', "/a\nb", '/a:80', 'https://www.gov.uk/a', '/' . str_repeat('a', 200), '/a;b', "/a\x00", "/a\n"];
    $note(array_filter($good, $path) === $good, 'U11b', 'Content: ordinary GOV.UK paths are accepted');
    foreach ($badPaths as $p) {
        $note($path($p) === false, 'U11c', 'Content: refused path ' . json_encode(substr($p, 0, 30)));
    }
    $fetcher = $reply(pretend(), 200, $fixture('content-live'));
    $about = (new GovUkContent($fetcher))->about('/bank-holidays');
    $note($about->ok === true && ($fetcher->asked[0]['address'] ?? '') === 'https://www.gov.uk/api/content/bank-holidays', 'U11d', 'Content: the address is the fixed host plus the checked path');
    $fetcher = $reply(pretend(), 200, '{}');
    $refused = (new GovUkContent($fetcher))->about('//evil.example/x');
    $note($refused->word === 'not-valid' && $fetcher->asked === [], 'U11e', 'Content: an unsafe path is refused with no request');
    $note((new GovUkContent($reply(pretend(), 404, '')))->about('/nope')->word === 'not-found', 'U11f', 'Content: a 404 is "not-found"');

    // ---- U12 catalogue ---------------------------------------------------
    $all = Catalogue::SERVICES;
    $built = Catalogue::built();
    $note(count($all) === 17 && $built === ['bankHolidays', 'govUkSearch', 'govUkContent', 'osNames', 'osPlaces'], 'U12', 'the catalogue lists 17 services and exactly five are built');
    $problems = [];
    foreach ($all as $key => $entry) {
        foreach (['name', 'family', 'cost', 'limits', 'sends', 'usedFor', 'aboutPeople'] as $field) {
            if (trim((string) $entry[$field]) === '') {
                $problems[] = "$key.$field is empty";
            }
        }
        if (in_array($entry['family'], Catalogue::FAMILIES, true) !== true) {
            $problems[] = "$key has an unknown family";
        }
        if ($entry['built'] === true && ($entry['whyNot'] !== '' || $entry['detail'] !== '')) {
            $problems[] = "$key is built yet gives a reason it is not";
        }
        if ($entry['built'] === false && ($entry['whyNot'] === '' || $entry['detail'] === '' || $entry['needsKey'] === true)) {
            $problems[] = "$key is not built yet gives no reason, or asks for a key";
        }
        if (preg_match('/https?:|www\.|crown|logo/i', json_encode($entry)) === 1) {
            $problems[] = "$key holds an address or looks official";
        }
    }
    $note($problems === [], 'U12b', 'every entry is complete; each unbuilt one says why and has no key; none holds an address or looks official' . ($problems === [] ? '' : ': ' . implode('; ', $problems)));
    $note(Catalogue::isBuilt('notify') === false && Catalogue::isBuilt('pay') === false && Catalogue::isBuilt('osNames') === true && Catalogue::isBuilt('nonsense') === false && Catalogue::get('nonsense') === null, 'U12c', 'Notify and Pay are listed, not built; an unknown key is neither');
    $note(Catalogue::SERVICES['osPlaces']['needsKey'] === true && Catalogue::SERVICES['osNames']['needsKey'] === true && Catalogue::SERVICES['bankHolidays']['needsKey'] === false && strpos(Catalogue::SERVICES['osPlaces']['cost'], 'Paid') === 0 && strpos(Catalogue::SERVICES['osPlaces']['limits'], '20 a day') !== false, 'U12d', 'the paid service is marked paid, needs a key, and states the daily limit');

    // ---- U13 outcome and reading ----------------------------------------
    $words = Outcome::words();
    $note($words === ['ok', 'no-key', 'key-refused', 'not-found', 'too-many', 'too-slow', 'unreachable', 'not-understood', 'not-valid'], 'U13', 'there are exactly nine outcome words');
    $note(Outcome::failed('anything')->word === 'not-understood' && Outcome::failed('ok')->ok === false && Outcome::failed('ok')->word === 'not-understood', 'U13b', 'a word that is not on the list (or "ok" as a failure) becomes "not-understood"');
    $sentences = true;
    foreach ($words as $word) {
        $sentence = ($word === 'ok' ? Outcome::success(null) : Outcome::failed($word))->sentence();
        if ($sentence === '' || preg_match('/https?:|key=|\.uk/i', $sentence) === 1) {
            $sentences = false;
        }
    }
    $note($sentences === true, 'U13c', 'each word has a plain sentence, and none holds an address');
    $deep = str_repeat('[', 40) . str_repeat(']', 40);
    $note(Reading::json($deep) === null && Reading::json('[[1]]') === [[1]] && Reading::json('7') === null && Reading::json('"x"') === null && Reading::json('{"a":') === null, 'U13d', 'JSON: nesting 40 deep, a bare number or word, and a cut-off answer are all refused');
    $note(Reading::isRealDay('2026-02-28') === true && Reading::isRealDay('2028-02-29') === true && Reading::isRealDay('2026-02-29') === false && Reading::isRealDay('2026-13-01') === false && Reading::isRealDay('26-01-01') === false && Reading::isRealDay('0999-01-01') === false && Reading::isRealDay("2026-01-01\n") === false, 'U13e', 'real days only, written YYYY-MM-DD');

    // ---- U14 addresses ---------------------------------------------------
    $hosts = [];
    foreach ([BankHolidays::ADDRESS, GovUkSearch::ADDRESS, GovUkContent::ADDRESS, OsNames::ADDRESS, OsPlaces::ADDRESS] as $constant) {
        $parts = parse_url($constant);
        $hosts[] = ($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . (isset($parts['query']) ? '?' : '') . (isset($parts['port']) ? ':' : '');
    }
    $note($hosts === ['https://www.gov.uk', 'https://www.gov.uk', 'https://www.gov.uk', 'https://api.os.uk', 'https://api.os.uk'], 'U14', 'the five fixed addresses are https on only www.gov.uk and api.os.uk, with no query, port or login in them');

    // ---- U16 the connection tests -----------------------------------------
    $fetcher = $reply(pretend(), 200, $fixture('os-names-found'));
    $tested = (new OsNames($fetcher))->test($key);
    $note($tested->ok === true && strpos($fetcher->asked[0]['address'], 'SW1A%202AA') !== false && count($fetcher->asked) === 1, 'U16', 'testing Names sends the fixed public example postcode and nothing else');
    $fetcher = $reply(pretend(), 200, $fixture('os-places-england'));
    $tested = (new OsPlaces($fetcher))->test($key);
    $note($tested->ok === true && strpos($fetcher->asked[0]['address'], 'postcode=SW1A%202AA') !== false && count($fetcher->asked) === 1, 'U16', 'testing Places sends the fixed public example postcode and nothing else (one paid request)');
    $fetcher = $reply(pretend(), 200, $fixture('bank-holidays'));
    $note((new BankHolidays($fetcher))->test()->ok === true && (new BankHolidays($reply(pretend(), 500, '')))->test()->word === 'unreachable', 'U16', 'testing Bank Holidays keeps nothing, and reports a failure by its word');
    $fetcher = $reply(pretend(), 200, $fixture('search'));
    (new GovUkSearch($fetcher))->test();
    $note(($fetcher->asked[0]['address'] ?? '') === 'https://www.gov.uk/api/search.json?q=tax&count=1', 'U16', 'testing GOV.UK Search sends one fixed plain word');
    $fetcher = $reply(pretend(), 200, $fixture('content-live'));
    (new GovUkContent($fetcher))->test();
    $note(($fetcher->asked[0]['address'] ?? '') === 'https://www.gov.uk/api/content/bank-holidays', 'U16', 'testing GOV.UK Content asks for one fixed public page');
    $note(Nation::together([]) === 'none' && Nation::together(['wales', 'wales']) === 'wales' && Nation::together(['wales', 'england']) === 'mixed' && Nation::fromCode(5) === null && Nation::fromName(null) === null, 'U16b', 'combining nations: none, agreeing, mixed; non-text is unknown');

    echo "\n";
    echo "the proofs reached their end: $passed of $ran passed\n";

    return $passed === $ran ? 0 : 1;
}
