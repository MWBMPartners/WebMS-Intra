# Noticeboard B7 (D-284): a manager may open a video's filming place on a map

Not edited by this package (owner-held files): put these lines in by hand.

## RELEASE-NOTES.md, under "## Unreleased"
- A board manager looking at a suggested video that holds a filming place now sees a "View this place on a map" link beside the figures. Nothing is loaded from the map company (OpenStreetMap) when the page is drawn; it hears from the manager's browser only if they click, and then only the latitude and longitude. The link is left out where maps are not allowed for that manager (installation, organisation or their own choice). The privacy pages name this use.

## DEV_NOTES.md (technical)
- `OutsideServices::allowsVideoPlaceLink()` is the ONE decision (the viewer's `memberMap` tiers, same as a place marked "not anybody's home"; unreadable = no); `OutsideServices::videoPlacePageUrl(lat, lon)` the ONE builder of the address (finite, in range, five decimals). `NAMED['videoPlaceLink']` names www.openstreetmap.org, so it left `NOT_ABOUT_ANYBODY` in `check_outside_hosts_named.py` (a host is in one kind of list) and its PER_FILE count for OutsideServices.php is 2 (the entry and the builder). Tests: section M of `tools/noticeboard-b6-selftest.php`, PA33-PA36 and V entries of `tools/outside-services-selftest.php`.
- Not run here: `tools/erasure-pages-selftest.php` needs PHP 8.4's `Dom\HTMLDocument`; this machine has PHP 8.3.6.
