<?php
// Path: _apps/assets/api/_coerce.php
/**
 * -----------------------------------------------------------------------------
 * Asset Tracker API — Shared Field Coercion 🧮 (#406, Phase 2 Pass 4)
 * -----------------------------------------------------------------------------
 * NOT an API action — the leading underscore keeps this filename outside
 * ApiRouter::dispatch()'s `^[a-z0-9\-]+$` action-name pattern (mirrors
 * `_apps/giving/reconcile/_automatch.php`'s "helper, not a route"
 * convention), so it can only ever be reached via `require_once` from
 * `create.php` / `update.php` in this same directory — never directly by a
 * request.
 *
 * Mirrors `_apps/assets/save.php`'s `$_POST` → `AssetRegister` coercion
 * (same ENUM allow-lists, same site-scoped FK existence checks, same
 * `licenseKey` "blank means leave unchanged" convention) with TWO
 * deliberate differences from that file, both because this is a JSON API
 * consumed by machines rather than an HTML `<form>` submitted by a
 * browser:
 *
 *   1. Money fields (`purchaseCostPence`/`salvageValuePence`/
 *      `insuredValuePence`) are accepted as PENCE INTEGERS directly, not
 *      pounds-decimal strings — save.php's pounds→pence parsing exists
 *      solely to handle an HTML `<input type="number" step="0.01">`
 *      string; a JSON API talking to another system should use the same
 *      minor-units convention the database and house money rule (#266)
 *      already use, with no lossy string round-trip in between.
 *
 *   2. An invalid ENUM value (assetKind/conditionState/status/currency/
 *      depreciationMethod/labelSymbology) is a HARD 400 error, not a
 *      silent fallback to the default — save.php can silently coalesce
 *      because the value only ever came from ITS OWN `<select>`, so an
 *      invalid value can only mean a stale/tampered form; here it far more
 *      likely means the calling integration has a bug, and silently
 *      accepting the request while quietly substituting a different value
 *      than what was sent would hide that bug rather than surface it.
 *
 * PATCH-style partial updates: `AssetRegister::updateAsset()` was built for
 * save.php's "the form always posts every field" model — any key ABSENT
 * from its `$data` array is treated as NULL/0/false, not "leave
 * unchanged". `create.php` passing `$existing = null` sets that behaviour:
 * safe, because create.php builds a brand-new row from scratch. Only pass
 * a non-null `$existing` (the current `AssetRegister::get()` row) for an
 * UPDATE — every field this function returns is then either freshly
 * coerced from `$body` (when the caller's JSON key was present, even if
 * `null`) or copied straight through from `$existing` (when the key was
 * absent), so an update.php caller who only sends `{"status":"in-repair"}`
 * can never accidentally wipe every other column. ONE EXCEPTION, on
 * purpose: `currency`. When the body leaves it out, it is NULL on an update
 * too, never `$existing`'s value: `$existing` was read BEFORE the asset's
 * lock, and AssetRegister::updateAsset() treats any currency it is handed
 * as a POSTED one, so copying it through would write a stale currency back
 * over a change made in between (#966 round 7, tested by Z1 of
 * tools/currency-selftest.php). NULL lets Currency::onEdit() keep the
 * currency the lock read. Do not "tidy" it back to `$was('currency')`.
 * (Every OTHER absent field is still copied from `$existing`, read before
 * the lock, and can overwrite a change made in between: #1001.)
 *
 * @package   Portal\API\Assets
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.4.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/406
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

/**
 * Build the `AssetRegister::createAsset()`/`updateAsset()` field array from
 * a decoded JSON request body, terminating with `ApiResponse::error()`
 * (400) on any hard validation failure — required-field/ENUM/URL-scheme
 * errors only; an unresolvable category/location FK reference
 * silently falls back to NULL, exactly like save.php (a stale id isn't a
 * malformed request, just a reference that no longer exists). A parentAssetID
 * that may not be used is refused (400, #1059).
 *
 * @param array<string, mixed>      $body     Decoded JSON body (ApiAuth::body()/requireWrite()).
 * @param array<string, mixed>|null $existing The current `AssetRegister::get()` row for an
 *                                             UPDATE, or null for a CREATE — see file header.
 *
 * @return array<string, mixed> Ready to hand straight to createAsset()/updateAsset().
 */
function assets_api_build_data(array $body, ?array $existing): array
{
    $db     = \Portal\Core\App::db();
    $siteId = \Portal\Core\Site::id();
    // 🔁 0 for create (nothing to self-reference against yet); the row's
    // own id for update (so parentAssetID can't point at itself).
    $selfAssetId = $existing !== null ? (int) ($existing['assetID'] ?? 0) : 0;

    $has = static fn (string $key): bool => array_key_exists($key, $body);
    // 📤 Raw existing column value (string|int|null, as mysqli returned it),
    // or null when there's no existing row (create) — callers below cast
    // to the right PHP type themselves.
    $was = static fn (string $key): mixed => $existing !== null ? ($existing[$key] ?? null) : null;

    // -------------------------------------------------------------------
    // 🧵 String field — present in body: trim + cap length ('' → NULL,
    // matching save.php's own `$str()`); absent: carry the existing value
    // through unchanged (update) or NULL (create).
    // -------------------------------------------------------------------
    $str = static function (string $key, int $maxLen) use ($body, $has, $was): ?string {
        if ($has($key) === false) {
            $v = $was($key);
            return $v !== null ? mb_substr((string) $v, 0, $maxLen) : null;
        }
        $v = trim((string) ($body[$key] ?? ''));
        return $v === '' ? null : mb_substr($v, 0, $maxLen);
    };

    // -------------------------------------------------------------------
    // 🔢 Plain nullable integer (licenseSeats/usefulLifeMonths/…) — same
    // present/absent contract as $str() above.
    // -------------------------------------------------------------------
    $intOrNull = static function (string $key) use ($body, $has, $was): ?int {
        if ($has($key) === false) {
            $v = $was($key);
            return $v !== null ? (int) $v : null;
        }
        $v = $body[$key];
        if ($v === null || $v === '') {
            return null;
        }
        return (int) $v;
    };

    // -------------------------------------------------------------------
    // 💷 Pence integer (purchaseCostPence/salvageValuePence/
    // insuredValuePence) — see file header point 1. Rejects a negative or
    // non-numeric value with a 400 rather than silently clamping/dropping
    // it (money is exactly the kind of field a caller needs a clear error
    // on, not a silent substitution).
    // -------------------------------------------------------------------
    $penceOrNull = static function (string $key) use ($body, $has, $was): ?int {
        if ($has($key) === false) {
            $v = $was($key);
            return $v !== null ? (int) $v : null;
        }
        $v = $body[$key];
        if ($v === null || $v === '') {
            return null;
        }
        // 💷 Checked by Currency::parseHundredths() (#1004): a JSON whole
        //    number or a string of figures, 0 up to what the INT column holds.
        //    `is_numeric()` + `(int)` used to cut 899.5 to 899 without a word
        //    and wrap a figure past PHP's integer range into a small or
        //    negative one.
        $hundredths = \Portal\Core\Currency::parseHundredths($v);
        if (is_string($hundredths) === true) {
            \Portal\Core\ApiResponse::error($key . ' ' . $hundredths, 400);
        }
        return $hundredths;
    };

    // -------------------------------------------------------------------
    // 📅 Date (Y-m-d) — present: must parse as a real Y-m-d date or the
    // request 400s (an unparseable date is a caller bug, not a stale
    // reference); absent: carry through / NULL, same contract as above.
    // -------------------------------------------------------------------
    $dateOrNull = static function (string $key) use ($body, $has, $was): ?string {
        if ($has($key) === false) {
            $v = $was($key);
            if ($v === null) {
                return null;
            }
            // 🪞 mysqli DATE columns come back as 'Y-m-d' already.
            return mb_substr((string) $v, 0, 10);
        }
        $v = trim((string) ($body[$key] ?? ''));
        if ($v === '') {
            return null;
        }
        $d = \DateTime::createFromFormat('Y-m-d', $v);
        if ($d === false || $d->format('Y-m-d') !== $v) {
            \Portal\Core\ApiResponse::error("$key must be a valid date in Y-m-d format", 400);
        }
        return $v;
    };

    // -------------------------------------------------------------------
    // 📋 ENUM with a default — present: must be one of $allowed or 400
    // (file header point 2); absent: existing value (update) or
    // $default (create — simply omitted, letting createAsset()'s own
    // `?? $default` fallback apply).
    // -------------------------------------------------------------------
    $enumOrExisting = static function (string $key, array $allowed, string $default) use ($body, $has, $was, $existing): ?string {
        if ($has($key) === false) {
            return $existing !== null ? (string) $was($key) : null; // null ⇒ caller omits the array key entirely
        }
        $v = (string) $body[$key];
        if (in_array($v, $allowed, true) === false) {
            \Portal\Core\ApiResponse::error("$key must be one of: " . implode(', ', $allowed), 400);
        }
        return $v;
    };

    // -------------------------------------------------------------------
    // ✅ Boolean → 0/1 — present: real JSON boolean semantics (unlike
    // save.php's "checkbox present in $_POST at all" HTML convention);
    // absent: existing 0/1 (update) or null (create — createAsset()'s own
    // default applies: 0 for isConfidential, 1 for publicPageEnabled).
    // -------------------------------------------------------------------
    $boolOrExisting = static function (string $key) use ($body, $has, $was, $existing): ?int {
        if ($has($key) === false) {
            return $existing !== null ? (int) $was($key) : null;
        }
        return (bool) $body[$key] === true ? 1 : 0;
    };

    // -------------------------------------------------------------------
    // 🔗 Site-scoped FK existence check — mirrors save.php exactly: an
    // id that doesn't resolve on THIS site silently becomes NULL rather
    // than failing the whole request (a stale dropdown/reference, not a
    // malformed one).
    // -------------------------------------------------------------------
    $fkOrNull = static function (?int $candidate, string $table, string $pk, bool $excludeDeleted) use ($db, $siteId): ?int {
        if ($candidate === null || $candidate <= 0) {
            return null;
        }
        $sql = 'SELECT 1 FROM `' . $table . '` WHERE `' . $pk . '` = ? AND siteID = ?'
             . ($excludeDeleted === true ? ' AND isDeleted = 0' : '') . ' LIMIT 1';
        $chk = $db->prepare($sql);
        if ($chk === false) {
            return null;
        }
        $chk->bind_param('ii', $candidate, $siteId);
        $chk->execute();
        $found = $chk->get_result()->fetch_assoc() !== null;
        $chk->close();
        return $found === true ? $candidate : null;
    };

    // -------------------------------------------------------------------
    // 📋 name — required on CREATE; on UPDATE, present-but-blank still
    // 400s (never silently keep the old name for an explicit-but-empty
    // submission), absent keeps the existing name untouched.
    // -------------------------------------------------------------------
    if ($has('name') === true) {
        $name = trim((string) $body['name']);
        if ($name === '' || mb_strlen($name) > 255) {
            \Portal\Core\ApiResponse::error('name is required and must be ≤255 characters', 400);
        }
    } elseif ($existing !== null) {
        $name = (string) $was('name');
    } else {
        \Portal\Core\ApiResponse::error('name is required and must be ≤255 characters', 400);
    }

    // -------------------------------------------------------------------
    // 🔗 categoryID / locationID / parentAssetID
    // -------------------------------------------------------------------
    $categoryId = null;
    if ($has('categoryID') === true) {
        $categoryCandidate = $body['categoryID'] !== null ? (int) $body['categoryID'] : null;
        $categoryId        = $fkOrNull($categoryCandidate, 'tblAssetCategories', 'categoryID', false);
    } elseif ($existing !== null) {
        $existingCategoryId = $was('categoryID');
        $categoryId          = $existingCategoryId !== null ? (int) $existingCategoryId : null;
    }

    $locationId = null;
    if ($has('locationID') === true) {
        $locationCandidate = $body['locationID'] !== null ? (int) $body['locationID'] : null;
        $locationId        = $fkOrNull($locationCandidate, 'tblAssetLocations', 'locationID', false);
    } elseif ($existing !== null) {
        $existingLocationId = $was('locationID');
        $locationId          = $existingLocationId !== null ? (int) $existingLocationId : null;
    }

    // 🧰 parentAssetID (#1059) is NOT dropped quietly like the two ids above:
    //    itself, an unknown asset, a component, or a kit of its own are refused
    //    with words (400) by AssetRegister's one-level rule, and the write asks
    //    again under both rows' locks. null, "" and 0 mean "no parent"; the
    //    parent the asset already has is never refused.
    $parentAssetId = null;
    if ($has('parentAssetID') === true) {
        $raw = $body['parentAssetID'];
        if ($raw !== null && $raw !== '' && $raw !== 0 && $raw !== '0') {
            if ((is_int($raw) === false && (is_string($raw) === false || preg_match('/^[0-9]+$/', $raw) !== 1)) || (int) $raw <= 0) {
                \Portal\Core\ApiResponse::error('parentAssetID must be the number of an asset, or null', 400);
            }
            $parentAssetId = (int) $raw;
            $parentRefusal = \Portal\Core\AssetRegister::whyCannotSetParent($selfAssetId > 0 ? $selfAssetId : null, $parentAssetId);
            if ($parentRefusal !== '') {
                \Portal\Core\ApiResponse::error($parentRefusal, 400);
            }
        }
    } elseif ($existing !== null) {
        $existingParentAssetId = $was('parentAssetID');
        $parentAssetId          = $existingParentAssetId !== null ? (int) $existingParentAssetId : null;
    }

    // -------------------------------------------------------------------
    // 💷 currency — a currency the portal can store in hundredths, or a
    // 400 (#966 round 3, D-139: it used to be replaced quietly with the
    // organisation's, and before that with GBP). A change is refused with
    // a 409 once repairs or valuations are recorded in the old currency.
    // -------------------------------------------------------------------
    if ($has('currency') === true) {
        $currency = strtoupper(trim((string) $body['currency']));
        if (\Portal\Core\Currency::isChoosable($currency) === false) {
            \Portal\Core\ApiResponse::error('currency must be an ISO 4217 code the portal can use (counted in hundredths)', 400);
        }
        if ($existing !== null) {
            $currencyRefusal = \Portal\Core\AssetRegister::whyCurrencyCannotChange((int) $existing['assetID'], $currency);
            if ($currencyRefusal !== '') {
                \Portal\Core\ApiResponse::error($currencyRefusal, 409);
            }
        }
    } else {
        // Not posted: NULL on an update too (#966 round 7). Writing back the
        // value read BEFORE the asset's lock counted as a POSTED currency in
        // updateAsset(), so a change made in between was undone; with null,
        // Currency::onEdit() keeps the currency the lock read. On create,
        // null ⇒ createAsset() uses the organisation's currency.
        $currency = null;
    }

    // -------------------------------------------------------------------
    // 🌐 accessUrl — http(s) only, mirrors save.php's rule exactly (a
    // malformed scheme DOES 400 here too, same as save.php's $fail()).
    // -------------------------------------------------------------------
    $accessUrl = $str('accessUrl', 500);
    if ($accessUrl !== null && $has('accessUrl') === true) {
        $scheme = parse_url($accessUrl, PHP_URL_SCHEME);
        if (in_array(strtolower((string) $scheme), ['http', 'https'], true) === false) {
            \Portal\Core\ApiResponse::error('accessUrl must start with http:// or https://', 400);
        }
    }

    // -------------------------------------------------------------------
    // 📦 Assemble — see AssetRegister::createAsset()/updateAsset()
    // docblocks for the full key list. Keys resolved to `null` above from
    // an ABSENT-on-create body key are safe to include as `null` (that's
    // exactly what an omitted key means to createAsset()'s own `?? default`
    // fallback), EXCEPT isConfidential/publicPageEnabled/labelSymbology/
    // assetKind/conditionState/status/currency/depreciationMethod which
    // must be OMITTED (not passed as null) on create so createAsset()'s
    // own default applies rather than a literal NULL landing in a
    // NOT-NULL column — enumOrExisting()/boolOrExisting() already return
    // PHP null for exactly that case, so array_filter() below strips them
    // (create only). On update every key is populated from the body or
    // `$existing` EXCEPT `currency`, which is NULL when the body leaves it out
    // (see the file header: a stale currency must not be written back).
    // -------------------------------------------------------------------
    $data = [
        'assetKind'          => $enumOrExisting('assetKind', \Portal\Core\AssetRegister::ASSET_KINDS, 'physical'),
        'name'               => $name,
        'description'        => $str('description', 65535),
        'categoryID'         => $categoryId,
        'locationID'         => $locationId,
        'manufacturer'       => $str('manufacturer', 150),
        'model'              => $str('model', 150),
        'serialNumber'       => $str('serialNumber', 150),
        'assetTagCode'       => $str('assetTagCode', 50),
        'features'           => $str('features', 65535),
        'conditionState'     => $enumOrExisting('conditionState', \Portal\Core\AssetRegister::CONDITION_STATES, 'good'),
        'status'             => $enumOrExisting('status', \Portal\Core\AssetRegister::ASSET_STATUSES, 'in-service'),
        'purchaseDate'       => $dateOrNull('purchaseDate'),
        'purchaseStore'      => $str('purchaseStore', 255),
        'purchaseCostPence'  => $penceOrNull('purchaseCostPence'),
        'currency'           => $currency,
        'warrantyExpiry'     => $dateOrNull('warrantyExpiry'),
        'warrantyDetails'    => $str('warrantyDetails', 500),
        // 🔐 licenseKey — ALWAYS present in $data (never conditional on
        // $has()), same as save.php: an absent/blank value means "leave
        // unchanged" on update / "no licence key" on create — see
        // AssetRegister::updateAsset()'s own docblock.
        'licenseKey'         => (string) ($body['licenseKey'] ?? ''),
        'licenseSeats'       => $intOrNull('licenseSeats'),
        'renewalDate'        => $dateOrNull('renewalDate'),
        'accessUrl'          => $accessUrl,
        'depreciationMethod' => $enumOrExisting('depreciationMethod', \Portal\Core\AssetRegister::DEPRECIATION_METHODS, 'none'),
        'usefulLifeMonths'   => $intOrNull('usefulLifeMonths'),
        'salvageValuePence'  => $penceOrNull('salvageValuePence'),
        'insurerName'           => $str('insurerName', 150),
        'insurancePolicyNumber' => $str('insurancePolicyNumber', 100),
        'insuredValuePence'     => $penceOrNull('insuredValuePence'),
        'insuranceRenewalDate'  => $dateOrNull('insuranceRenewalDate'),
        'isConfidential'     => $boolOrExisting('isConfidential'),
        'publicPageEnabled'  => $boolOrExisting('publicPageEnabled'),
        'labelSymbology'     => $enumOrExisting('labelSymbology', \Portal\Core\AssetRegister::LABEL_SYMBOLOGIES, 'qr'),
        'parentAssetID'      => $parentAssetId,
    ];

    // 🧹 On CREATE only, strip keys that resolved to PHP null purely
    // because the body omitted them (see the comment above) — letting
    // createAsset()'s own `?? default` fill them in rather than writing a
    // literal NULL into a NOT-NULL ENUM column. On UPDATE this loop does not
    // run: every key here is populated (the existing value at worst) EXCEPT
    // `currency`, which stays NULL when the body leaves it out — and that is
    // right, because AssetRegister::updateAsset() reads a NULL currency as
    // "not posted" and keeps the one its lock read (see the file header).
    if ($existing === null) {
        foreach (['assetKind', 'conditionState', 'status', 'currency', 'depreciationMethod', 'labelSymbology', 'isConfidential', 'publicPageEnabled'] as $defaultedKey) {
            if ($data[$defaultedKey] === null) {
                unset($data[$defaultedKey]);
            }
        }
    }

    return $data;
}
