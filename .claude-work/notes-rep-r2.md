# Package R-2 (Chart.js 4.6.3) notes
- Vendored web/public_html/assets/vendor/chartjs/{chart-4.6.3.umd.min.js, chartjs-LICENSE.txt, chartjs-README.txt}. npm tarball integrity sha512 checked equal to the registry's; script SHA-256 equals the plan's.
- Asset::chartJs() is local-only with a sha384 fingerprint (constant stored without the prefix; cdn-sri-selftest check 1b compares it with the file).
- jsdelivr count in Asset.php 8 -> 7 (check_outside_hosts_named). Privacy words: "maps and charts" -> "maps" (Leaflet still uses jsdelivr).
- check-package.py allows .txt at the two exact Chart.js files. New tools/chartjs-browser-selftest.mjs (7 checks, real Chrome), wired in run-all-selftests.sh and pr-security.yml.
- pr-security.yml also holds another agent's uncommitted hunk; only the chartjs hunk was staged.
