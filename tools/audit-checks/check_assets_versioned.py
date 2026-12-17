#!/usr/bin/env python3
# Path: tools/audit-checks/check_assets_versioned.py
"""
Every stylesheet and script of the portal's own that a page asks for carries
the file's fingerprint in its address (#1249).

WHY. A browser keeps a stylesheet or script for as long as its address stays
the same. `Portal\\Core\\Asset::url()` adds `?v=<fingerprint of the contents>`,
so the address changes when the file does. An address written out bare works
perfectly in every test and goes wrong only after an upgrade, on somebody
else's device, as a new page drawn with the old stylesheet. Nobody would trace
that back to the line that caused it, so this check does.

WHAT IT READS. Every .php file under web/, through PHP's own tokeniser, so a
comment that mentions an address is not a finding. In what is left (page markup
and PHP strings) it looks for href="..." or src="..." whose value is a
/assets/....css or /assets/....js address written out literally.

WHAT IT CANNOT SEE. An address built from pieces, one written by JavaScript,
and one inside a .js or .css file. Asset.php itself is not read: it is where
the fingerprint is added, and tools/asset-version-selftest.php drives it.
Fonts and pictures are not covered on purpose.

Exit status: 0 clean, 1 findings, 2 could not run.
"""
import json
import os
import shutil
import subprocess
import sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
WEB = os.path.join(ROOT, 'web')

# The one file that writes these addresses and adds the fingerprint itself.
NOT_READ = {os.path.join('_core', 'Asset.php')}

PROBE = r'''
$found = [];
foreach (array_filter(explode("\n", stream_get_contents(STDIN))) as $file) {
    foreach (token_get_all((string) file_get_contents($file)) as $t) {
        if (!is_array($t) || !in_array($t[0], [T_INLINE_HTML, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
            continue;
        }
        if (preg_match_all('~(?:href|src)\s*=\s*\\\\?["\']([^"\'<>\s]*/assets/[^"\'<>\s?]+\.(?:css|js))\\\\?["\']~i', $t[1], $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $hit) {
                $found[] = [$file, $t[2] + substr_count(substr($t[1], 0, $hit[1]), "\n"), $hit[0]];
            }
        }
    }
}
echo json_encode($found);
'''


def main() -> int:
    php = shutil.which('php')
    if php is None:
        print('REFUSED: php is not on the PATH. This check reads PHP with PHP and has no second way.')
        return 2
    files = []
    for folder, dirs, names in os.walk(WEB):
        dirs[:] = [d for d in dirs if d not in ('_libraries', '_vendor', '_uploads', '_backups', '_auth_keys')]
        for name in names:
            path = os.path.join(folder, name)
            if name.endswith('.php') and os.path.relpath(path, WEB) not in NOT_READ:
                files.append(path)
    run = subprocess.run([php, '-r', PROBE], input='\n'.join(sorted(files)), capture_output=True, text=True)
    if run.returncode != 0:
        print('REFUSED: PHP could not read the pages: ' + (run.stderr or run.stdout)[:500])
        return 2
    found = json.loads(run.stdout)
    if not found:
        print(f'OK: no bare stylesheet or script address of the portal\'s own in {len(files)} PHP files.')
        return 0
    print('FAIL: these ask for a stylesheet or script without its fingerprint.')
    print('Write the address as <?php echo htmlspecialchars(\\Portal\\Core\\Asset::url(\'/assets/...\'), ENT_QUOTES, \'UTF-8\'); ?>')
    for path, line, address in found:
        print(f'  {os.path.relpath(path, ROOT)}:{line}  {address}')
    return 1


if __name__ == '__main__':
    sys.exit(main())
