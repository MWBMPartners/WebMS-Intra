# D-282 · A notice picture's private original is deleted when its uploader is erased

**Date:** 2026-12-21  
**Status:** in force

**Question:** the private original of an uploaded notice picture still holds hidden details such as where the photo was taken. What happens to it when the person who uploaded it is erased (#1257, D-279)?

**Answer:** it is deleted with the person's erasure; the cleaned poster on the board stays. The erasure must find originals through the upload record and the privacy wording must say they exist.

**Rules out:** keeping an uploader's original after their erasure; deleting every original on a timer.

**Where:** `web/_core/ImageClean.php`, `web/_core/GdprEraser.php`, `web/_core/personal-data-catalogue.php`; issue #1257.
