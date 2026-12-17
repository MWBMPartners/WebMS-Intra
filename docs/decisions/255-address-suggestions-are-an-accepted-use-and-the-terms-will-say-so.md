# D-255 · Address suggestions while typing are an accepted use, and the terms will say so

**Date:** 2026-12-17  
**Status:** in force  
**Superseded in part by:** [D-256](256-address-suggestions-are-on-by-default.md) (the switch ships on, not off)

**Question:** address boxes can suggest matching addresses while somebody types, which sends the half-typed address to an outside company (Photon, OpenStreetMap data). Is that acceptable?

**Answer:** the owner said yes. People expect it, it is used all over the web, and it stops wrong or near-duplicate addresses being saved from typing slips. The owner will add it to the terms (what is sent, how, and why); most of the people typing addresses are staff and volunteers. The switch `geo.addressSuggest` stays, shipping off, and a global administrator ticks it on the Geocoding page. Nothing typed is stored or logged by the portal. The first address line of every form that uses the shared location form offers the suggestions.

**Rules out:** storing or logging what was typed; sending it anywhere else than the one named company; turning it on by itself without the switch (a change to the default is the owner's to ask for).

**Where:** `Geocoder::suggest()`, `web/_apps/geo/suggest.php`, `OutsideServices::NAMED['addressSuggest']`, `web/_core/partials/location-lookup-assets.php`.

**Supersedes:** nothing.
