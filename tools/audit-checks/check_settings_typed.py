#!/usr/bin/env python3
"""Every setting the install script seeds has a type in the settings schema.

web/_core/data/settings-schema.php says what kind of value each setting holds,
which is what the Settings pages check a typed value against (#1240). A
seeded setting with no type would be accepted as any text at all, and a key
named in the schema that is not seeded is usually a typing mistake. Both fail.

The list of seeded keys comes from check_settings_labelled.py, and the schema
is read by PHP itself, so there is no second copy of either rule.
"""
import importlib.util
import json
import shutil
import subprocess
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]

spec = importlib.util.spec_from_file_location('labelled', HERE / 'check_settings_labelled.py')
labelled = importlib.util.module_from_spec(spec)
spec.loader.exec_module(labelled)


def locked_topic_keys(php: str) -> list:
    """A topic page saves without asking the general editor's locks, so a
    question for a locked key would be a way round its own page. The lock
    methods are found by reading web/_core, so a new one is included by itself.
    """
    code = r'''
        $core = $argv[1];
        spl_autoload_register(static function (string $c) use ($core): void {
            $f = $core . '/' . substr($c, strlen('Portal\\Core\\')) . '.php';
            if (str_starts_with($c, 'Portal\\Core\\') && is_file($f)) { require $f; }
        });
        $d = require $core . '/data/settings-schema.php';
        $methods = [];
        foreach (glob($core . '/*.php') as $file) {
            if (preg_match_all('/public static function (\w*[lL]ockedInGeneralEditor)\(/', (string) file_get_contents($file), $m)) {
                foreach ($m[1] as $name) { $methods[] = new ReflectionMethod('Portal\\Core\\' . basename($file, '.php'), $name); }
            }
        }
        if (count($methods) < 15) { echo "only " . count($methods) . " lock methods were found: the reader has stopped working\n"; }
        $asked = 0;
        foreach ($d['topics'] as $topic) {
            foreach ($topic['sections'] as $section) {
                foreach ($section['fields'] ?? [] as $field) {
                    $asked++;
                    foreach ($methods as $method) {
                        $args = array_slice([$field['key'], true, true], 0, $method->getNumberOfParameters());
                        if ($method->invokeArgs(null, $args) !== false) {
                            echo $field['key'] . ' is on a topic page and is locked in the general editor by '
                                . $method->class . '::' . $method->name . "()\n";
                        }
                    }
                }
            }
        }
        if ($asked < 40) { echo "only $asked topic questions were found: the reader has stopped working\n"; }
    '''
    out = subprocess.run([php, '-r', code, '--', str(ROOT / 'web/_core')], capture_output=True, text=True)
    if out.returncode != 0:
        return ['the locks on topic questions could not be checked: ' + (out.stderr or out.stdout).strip()[:800]]
    return [line for line in out.stdout.splitlines() if line.strip()]


def main() -> int:
    php = shutil.which('php')
    if php is None:
        print('FAIL: php is needed to read the settings schema and is not on the PATH')
        return 1
    code = '$d = require $argv[1]; echo json_encode(["keys" => array_keys($d["keys"]), "families" => array_column($d["families"], 0), "unused" => $d["unused"]]);'
    out = subprocess.run([php, '-r', code, '--', str(ROOT / 'web/_core/data/settings-schema.php')],
                         capture_output=True, text=True, check=True)
    data = json.loads(out.stdout)
    seeded = set(labelled.seeded_keys())
    runtime = set(getattr(labelled, 'CREATED_AT_RUN_TIME', set()))
    declared = {k.lower() for k in data['keys']}

    check = ('$d = require $argv[1]; foreach (json_decode(file_get_contents("php://stdin")) as $k) {'
             ' foreach ($d["families"] as [$re, $s]) { if (preg_match($re, strtolower($k))) continue 2; }'
             ' echo $k, "\n"; }')
    rest = sorted(k for k in seeded if k.lower() not in declared)
    res = subprocess.run([php, '-r', check, '--', str(ROOT / 'web/_core/data/settings-schema.php')],
                         input=json.dumps(rest), capture_output=True, text=True, check=True)
    problems = [f'{k} is seeded and has no type in settings-schema.php' for k in res.stdout.split()]
    known = {k.lower() for k in seeded | runtime}
    for k in data['keys'] + data['unused']:
        if k.lower() not in known:
            problems.append(f'{k} is named in settings-schema.php but is not a seeded setting')
    problems += locked_topic_keys(php)
    if len(seeded) < 500:
        problems.append(f'only {len(seeded)} seeded settings were read: the reader has stopped working')
    if problems:
        print('FAIL: settings without a type, or types without a setting')
        for p in problems:
            print('  - ' + p)
        return 1
    print(f'OK: all {len(seeded)} seeded settings have a type.')
    return 0


if __name__ == '__main__':
    sys.exit(main())
