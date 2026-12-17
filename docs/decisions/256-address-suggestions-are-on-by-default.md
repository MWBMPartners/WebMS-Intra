# D-256 · Address suggestions while typing are on by default

**Date:** 2026-12-17  
**Status:** in force

**Question:** should the address suggestions (D-255) ship switched on or off?

**Answer:** the owner chose ON. People expect them, and the terms will say what is sent and why. A global administrator can still untick "Suggest addresses while people type" on Admin, Integrations, Geocoding to switch them off for the whole installation. A missing setting counts as on.

**Rules out:** shipping it off; storing or logging what was typed (unchanged from D-255).

**Where:** `Geocoder::suggestEnabled()`, migration 450 and `full_schema.sql` (seeded `true`), the Geocoding page, `OutsideServices::NAMED['addressSuggest']`.

**Supersedes in part:** D-255 (only its "ships off" part).
