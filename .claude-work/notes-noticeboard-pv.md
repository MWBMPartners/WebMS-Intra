# Noticeboard P0b + PV (#1257)
Ran: php -l on changed PHP; every audit check (only 2 fail, both in auth files another builder is editing: check_inline_scripts_have_nonce, check_json_spenders_return_token); noticeboard-video (94), noticeboard-save (72), outside-services (906), board browser test (86, with plants red: N full motion, P4/P6); hook check self-test 13.
Could not run: public-door-selftest (Dom\HTMLDocument), a real player/outside network, Safari/Firefox.
Decisions: no autoplay; no sandbox on frame; foyer shows picture only; public door/notice page show picture + "Watch the video" link, no frame (page.html CSP stays narrow); reduced-motion close flash is not caught by the browser test (old gap was ~10 ms).
Left: edit form still says "Canva design embedded" for a video link (template text).
