#!/usr/bin/env python3
"""
Every logo a page draws goes through ONE resolver.

Custom logos (three shapes, four looks, SVG and animated PNG) are chosen by
`Site::logoFor()` / `Site::logoImagesFor()` / `Site::headerLogoOfSite()`. A page
that read `tblSites.logoPath`, `logoDarkPath` or `tblSiteLogos` itself, or built
a logo address with `OrganisationLogo::addressFor()`, would skip the fallback
chain (dark -> normal, colour-blind -> normal), the animation handling and the
reduced-motion swap, and would show a different logo from the rest of the
portal.

The files that may name those things are listed below, each with its reason.
Anything else under web/ that does is reported. Presence only: this checks
WHERE the logo tables are read, not that the resolver is right (the logo
self-test does that).

Exit code: 0 clean, 1 a file reads logo data it should not.
"""
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2] / "web"
TOKENS = re.compile(r"logoPath|logoDarkPath|tblSiteLogos|OrganisationLogo::address(?:For|ForName)\b")
ALLOWED = {
    "_core/Site.php": "the resolver itself",
    "_core/OrganisationLogo.php": "stores and addresses logo files",
    "_core/personal-data-catalogue.php": "the table's erasure decision",
    "_core/brand-defaults.php": "names the column in a comment about brand presets",
    "_apps/brand/logo.php": "serves the files: must know which names are real",
    "_apps/admin/sites/save.php": "the older single-logo upload, kept for organisations that still use it",
    "_apps/admin/sites/logos.php": "the logo grid: previews every cell",
    "_apps/admin/sites/logos-save.php": "saves the logo grid",
}


def main() -> int:
    bad = []
    for path in sorted(ROOT.rglob("*.php")):
        rel = path.relative_to(ROOT).as_posix()
        if rel.startswith("_sql/") or rel in ALLOWED:
            continue
        text = path.read_text(encoding="utf-8", errors="replace")
        for n, line in enumerate(text.splitlines(), 1):
            if TOKENS.search(line):
                bad.append(f"{rel}:{n}: {line.strip()[:100]}")
    stale = [f for f in ALLOWED if not (ROOT / f).exists()]
    for f in stale:
        bad.append(f"{f}: listed as allowed but the file is gone: remove it from ALLOWED")
    if bad:
        print("A page reads logo data directly instead of asking Site::logoFor() / logoImagesFor():")
        print("\n".join("  " + b for b in bad))
        return 1
    print("OK: only the listed files read logo data (%d allowed)." % len(ALLOWED))
    return 0


if __name__ == "__main__":
    sys.exit(main())
