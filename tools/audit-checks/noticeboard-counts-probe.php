<?php
/**
 * Reads PHP source with PHP's own tokeniser and prints, as JSON, every place that reads something which could
 * identify a visitor: the network address, the browser's name, the referrer, any other request header, a cookie,
 * a session id, or the environment.
 *
 * Path: tools/audit-checks/noticeboard-counts-probe.php
 * Used by: tools/audit-checks/check_noticeboard_counts_anonymous.py (#1257, B3, D-279)
 *
 * Usage: php noticeboard-counts-probe.php <mode> < source
 *   mode `whole`      every token of the source is judged;
 *   mode `statements` only statements that mention NoticeboardCounts are judged (for files that do other
 *                     things too, such as the public door), and the number of such mentions is reported.
 *
 * Comments are separate tokens (T_COMMENT, T_DOC_COMMENT) and are never judged, so a note saying "we never read
 * REMOTE_ADDR" cannot trip it. A string literal IS judged, because a header name can be built from one.
 */
declare(strict_types=1);

$mode = $argv[1] ?? 'whole';
$src  = (string) stream_get_contents(STDIN);
$tokens = token_get_all($src);

/** Names whose appearance as a function call or class constant reads the visitor. */
const FORBIDDEN_CALLS = ['session_id', 'getallheaders', 'apache_request_headers', 'getenv', 'get_browser', 'session_start'];
/** Substrings that, in a string literal, name something that identifies a visitor. */
const FORBIDDEN_STRINGS = ['REMOTE_ADDR', 'HTTP_', 'X-FORWARDED', 'FORWARDED_FOR', 'CLIENT_IP', 'USER_AGENT', 'REFERER', 'REFERRER'];
/** Variables that hold the visitor's own data. */
const FORBIDDEN_VARS = ['$_COOKIE', '$_REQUEST', '$_SESSION', '$_ENV'];

$found = [];
$mentions = 0;
$n = count($tokens);
$line = 1;

/** Judge tokens $from..$to. */
$judge = static function (int $from, int $to) use ($tokens, &$found): void {
    $line = 0;
    for ($i = $from; $i <= $to; $i++) {
        $t = $tokens[$i];
        if (is_array($t) === true) {
            $line = $t[2];
            [$id, $text] = $t;
            if ($id === T_COMMENT || $id === T_DOC_COMMENT || $id === T_INLINE_HTML) {
                continue;
            }
            if ($id === T_VARIABLE && in_array($text, FORBIDDEN_VARS, true) === true) {
                $found[] = ['line' => $line, 'what' => $text];
            }
            if ($id === T_STRING && in_array(strtolower($text), FORBIDDEN_CALLS, true) === true) {
                $found[] = ['line' => $line, 'what' => $text . '()'];
            }
            if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                foreach (FORBIDDEN_STRINGS as $bad) {
                    if (stripos($text, $bad) !== false) {
                        $found[] = ['line' => $line, 'what' => 'a string naming ' . $bad];
                        break;
                    }
                }
            }
            // A bare constant or a Logger helper that carries the visitor.
            if ($id === T_STRING && in_array($text, ['clientIp', 'remoteAddress', 'recordableAddress', 'sessionFingerprint', 'sessionFacts', 'userAgent'], true) === true) {
                $found[] = ['line' => $line, 'what' => $text];
            }
        }
    }
};

if ($mode === 'whole') {
    $judge(0, $n - 1);
} else {
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (is_array($t) === true && $t[0] === T_STRING && $t[1] === 'NoticeboardCounts') {
            $mentions++;
            // The statement: back to the last ; { } and on to the next ;
            $a = $i;
            while ($a > 0) {
                $p = $tokens[$a - 1];
                if ($p === ';' || $p === '{' || $p === '}') {
                    break;
                }
                $a--;
            }
            $b = $i;
            while ($b < $n - 1 && $tokens[$b] !== ';') {
                $b++;
            }
            $judge($a, $b);
        }
    }
}
echo json_encode(['mentions' => $mentions, 'found' => $found], JSON_UNESCAPED_SLASHES), "\n";
