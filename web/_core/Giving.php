<?php
// Path: _core/Giving.php
/**
 * -----------------------------------------------------------------------------
 * Giving / contributions helpers 💷
 * -----------------------------------------------------------------------------
 * Money formatting (minor-units → display), treasurer access check, HMRC
 * Gift Aid CSV emitter, year-end PDF statement renderer.
 *
 * Amounts are stored in PENCE (minor units) to avoid float drift — every
 * read/write goes through these helpers.
 *
 * @package   Portal\Core
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/266
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

class Giving
{
    // 🚪 `ROLE_KEY = 'treasurer'` USED TO LIVE HERE AND IS GONE (#739).
    //    `canManage()` was its only reader, and that gate is now the
    //    `giving.records` capability, whose entry in
    //    `Portal\Core\Capabilities` records `treasurer` as the role it ships
    //    with. Keeping the constant as well would be a second place to read
    //    the shipped role from, and the two could then disagree about who
    //    opens the donor records. Do not reinstate it: an organisation that
    //    has re-pointed the capability would still be refused by anything
    //    that asked for this key.

    // -------------------------------------------------------------------------
    // 💷 THE LARGEST GIFT THE ONLINE GIVING FORM TAKES (#992; the owner,
    //    12 November 2026 — D-172).
    //
    //    It used to be `GIVING_MAX_AMOUNT_PENCE`, 10,000.00 written into
    //    `payments/checkout.php` — the same figure in every currency, which
    //    is a very different ceiling in, say, Thai baht (10,000 baht is a few
    //    hundred pounds) than in pounds. It
    //    is a LIMIT now under the three-tier rule (#668): the hard maximum
    //    below, then the installation's figure, then the organisation's, each
    //    unable to loosen the one above. Set on Admin, Settings, Member
    //    limits; read only through `onlineGiftCeiling()`.
    //
    //    IN HUNDREDTHS OF THE ORGANISATION'S OWN CURRENCY, AND NOT CONVERTED.
    //    The installation's figure is a number of units the same way: it is
    //    "the most any organisation here may set", in whatever currency each
    //    organisation uses. The portal holds no exchange rates (#993), so it
    //    cannot compare amounts across currencies — and an installation
    //    hosting an organisation that gives in baht can now raise its figure
    //    for that, which the fixed number never allowed. (Not the yen, nor any
    //    currency not counted in hundredths: `Currency::whyNotChoosable()`
    //    refuses those for every amount, this one included, and online
    //    payments are taken only in `Currency::PAYMENT_CURRENCIES`.)
    //
    //    WHAT IT COVERS: a gift through the SELF-SERVICE online form only, as
    //    the old constant did. A pledge is paid at its own recorded amount,
    //    and a gift an office records by hand (`giving/entry-save`) is not a
    //    payment a stranger can mistype. 0 is NOT "no ceiling": D-172 rules
    //    out removing it, so the saves refuse 0.
    // -------------------------------------------------------------------------
    public const ONLINE_GIFT_MAX_KEY      = 'giving.online.maxGift';
    /** 10,000.00 — what the fixed ceiling was, so nothing changes until somebody chooses. */
    public const ONLINE_GIFT_MAX_DEFAULT  = 1000000;
    /** What the payment's amount column can hold. */
    public const ONLINE_GIFT_MAX_HARD_MAX = Currency::INT_COLUMN_MAX;

    /**
     * 💷 The largest online gift, in hundredths of the organisation's own
     * currency, for the organisation being served.
     */
    public static function onlineGiftCeiling(): int
    {
        return SettingLimit::effective(self::ONLINE_GIFT_MAX_KEY, self::ONLINE_GIFT_MAX_DEFAULT, self::ONLINE_GIFT_MAX_HARD_MAX);
    }

    /**
     * 💬 What the giver reads when a gift is above the ceiling: the ceiling
     * itself, in their own currency, and where a larger gift can go. It used
     * to say only "For large gifts please contact the office", which left a
     * giver guessing what "large" was.
     */
    public static function onlineGiftTooLargeWords(int $ceiling, string $currency): string
    {
        return 'The most that can be given online here in one gift is ' . Currency::format($ceiling, $currency)
            . '. For a larger gift, please contact the office. Nothing was charged.';
    }

    /**
     * ⏳ What a statement row's `errorMsg` holds while its e-mail is WAITING
     * in the mail queue (#592): kept, not yet sent. The row's `emailedAt`
     * stays stamped meanwhile, because that stamp is what stops a second
     * run e-mailing the same statement again; this word is what stops the
     * pages calling it "emailed". statementMailSettled() replaces it when
     * the e-mail goes or fails.
     */
    public const MAIL_WAITING = 'waiting in the mail queue';

    /**
     * 🧾 WHICH STATEMENT ROWS THE SCHEDULED JOB SENDS: the WHERE clause of
     * `cron/giving-statements`, and the ONE copy of it (#820). The job's
     * query and Check this portal's count of waiting work
     * (`PortalCheck::JOB_WORK_WAITING`) are both built from this, so the page
     * counts exactly the rows the job takes.
     *
     * WHAT WAS WRONG. The job and the page each held their own copy, and a
     * self-test compared the two as TEXT, so a change to how the job builds
     * its query (a JOIN before the WHERE, an extra condition after it) could
     * change what it sends with that test still green. And the job's copy
     * left out one condition the page carried — that the organisation is
     * active — so rows for a switched-off organisation were selected, then
     * skipped a step later (Site::forceContext() refuses them), on every run
     * for ever, each using up one of the run's LIMIT places ahead of real
     * work, because the rows are taken oldest first.
     *
     * A row that FAILED to send (`errorMsg` set) is deliberately not taken:
     * the bulk-statements design (gap #4, security item 9) says "failures never
     * auto-retry (manual retry only) so a misconfiguration can't loop-spam
     * donors". A treasurer's Retry on the statements page clears the error,
     * and the job then takes the row again.
     */
    public const STATEMENTS_THE_JOB_SENDS = '`queuedAt` IS NOT NULL AND `emailedAt` IS NULL AND `errorMsg` IS NULL '
        . 'AND `siteID` IN (SELECT `siteID` FROM `tblSites` WHERE `isActive` = 1)';

    /**
     * Whether the current user is allowed to see / record all entries.
     * Members without this can only see their own.
     *
     * 🚪 #739: was `App::hasRole(self::ROLE_KEY)`, i.e. the `treasurer` role
     *    written into this file. It is now the `giving.records` capability,
     *    which an organisation may point at roles of its own on the Roles
     *    page without anybody editing PHP. It SHIPS pointing at `treasurer`
     *    and falls open for a global administrator, so on an installation
     *    that has never opened that page this answers exactly what it
     *    answered before — the same two grounds, in the same order.
     *
     *    It is deliberately NOT the same capability as paying an approved
     *    expense claim (`expenses.treasury`), although both ship with the
     *    `treasurer` role: this door is donors' names, home addresses and
     *    every gift. Folding them together would hand the donor list to
     *    whoever a customer had made responsible for paying claims, without
     *    telling them.
     */
    public static function canManage(): bool
    {
        return App::isAdmin() === true || App::can(Capabilities::GIVING_RECORDS) === true;
    }

    // 💷 parseAmount() and parseDecimal() used to live here (#1004). Both
    //    stripped every character that was not a figure, a point or a minus and
    //    went through a float, so "1e5" became 15.00, "12,50" became 1,250.00,
    //    "12.999" was silently rounded, and an absurd figure wrapped into a
    //    small or negative one. They are gone: every typed amount is read by
    //    Currency::parseAmount(), the ONE converter, which refuses such text
    //    with the reason, and a DECIMAL column's text is written by
    //    Currency::hundredthsToDecimal().

    /**
     * 🧾 The statement's closing totals, one line per currency (D-139): "Total
     * given: £120.00 · of which Gift Aid eligible: £100.00". With gifts in two
     * currencies there are two lines, never one sum.
     *
     * 🎁 ONLY A POUNDS LINE names a Gift Aid figure (#999). Gift Aid is a UK
     * scheme claimed in pounds, and the claim file holds pounds only
     * (buildHmrcCsv(), D-139), so a line in any other currency says plainly
     * that Gift Aid does not apply to it. It used to say "of which Gift Aid
     * eligible: €100.00" for euro gifts by a donor with a declaration — a
     * figure the charity could never claim, which the statement then
     * disagreed with the claim file about.
     *
     * @param array<string,int> $totals
     * @param array<string,int> $giftAidTotals
     */
    private static function statementTotalsHtml(array $totals, array $giftAidTotals, string $emptyCurrency, callable $esc): string
    {
        if ($totals === []) {
            $totals = [$emptyCurrency => 0];
        }
        ksort($totals, SORT_STRING);
        $html = '';
        foreach ($totals as $code => $hundredths) {
            $html .= '<p class="total right">Total given: ' . $esc(Currency::format((int) $hundredths, (string) $code));
            if ((string) $code === self::GIFT_AID_CURRENCY) {
                $html .= ' &middot; of which Gift Aid eligible: ' . $esc(Currency::format((int) ($giftAidTotals[$code] ?? 0), (string) $code));
            } else {
                $html .= ' &middot; ' . $esc(self::GIFT_AID_NOT_THIS_CURRENCY);
            }
            $html .= '</p>';
        }

        return $html;
    }

    /** What a statement says beside a total in any currency but pounds (#999). */
    public const GIFT_AID_NOT_THIS_CURRENCY = 'Gift Aid applies only to gifts recorded in pounds sterling';

    /**
     * 🎁 "Is this gift one a Gift Aid claim can include?", as SQL over the
     * giving entry aliased `$e` — the ONE rule the statement and the
     * statements preview (and so the statement log's `giftAidPence`) ask, so
     * they cannot disagree (#999). Two conditions:
     *   - the gift is in POUNDS (GIFT_AID_CURRENCY): the claim file holds
     *     pounds only, so a gift in any other currency, or with none
     *     recorded, is never counted as eligible;
     *   - a declaration of the donor's covers the gift's date
     *     (declarationCoversSql()), asked with EXISTS (never a JOIN), so two
     *     overlapping declarations can never count one gift twice.
     * The claim file's own reader, hmrcRows(), keeps one row per gift by
     * choosing a single declaration (it needs that declaration's address),
     * and filters to pounds in buildHmrcCsv(); the two agree on which gifts.
     * The currency is a constant in code, never input, so it is written into
     * the SQL as text.
     */
    private static function giftAidEligibleSql(string $e): string
    {
        return '(' . $e . '.`currency` = \'' . self::GIFT_AID_CURRENCY . '\' AND EXISTS (SELECT 1 FROM `tblGiftAidDeclaration` `gd` '
            . 'WHERE `gd`.`siteID` = ' . $e . '.`siteID` AND `gd`.`donorID` = ' . $e . '.`donorID` '
            . 'AND ' . self::declarationCoversSql('gd', $e . '.`donatedAt`') . '))';
    }

    /**
     * 📜 "Does the declaration aliased `$d` cover a gift made on `$date`?", as
     * SQL: the ONE rule for the statement, the preview and the claim file.
     *
     * A declaration covers from `validFrom` (four years before it was made,
     * for one made on the Gift Aid page since December 2026: that is what its
     * own words say) to `validTo`. Which ones count depends on HOW it ended:
     *   - `active`: it has not ended;
     *   - `lapsed`, with an end date: the donor stopped it, or replaced it
     *     with one carrying a new address. Stopping ends cover from then on;
     *     it does not undo the cover of gifts made while it stood;
     *   - `withdrawn`: it was never valid. It covers nothing. This is also
     *     what every declaration withdrawn BEFORE that change says, and for
     *     those nobody can tell why it was withdrawn, so nothing is claimed.
     * A `lapsed` row with no end date says nothing about where its cover
     * stopped, so it covers nothing either.
     */
    private static function declarationCoversSql(string $d, string $date): string
    {
        $t = '`' . $d . '`.';

        return '(' . $t . "`status` = 'active' OR (" . $t . "`status` = 'lapsed' AND " . $t . '`validTo` IS NOT NULL)) '
            . 'AND ' . $t . '`validFrom` <= ' . $date
            . ' AND (' . $t . '`validTo` IS NULL OR ' . $t . '`validTo` >= ' . $date . ')';
    }

    /**
     * Format pence as a currency display string. Pass the entry's OWN
     * currency where it has one; left out (null), it is the open
     * organisation's currency (Currency::ofSite()). It used to default to
     * GBP, so an organisation anywhere had its gifts shown in pounds (#966).
     * The writing itself is Currency::format(), the one place it is done.
     */
    public static function formatAmount(int $pence, ?string $currency = null): string
    {
        return Currency::format($pence, $currency ?? Currency::ofSite());
    }

    /**
     * Build an HMRC Gift Aid Schedule-spreadsheet-compatible CSV for a
     * date range. Columns match the "Schedule spreadsheet" online claim
     * format: title, first name, last name, house name/number, postcode,
     * aggregated donations (Y/N), donation date, amount.
     *
     * Only includes entries from donors with an `active` declaration that
     * was valid on the donation date.
     *
     * A DONOR WHO HAS SINCE BEEN ERASED still appears, under their real name,
     * for as long as this organisation is keeping it (roll-out package A2b).
     * Their account is emptied and says "[Deleted User]", so the name is read
     * from `tblGivingKeptDonors` when there is an uncleared row there. Before
     * that, a gift given before the erasure and claimed after it would have
     * gone to the tax office under a made-up name. Once the retention job has
     * cleared the kept row the gift has no account number left, so it is not
     * in this file at all.
     *
     * THE MADE-UP NAME NEVER REACHES THE TAX OFFICE (#941 check round 3). The
     * name used to be `COALESCE(k.fullName, u.fullName)`: the kept name, or
     * else the account's. When a kept row joins, the account has been
     * emptied (the join asks), so "else the account's" meant "[Deleted
     * User]" whenever the kept name was empty - which it is by design for a
     * donor whose account was emptied before the giving step ran, and since
     * #941 round 3 also for a donor whose account name was blank (the
     * Microsoft and Google sign-ins write `fullName = ''` when the provider
     * sends no name), because a blank is stored as NULL. Measured on 8.0.36:
     * the claim file then read "[Deleted,User]". Now:
     *   - when a kept row joins, its name is used and NOTHING else, empty or
     *     not;
     *   - with no kept row, an account still reading "[Deleted User]" gives
     *     an empty name, never the made-up one. This keys on the made-up NAME
     *     ALONE, on purpose, and never on `isActive` (#941 check round 4): a
     *     global administrator COULD save an erased account with Active
     *     ticked (admin/users/save.php), which leaves it reading "[Deleted
     *     User]" while it is switched on - and that also stops the kept row
     *     joining above, because the join asks emptiedAccountSql(), which
     *     requires the account to be switched off. Since #977 no page can
     *     do that any more (AccountGuard refuses every change to an erased
     *     account), but an account re-saved BEFORE #977 is still in that
     *     state on an installation that did it, so this rule stays. A rule that let a switched-on
     *     account through would put "[Deleted User]" back in the file
     *     (measured: `WHEN u.isActive = 1 THEN u.fullName` did exactly that).
     *     The name is the one fact that says "made up";
     *   - otherwise the account's own name.
     * An empty name is the behaviour this file has always had for a nameless
     * donor: the row is written with an empty first and last name, which
     * HMRC's upload refuses, so somebody looks at it rather than a made-up
     * name being claimed for.
     *
     * @link https://www.gov.uk/claim-gift-aid-online
     */
    public static function buildHmrcCsv(int $siteId, string $fromDate, string $toDate): string
    {
        // 💷 Gift Aid is a UK scheme claimed in POUNDS (#966, D-139): only gifts
        //    recorded in GBP go into the claim file. A gift in another currency
        //    is left out, never converted and never written as if it were
        //    pounds; hmrcLeftOutCount() says how many, for the page to show.
        $rows = array_values(array_filter(self::hmrcRows($siteId, $fromDate, $toDate),
            static fn (array $r): bool => self::isGiftAidCurrency((string) $r['currency'])));

        return self::hmrcCsvFrom($rows);
    }

    /**
     * 💷 What tblGivingStatementLog.currency holds for a statement covering
     * SEVERAL currencies (its totals are then 0; the document lists one total
     * per currency). Not a currency code, so nothing can format money in it,
     * and not '' ("not recorded"), so Currency::unlabelledCount() never counts
     * such a row and labelling never stamps one currency on it (#966, D-139).
     */
    public const STATEMENT_SEVERAL_CURRENCIES = '*';

    /**
     * 🎁 Is Gift Aid offered to this organisation? It is a UK scheme, so the
     * page, the "(needed)" badge and the HMRC link are shown, and a NEW
     * declaration is accepted, only where the organisation's country is GB
     * (D-133: no country is assumed, so an unknown one is not GB). It decides
     * what is offered and nothing else: an existing declaration can still be
     * seen and stopped, and no stored gift or claim is changed by it.
     */
    public static function giftAidOffered(int $siteId): bool
    {
        return Countries::ofOrganisation($siteId) === 'GB';
    }

    /** 💷 The one currency Gift Aid is claimed in (a UK tax scheme, in pounds by law). */
    public const GIFT_AID_CURRENCY = 'GBP';

    /**
     * 💷 Is a gift's stored currency the one Gift Aid is claimed in? The SQL
     * rule (giftAidEligibleSql()) compares `currency = 'GBP'` under the
     * table's case-insensitive collation, which also ignores trailing spaces
     * in a CHAR column, so "gbp" or "GBP " counts there. The claim file's PHP
     * filter compared with `===` and would have left such a gift out of the
     * file while the statement called it eligible (round 2 of #999's check).
     * This agrees with the SQL for EVERY CODE A WRITER CAN STORE, and not for
     * every string: under utf8mb4_general_ci 'ĜBP' = 'GBP' is true (measured
     * on MySQL 8.0.36 and MariaDB 11.4 by #999's round-2 check) while this
     * answers no. No writer can store that: Currency::fromPosted() gives three
     * ASCII capitals or '', Currency::onEdit() upper-cases what was posted (or
     * keeps what is already stored), and a CHAR(3)
     * column under strict mode refuses a value with a leading space. A row
     * written by hand outside the portal could still make the two differ.
     */
    private static function isGiftAidCurrency(string $code): bool
    {
        return strtoupper(trim($code)) === self::GIFT_AID_CURRENCY;
    }

    /**
     * 💷 How many gifts a claim file for this range would hold but for their
     * currency: gifts by a donor with a Gift Aid declaration, in another
     * currency than pounds (or none recorded). Shown beside the file's link,
     * so leaving them out is never silent (#966, D-139).
     */
    public static function hmrcLeftOutCount(int $siteId, string $fromDate, string $toDate): int
    {
        return count(array_filter(self::hmrcRows($siteId, $fromDate, $toDate),
            static fn (array $r): bool => self::isGiftAidCurrency((string) $r['currency']) === false));
    }

    /**
     * Every gift in the range that a Gift Aid declaration covers, in ANY
     * currency, with the gift's own currency: the ONE reader behind
     * buildHmrcCsv() and hmrcLeftOutCount(), so the two cannot disagree.
     * EXACTLY ONE ROW PER GIFT however many declarations cover it (#999):
     * the address comes from the most recent of them.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * The ONE clause that says a gift still counts: it was not refunded.
     * Every statement, the Gift Aid claim file and every total asks it, so a
     * refunded payment cannot be left in one figure and out of another.
     * `$alias` is fixed text from the calling query, or '' for none.
     */
    public static function countsSql(string $alias): string
    {
        return ($alias === '' ? '' : '`' . $alias . '`.') . '`refundedAt` IS NULL';
    }

    private static function hmrcRows(int $siteId, string $fromDate, string $toDate): array
    {
        $db = App::db();
        $rows = [];
        // FIXED TEXT: the tombstone is a constant in code, never input.
        $claimName = "CASE WHEN `k`.`keptDonorID` IS NOT NULL THEN `k`.`fullName` "
            . "WHEN `u`.`fullName` = '" . GdprEraser::TOMBSTONE_NAME . "' THEN NULL ELSE `u`.`fullName` END";
        $stmt = $db->prepare(
            'SELECT `u`.`userID`, ' . $claimName . ' AS `fullName`, `u`.`emailAddress`, '
            . '       `e`.`donatedAt`, `e`.`amountPence`, `e`.`currency`, '
            . '       `d`.`address`, `d`.`postcode` '
            . 'FROM `tblGivingEntry` `e` '
            . 'INNER JOIN `tblUsers` `u` ON `u`.`userID` = `e`.`donorID` '
            // 🎁 ONE declaration per gift, never one row per declaration (#999).
            //    This used to join EVERY active declaration covering the gift's
            //    date, so a donor with two overlapping declarations (one made
            //    online and one on paper, say) put the same gift in the claim
            //    file twice, and the charity would have claimed it twice from
            //    HMRC. The declaration is now chosen by a subquery that names
            //    exactly one: the most recent to start (`validFrom`), then the
            //    newest record (`declarationID`), because the latest declaration
            //    carries the address the donor most recently gave.
            . 'INNER JOIN `tblGiftAidDeclaration` `d` ON `d`.`declarationID` = ('
            . '    SELECT `d2`.`declarationID` FROM `tblGiftAidDeclaration` `d2` '
            . '    WHERE `d2`.`donorID` = `e`.`donorID` AND `d2`.`siteID` = `e`.`siteID` '
            . '      AND ' . self::declarationCoversSql('d2', '`e`.`donatedAt`') . ' '
            . '    ORDER BY `d2`.`validFrom` DESC, `d2`.`declarationID` DESC LIMIT 1) '
            // The kept name is used only for a donor whose account has
            // really been emptied. A kept row beside a LIVE member (an
            // erasure that stopped part way) is not that: their name is
            // still on their account, and is read from there.
            . 'LEFT JOIN `tblGivingKeptDonors` `k` ON `k`.`siteID` = `e`.`siteID` AND `k`.`donorID` = `e`.`donorID` AND `k`.`clearedAt` IS NULL '
            . '    AND ' . GdprEraser::emptiedAccountSql('u') . ' '
            . 'WHERE `e`.`siteID` = ? AND ' . self::countsSql('e') . ' AND `e`.`donatedAt` BETWEEN ? AND ? '
            . 'ORDER BY ' . $claimName . ', `e`.`donatedAt`'
        );
        if ($stmt !== false) {
            $stmt->bind_param('iss', $siteId, $fromDate, $toDate);
            $stmt->execute();
            $rs = $stmt->get_result();
            while ($r = $rs->fetch_assoc()) {
                $rows[] = $r;
            }
            $stmt->close();
        }

        return $rows;
    }

    /**
     * The claim file's text from rows hmrcRows() read (already only pounds).
     *
     * @param list<array<string, mixed>> $rows
     */
    private static function hmrcCsvFrom(array $rows): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, [
            'Title', 'First name', 'Last name', 'House name or number',
            'Postcode', 'Aggregated donations', 'Sponsored event',
            'Donation date', 'Amount',
        ], ',', '"', '');
        foreach ($rows as $r) {
            $name = trim((string) $r['fullName']);
            $parts = explode(' ', $name, 2);
            $first = $parts[0] ?? '';
            $last  = $parts[1] ?? '';
            $address = trim((string) ($r['address'] ?? ''));
            // House name/number = first comma-separated segment of address.
            $houseSeg = explode(',', $address);
            $house    = trim($houseSeg[0] ?? '');
            fputcsv($out, [
                '',
                $first,
                $last,
                $house,
                (string) ($r['postcode'] ?? ''),
                '',
                '',
                date('d/m/Y', (int) strtotime((string) $r['donatedAt'])),
                number_format(((int) $r['amountPence']) / 100, 2, '.', ''),
            ], ',', '"', '');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        return $csv === false ? '' : (string) $csv;
    }

    /**
     * Render a year-end statement PDF for one donor over an arbitrary
     * `$fromDate`…`$toDate` range. Returns the saved file path, or false
     * on failure.
     *
     * SAME renderer for both the self-service page (my-statement.php) and
     * the treasurer's bulk batch (giving/statements-generate.php) — both
     * paths call this exact function so their output is byte-identical by
     * construction (gap #4 / #440 build plan §3.2).
     *
     * 🛡️ Donor lookup is scoped to THIS site: a donor renders here only if
     * they are a currently-active member of $siteId OR have at least one
     * giving entry recorded under $siteId. The first arm covers the normal
     * case (including a member who has never yet given anything, which the
     * old unscoped query also allowed); the second arm deliberately lets a
     * treasurer pull a single historical statement for a donor who has
     * since left the site (#440 Q3) without reopening the "any userID
     * renders for any site" hole the original query had — a donor with
     * neither an active membership NOR any recorded gift at this site can
     * never match either arm, so cross-tenant rendering stays impossible.
     *
     * The document's words are built by statementHtml(), and ONLY there; this
     * method turns them into the PDF and saves it (#999 round 3).
     */
    public static function renderStatementPdf(int $siteId, int $donorId, string $fromDate, string $toDate, string $periodLabel): string|false
    {
        $html = self::statementHtml($siteId, $donorId, $fromDate, $toDate, $periodLabel);
        if ($html === false) {
            return false;
        }

        // 📁 Namespaced by siteID + periodKey — the old flat
        // statement-{donor}-{year}.pdf naming let the same donor in two
        // sites overwrite one file with the other site's data (#440).
        $periodKey = self::statementPeriodKey($fromDate, $toDate);
        $dir = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'giving'
             . DIRECTORY_SEPARATOR . 'statements' . DIRECTORY_SEPARATOR . (string) $siteId;
        if (is_dir($dir) === false) {
            mkdir($dir, 0755, true);
        }
        $path = $dir . DIRECTORY_SEPARATOR . 'statement-' . $donorId . '-' . $periodKey . '.pdf';
        return Pdf::create($html, $path);
    }

    /**
     * 🏛️ The name a giving statement carries as its issuer (#1156): the
     * organisation's `giving.charityName` if one was typed, else the
     * organisation's own name. Read for the GIVEN organisation only.
     */
    public static function issuerName(int $siteId): string
    {
        $typed = trim((string) (App::settingForSite('giving.charityName', $siteId) ?? ''));
        if ($typed !== '') {
            return $typed;
        }
        $stmt = App::db()->prepare('SELECT `siteName` FROM `tblSites` WHERE `siteID` = ? LIMIT 1');
        if ($stmt === false) {
            return '';
        }
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row !== null ? trim((string) $row['siteName']) : '';
    }

    /**
     * 🧾 The statement document's HTML — every word and figure the PDF will
     * carry — or false where renderStatementPdf() would refuse (an unreal date
     * range, an erased donor, a donor with no tie to this organisation). Split
     * out of renderStatementPdf() (#999 round 3) for one reason: a test can
     * DRIVE the real per-gift Gift Aid query and read its answer without
     * dompdf, which a test copy does not ship. A pin that only counted calls to
     * giftAidEligibleSql() was fooled by a dead call (`if (false) { … }`) beside
     * the old query. There is no second copy of the query: the PDF is made
     * from exactly this text.
     */
    public static function statementHtml(int $siteId, int $donorId, string $fromDate, string $toDate, string $periodLabel): string|false
    {
        // 🛡️ Reject anything that isn't a real, ordered date range before
        // it touches SQL — renderStatementPdf(), which calls this first,
        // then builds a file name with statementPeriodKey(), which trusts
        // its callers to have already done this. isRealDay() first:
        // strtotime() alone accepted '2026-02-31' (#891, #892), and the gifts
        // below are read with BETWEEN, which answers differently for such a
        // day on different database engines -- see isRealDay().
        $fromTs = strtotime($fromDate);
        $toTs   = strtotime($toDate);
        if (self::isRealDay($fromDate) === false || self::isRealDay($toDate) === false
            || $fromTs === false || $toTs === false || $fromTs > $toTs
        ) {
            return false;
        }

        $db = App::db();

        // 🚫 Never render for a donor who has been erased (roll-out package
        //    A2b). Their account says "[Deleted User]", so a new statement
        //    would carry a made-up name - and it would be written to the SAME
        //    file name as the statement kept as tax evidence, replacing the
        //    one copy that still shows who the donor was.
        if (self::isErasedDonor($siteId, $donorId) === true) {
            return false;
        }

        $donor = null;
        $stmt = $db->prepare(
            'SELECT u.userID, u.fullName, u.emailAddress FROM tblUsers u '
            . 'WHERE u.userID = ? AND ('
            . '  EXISTS (SELECT 1 FROM tblUserSites us WHERE us.userID = u.userID AND us.siteID = ? AND us.isActive = 1)'
            . '  OR EXISTS (SELECT 1 FROM tblGivingEntry e WHERE e.donorID = u.userID AND e.siteID = ?)'
            . ') LIMIT 1'
        );
        if ($stmt !== false) {
            $stmt->bind_param('iii', $donorId, $siteId, $siteId);
            $stmt->execute();
            $donor = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
        if ($donor === null) {
            return false;
        }

        $entries = [];
        $stmt = $db->prepare(
            'SELECT e.donatedAt, e.amountPence, e.currency, e.method, e.reference, '
            . '       c.name AS categoryName, '
            . '       ' . self::giftAidEligibleSql('e') . ' AS giftAidEligible '
            . 'FROM tblGivingEntry e INNER JOIN tblGivingCategory c ON c.categoryID = e.categoryID '
            . 'WHERE e.siteID = ? AND ' . self::countsSql('e') . ' AND e.donorID = ? AND e.donatedAt BETWEEN ? AND ? '
            . 'ORDER BY e.donatedAt, e.entryID'
        );
        if ($stmt !== false) {
            $stmt->bind_param('iiss', $siteId, $donorId, $fromDate, $toDate);
            $stmt->execute();
            $rs = $stmt->get_result();
            while ($r = $rs->fetch_assoc()) {
                $entries[] = $r;
            }
            $stmt->close();
        }

        // 🏛️ WHO ISSUED IT (#1156, D-217: the statement is the tax receipt). Read
        //    for THIS statement's organisation, never from the request's merged
        //    settings, because a scheduled job builds statements for every
        //    organisation in one process (#683). The charity name is the
        //    organisation's own `giving.charityName`; where none was typed, the
        //    organisation's own name (`tblSites.siteName`), so a statement is
        //    never anonymous. The charity number is shown only where one is held.
        $charityName = self::issuerName($siteId);
        $charityNo   = trim((string) (App::settingForSite('giving.charityNumber', $siteId) ?? ''));
        // The organisation's currency, for a total; each line shows its own (#966).
        $currency    = Currency::ofOrganisation($siteId);

        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        // 💷 Totals PER CURRENCY (D-139): each gift keeps the currency it was
        //    given in, and two currencies are never added together.
        $totals        = [];
        $giftAidTotals = [];
        foreach ($entries as $e) {
            $amount = (int) $e['amountPence'];
            Currency::addTo($totals, (string) ($e['currency'] ?? ''), $amount);
            // 🎁 Gift Aid eligibility per entry, from giftAidEligibleSql(): an
            // EXISTS (never a JOIN against tblGiftAidDeclaration), so an
            // overlapping pair of active declarations can never count one
            // gift twice, and in POUNDS only (#999), so this figure is what the
            // claim file can really hold.
            if ((int) $e['giftAidEligible'] === 1) {
                Currency::addTo($giftAidTotals, (string) ($e['currency'] ?? ''), $amount);
            }
        }

        $html = '<html><head><meta charset="utf-8"><style>'
            . 'body{font-family:Helvetica,Arial,sans-serif;color:#1b2330;margin:0;padding:24px;}'
            . 'h1{font-size:20px;margin:0 0 4px;}'
            . '.muted{color:#6b7280;font-size:12px;}'
            . 'table{width:100%;border-collapse:collapse;margin-top:16px;font-size:12px;}'
            . 'th,td{border-bottom:1px solid #e5e7eb;padding:6px 8px;text-align:left;}'
            . 'th{background:#f3f4f6;}'
            . '.right{text-align:right;}'
            . '.center{text-align:center;}'
            . '.total{font-weight:bold;font-size:14px;margin-top:12px;}'
            . '</style></head><body>'
            . '<h1>Giving statement — ' . $esc($periodLabel) . '</h1>'
            . '<div class="muted">'
            . ($charityName !== '' ? $esc($charityName) : '')
            . ($charityNo   !== '' ? ' · Charity ' . $esc($charityNo) : '')
            . '</div>'
            . '<p>Recipient: <strong>' . $esc((string) $donor['fullName']) . '</strong>'
            . ' &middot; ' . $esc((string) ($donor['emailAddress'] ?? ''))
            . '</p>'
            . '<table><thead><tr>'
            . '<th>Date</th><th>Category</th><th>Method</th><th>Reference</th><th class="center">Gift Aid</th><th class="right">Amount</th>'
            . '</tr></thead><tbody>';
        foreach ($entries as $e) {
            $html .= '<tr>'
                . '<td>' . $esc(date('d/m/Y', (int) strtotime((string) $e['donatedAt']))) . '</td>'
                . '<td>' . $esc((string) $e['categoryName']) . '</td>'
                . '<td>' . $esc((string) $e['method']) . '</td>'
                . '<td>' . $esc((string) ($e['reference'] ?? '')) . '</td>'
                . '<td class="center">' . ((int) $e['giftAidEligible'] === 1 ? 'Yes' : '–') . '</td>'
                . '<td class="right">' . $esc(self::formatAmount((int) $e['amountPence'], (string) ($e['currency'] ?? $currency))) . '</td>'
                . '</tr>';
        }
        $html .= '</tbody></table>'
            // 🎁 Gift-Aid-eligible SUM only — deliberately NO projected 25%
            // reclaim figure (#440 Q2 default): the reclaim is the
            // charity's own figure, calculated and claimed via the
            // existing HMRC CSV export, not a donor-facing estimate.
            . self::statementTotalsHtml($totals, $giftAidTotals, $currency, $esc)
            . '<p class="muted" style="margin-top:32px;">'
            . 'This statement is for your records. Please retain a copy for tax purposes. '
            . 'The "Gift Aid eligible" figure is the portion of your giving in pounds sterling covered by an active '
            . 'Gift Aid declaration on file — it is not the amount reclaimed, which is calculated and claimed by the '
            . 'charity. Gift Aid applies only to gifts recorded in pounds sterling.'
            . '</p></body></html>';

        return $html;
    }

    /**
     * "This donor has been erased, with giving records kept (or once kept)
     * at this organisation", as a piece of SQL: a kept row exists AND the
     * account it points at has really been emptied.
     *
     * BOTH halves matter. A kept row alone is not enough: it is written near
     * the start of an erasure, and a run that stops before the account is
     * emptied leaves it beside a live member. Asking only "is there a kept
     * row" refused that member their own statement and left them out of
     * statement runs (found by the independent check, 12 October 2026).
     * What "emptied" means is defined once, in GdprEraser::emptiedAccountSql().
     *
     * FIXED TEXT. `$site` and `$donor` are column names written in code, or
     * a question mark for a bound value.
     */
    private static function erasedDonorSql(string $site, string $donor): string
    {
        return 'EXISTS (SELECT 1 FROM tblGivingKeptDonors k INNER JOIN tblUsers ku ON ku.userID = k.donorID '
            . 'WHERE k.siteID = ' . $site . ' AND k.donorID = ' . $donor . ' AND ' . GdprEraser::emptiedAccountSql('ku') . ')';
    }

    /**
     * Has this donor been erased, with giving records kept (or once kept) at
     * this organisation? True whether or not the kept name has since been
     * cleared: either way the account names nobody. FALSE for a live member
     * who merely has a kept row left by an erasure that stopped before it
     * emptied their account; see erasedDonorSql().
     *
     * A database not yet upgraded to migration 209 has no such table and so
     * has no such donor: that answers false, not an error.
     */
    public static function isErasedDonor(int $siteId, int $donorId): bool
    {
        try {
            $stmt = App::db()->prepare('SELECT ' . self::erasedDonorSql('?', '?'));
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('ii', $siteId, $donorId);
            $stmt->execute();
            $answer = $stmt->get_result()->fetch_row();
            $stmt->close();

            return $answer !== null && (int) $answer[0] === 1;
        } catch (\mysqli_sql_exception $e) {
            if ((int) $e->getCode() === 1146) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * 📅 Is this a REAL day, written `YYYY-MM-DD` and nothing else (#891, #892)?
     *
     * THE ONE TEST the giving pages use on a date a person typed or put in an
     * address, before it reaches a query. It exists because every giving range
     * ends up in `donatedAt BETWEEN ? AND ?`, and BETWEEN does NOT treat a day
     * that does not exist the same way on every engine. Measured with the
     * portal's own strict mode, gifts on 15 Feb, 2 Mar, 10 Mar and 1 Jun 2026:
     *
     *   range                               MySQL 8.0/8.4   MySQL 9.7, MariaDB 11.4
     *   '2026-02-31' .. '2026-12-31'        0 rows          3 rows
     *   '2026-01-01' .. '2026-02-31'        0 rows          1 row
     *   ''           .. '2026-12-31'        0 rows          4 rows
     *
     * So the same address gave an empty Gift Aid file on one server and a full
     * one on another. (Plain `<`, `<=`, `>`, `>=` and `=` agree on all four
     * for a month of 00-12 and a day of 00-31 -- it is BETWEEN, and a
     * comparison whose column side is an expression, that split there -- but
     * not beyond: at month 13 or day 32 MariaDB answers differently from
     * MySQL even for the plain ones, measured.) The pages used to check with strtotime(), or not at all, and
     * strtotime() ACCEPTS '2026-02-31' (it rolls it to 3 March), so it was
     * never a test of whether a day exists.
     *
     * `\A…\z`, not `^…$`: `$` lets a trailing newline through. Anything that is
     * not a string (an address can send `from[]=…`) is not a day.
     */
    public static function isRealDay(mixed $value): bool
    {
        return is_string($value) === true
            && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $part) === 1
            && checkdate((int) $part[2], (int) $part[3], (int) $part[1]) === true;
    }

    // ✍️ -------------------------------------------------------------------
    // A gift a treasurer types in (money sweep, December 2026)
    // -------------------------------------------------------------------

    /** The earliest day a gift may be recorded against: a year typed wrongly is the usual cause of anything earlier. */
    public const EARLIEST_GIFT_DAY = '1990-01-01';

    /**
     * Why a typed gift date cannot be used, in words for the treasurer, or ''.
     * strtotime() was the old test, and it accepts "2026-02-31" (which the
     * database then refuses, a 500) and "next monday".
     */
    public static function whyGiftDayRefused(mixed $day, string $today): string
    {
        if (self::isRealDay($day) === false) {
            return 'That date does not exist. Choose the day the gift was given.';
        }
        if ($day > $today) {
            return 'That date is in the future. A gift is recorded on or after the day it was given.';
        }
        if ($day < self::EARLIEST_GIFT_DAY) {
            return 'That date is before 1990. Please check the year.';
        }

        return '';
    }

    /**
     * Who a typed "Donor" box means, or why it cannot say.
     *
     * A member is chosen by ACCOUNT NUMBER: the list offers "Name [#123]".
     * A name typed without a number is accepted only while exactly one
     * member of this organisation has it — the old lookup took the first
     * account with that name, so two members called the same gave their
     * gifts, their statements and their Gift Aid to one of them. A name no
     * member has is recorded as free text only when the treasurer says so,
     * because otherwise a typing slip silently becomes a gift by nobody.
     *
     * @param ?int $keepId On an edit, the gift's existing donor: that number
     *                     stands without a look-up (the account may have been
     *                     closed or erased since, and the gift is still theirs).
     *
     * @return array{donorId: ?int, name: ?string}|string The donor, or a refusal in words.
     */
    public static function donorFromTyped(\mysqli $db, int $siteId, string $typed, bool $nonMember, ?int $keepId = null): array|string
    {
        $typed = trim($typed);
        if ($typed === '') {
            return ['donorId' => null, 'name' => null];
        }
        if (preg_match('/\[#(\d{1,10})\]\z/', $typed, $m) === 1) {
            $id = (int) $m[1];
            if ($keepId !== null && $id === $keepId) {
                return ['donorId' => $id, 'name' => null];
            }
            $stmt = $db->prepare(
                'SELECT `u`.`userID` FROM `tblUsers` `u` '
                . 'INNER JOIN `tblUserSites` `us` ON `us`.`userID` = `u`.`userID` AND `us`.`siteID` = ? AND `us`.`isActive` = 1 '
                . 'WHERE `u`.`userID` = ? AND `u`.`isActive` = 1 LIMIT 1'
            );
            $stmt->bind_param('ii', $siteId, $id);
            $stmt->execute();
            $found = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            return $found !== null
                ? ['donorId' => $id, 'name' => null]
                : 'That member was not found in this organisation. Please pick them from the list again.';
        }
        $stmt = $db->prepare(
            'SELECT `u`.`userID` FROM `tblUsers` `u` '
            . 'INNER JOIN `tblUserSites` `us` ON `us`.`userID` = `u`.`userID` AND `us`.`siteID` = ? AND `us`.`isActive` = 1 '
            . 'WHERE `u`.`fullName` = ? AND `u`.`isActive` = 1 LIMIT 2'
        );
        $stmt->bind_param('is', $siteId, $typed);
        $stmt->execute();
        $ids = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'userID');
        $stmt->close();
        if (count($ids) > 1 && $nonMember === false) {
            return 'More than one member has that name. Please pick the right one from the list: each is shown with a number.';
        }
        if (count($ids) === 1 && $nonMember === false) {
            return ['donorId' => (int) $ids[0], 'name' => null];
        }
        if ($nonMember === false) {
            return 'No member has that name. Check the spelling, pick them from the list, or tick "This giver is not a member" to record the gift under the name as typed.';
        }

        return ['donorId' => null, 'name' => $typed];
    }

    /**
     * What the change history keeps of one gift: numbers, codes and dates.
     * NOT the typed giver's name, the reference or the notes. The change
     * history is not reached by an erasure or by the giving-records
     * clear-out, so free text copied into it would outlive both.
     *
     * @param array<string, mixed> $row A `tblGivingEntry` row.
     *
     * @return array<string, mixed>
     */
    public static function entryForAudit(array $row): array
    {
        $kept = [];
        foreach (['donorID', 'categoryID', 'amountPence', 'currency', 'donatedAt', 'method', 'campaignID', 'pledgeID', 'recordedByID'] as $column) {
            $kept[$column] = $row[$column] ?? null;
        }

        return $kept;
    }

    /**
     * Canonical `{from}_{to}` key used by filenames, tblGivingStatementLog,
     * and dedupe. Callers MUST validate the dates first (see
     * renderStatementPdf() above) — this is a pure string builder, not a
     * second validation pass.
     */
    public static function statementPeriodKey(string $from, string $to): string
    {
        return $from . '_' . $to;
    }

    /**
     * Human-readable period label for a from/to range — "2025" for a full
     * calendar year, otherwise "d M Y – d M Y". Used for PDF headings and
     * email subject placeholders.
     */
    public static function periodLabel(string $from, string $to): string
    {
        $fromTs = strtotime($from);
        $toTs   = strtotime($to);
        if ($fromTs === false || $toTs === false) {
            return $from . ' – ' . $to;
        }
        $isCalendarYear = date('m-d', $fromTs) === '01-01'
            && date('m-d', $toTs) === '12-31'
            && date('Y', $fromTs) === date('Y', $toTs);
        if ($isCalendarYear === true) {
            return date('Y', $fromTs);
        }
        return date('j M Y', $fromTs) . ' – ' . date('j M Y', $toTs);
    }

    /**
     * Per-donor preview for the bulk statements page — site-scoped totals,
     * Gift Aid eligible sum (giftAidEligibleSql(): pounds only, via EXISTS,
     * never a declaration JOIN, so overlapping declarations can't
     * double-count), opt-out flag, and this period's log status.
     *
     * Donors with no active tblUserSites row for this site (#440 Q3 —
     * "left the site but gave during the period") are INCLUDED here
     * (flagged `usActive` = false) so the treasurer can still see and
     * individually download their statement; they are simply never
     * queued for bulk email (enforced separately by the email handler).
     *
     * A donor who has been ERASED is left out altogether (roll-out package
     * A2b). They would be listed as "[Deleted User]", and "Generate" would
     * then write a statement under that name over the one kept as tax
     * evidence. The statement issued to them before the erasure is still on
     * disk and on its log row; it is listed at Admin, Settings, Giving
     * records, not here.
     *
     * Totals are PER CURRENCY (D-139): `totals` and `giftAidTotals` map a
     * currency to hundredths; `totalPence`/`giftAidPence` hold a figure only
     * when the donor gave in one currency (`currency`), else 0 and ''.
     * `giftAidTotals` holds POUNDS only (#999): Gift Aid is claimed in pounds,
     * so it is empty for a donor who gave in no pounds, and `giftAidPence` is
     * 0 for any other currency (giftAidEligibleSql()).
     *
     * @return array<int, array{totals:array<string,int>, giftAidTotals:array<string,int>, currency:string,
     *   donorID:int, fullName:string, emailAddress:string,
     *   usActive:bool, optedOut:bool, entryCount:int, totalPence:int,
     *   giftAidPence:int, pdfPath:?string, queuedAt:?string, emailedAt:?string,
     *   emailedTo:?string, errorMsg:?string}>
     */
    public static function statementsPreview(int $siteId, string $from, string $to): array
    {
        $db = App::db();
        $rows = [];
        $stmt = $db->prepare(
            'SELECT e.donorID, u.fullName, u.emailAddress, u.notifyPrefs, '
            . '       MAX(us.userID IS NOT NULL) AS usActive, '
            . '       COUNT(*) AS entryCount, '
            . '       e.currency AS currency, '
            . '       SUM(e.amountPence) AS totalPence, '
            // 🎁 The one eligibility rule (#999): pounds only, EXISTS not JOIN.
            . '       SUM(CASE WHEN ' . self::giftAidEligibleSql('e') . ' THEN e.amountPence ELSE 0 END) AS giftAidPence '
            . 'FROM tblGivingEntry e '
            . 'INNER JOIN tblUsers u ON u.userID = e.donorID '
            . 'LEFT JOIN tblUserSites us ON us.userID = e.donorID AND us.siteID = e.siteID AND us.isActive = 1 '
            . 'WHERE e.siteID = ? AND ' . self::countsSql('e') . ' AND e.donorID IS NOT NULL AND e.donatedAt BETWEEN ? AND ? '
            . '  AND NOT ' . self::erasedDonorSql('e.siteID', 'e.donorID') . ' '
            . 'GROUP BY e.donorID, u.fullName, u.emailAddress, u.notifyPrefs, e.currency '
            . 'HAVING SUM(e.amountPence) > 0 '
            // 💷 NO LIMIT on these rows (round 4 of #966's check): they are one per
            //    donor AND currency, so a LIMIT could cut a donor's second currency
            //    off while keeping the first, and their statement would then show
            //    part of their giving as all of it. The 2,000-donor ceiling is
            //    applied below, AFTER the rows are folded into one per donor.
            . 'ORDER BY u.fullName, e.donorID'
        );
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('iss', $siteId, $from, $to);
        $stmt->execute();
        $rs = $stmt->get_result();
        // 💷 One row per donor AND CURRENCY comes back (D-139); they are folded
        //    into one entry per donor carrying a total per currency. 'totalPence'
        //    and 'giftAidPence' are kept only when the donor gave in ONE currency
        //    ('currency' names it); with two they are 0 and 'currency' is
        //    STATEMENT_SEVERAL_CURRENCIES, so no caller can add currencies
        //    together by reading them. (It was '' until round 3 of #966's check,
        //    and '' means "not recorded": the organisation page counted such
        //    rows as unlabelled and labelling stamped ONE currency on a
        //    statement that covered two.)
        while ($r = $rs->fetch_assoc()) {
            $did = (int) $r['donorID'];
            if (isset($rows[$did]) === true) {
                Currency::addTo($rows[$did]['totals'], (string) $r['currency'], (int) $r['totalPence']);
                // 🎁 A Gift Aid figure is kept for POUNDS only (#999): the
                //    sum is 0 for every other currency, and listing "€0.00"
                //    beside it would read as if Gift Aid could apply.
                if (strtoupper((string) $r['currency']) === self::GIFT_AID_CURRENCY) {
                    Currency::addTo($rows[$did]['giftAidTotals'], (string) $r['currency'], (int) $r['giftAidPence']);
                }
                $rows[$did]['entryCount']  += (int) $r['entryCount'];
                $rows[$did]['totalPence']   = 0;
                $rows[$did]['giftAidPence'] = 0;
                $rows[$did]['currency']     = self::STATEMENT_SEVERAL_CURRENCIES;
                continue;
            }
            $rows[$did] = [
                'totals'        => [strtoupper((string) $r['currency']) => (int) $r['totalPence']],
                'giftAidTotals' => strtoupper((string) $r['currency']) === self::GIFT_AID_CURRENCY
                    ? [self::GIFT_AID_CURRENCY => (int) $r['giftAidPence']] : [],
                'currency'      => strtoupper((string) $r['currency']),
                'donorID'      => (int) $r['donorID'],
                'fullName'     => (string) $r['fullName'],
                'emailAddress' => (string) ($r['emailAddress'] ?? ''),
                'usActive'     => (int) $r['usActive'] === 1,
                'optedOut'     => self::isOptedOutOfStatements((string) ($r['notifyPrefs'] ?? '')),
                'entryCount'   => (int) $r['entryCount'],
                'totalPence'   => (int) $r['totalPence'],
                'giftAidPence' => (int) $r['giftAidPence'],
                'pdfPath'      => null,
                'queuedAt'     => null,
                'emailedAt'    => null,
                'emailedTo'    => null,
                'errorMsg'     => null,
            ];
        }
        $stmt->close();

        if (count($rows) === 0) {
            return [];
        }
        // The ceiling the query used to hold, now on DONORS: the first 2,000 in
        // name order (the order rows arrive in), each with every currency. This
        // is NOT always the same donors as before: the old LIMIT counted rows,
        // so a donor giving in two currencies used up two places.
        $rows = array_slice($rows, 0, 2000, true);

        // 🔗 Keyed lookup against this period's log rows rather than a SQL
        // JOIN — keeps the aggregate above simple and avoids re-deriving
        // periodKey inside SQL.
        $periodKey = self::statementPeriodKey($from, $to);
        $stmt = $db->prepare(
            'SELECT donorID, pdfPath, queuedAt, emailedAt, emailedTo, errorMsg '
            . 'FROM tblGivingStatementLog WHERE siteID = ? AND periodKey = ?'
        );
        if ($stmt !== false) {
            $stmt->bind_param('is', $siteId, $periodKey);
            $stmt->execute();
            $rs = $stmt->get_result();
            while ($r = $rs->fetch_assoc()) {
                $did = (int) $r['donorID'];
                if (isset($rows[$did]) === true) {
                    $rows[$did]['pdfPath']   = $r['pdfPath']   !== null ? (string) $r['pdfPath']   : null;
                    $rows[$did]['queuedAt']  = $r['queuedAt']  !== null ? (string) $r['queuedAt']  : null;
                    $rows[$did]['emailedAt'] = $r['emailedAt'] !== null ? (string) $r['emailedAt'] : null;
                    $rows[$did]['emailedTo'] = $r['emailedTo'] !== null ? (string) $r['emailedTo'] : null;
                    $rows[$did]['errorMsg']  = $r['errorMsg']  !== null ? (string) $r['errorMsg']  : null;
                }
            }
            $stmt->close();
        }

        return array_values($rows);
    }

    /**
     * Decode a tblUsers.notifyPrefs JSON blob and return whether the donor
     * has explicitly opted OUT of the `givingStatements` channel. Absent
     * key (or malformed JSON) defaults to opted-IN, matching every other
     * notifyPrefs key's convention (auth/account/notifications.php).
     */
    private static function isOptedOutOfStatements(string $notifyPrefsJson): bool
    {
        if ($notifyPrefsJson === '') {
            return false;
        }
        $prefs = json_decode($notifyPrefsJson, true);
        if (is_array($prefs) === false) {
            return false;
        }
        return array_key_exists('givingStatements', $prefs) === true && $prefs['givingStatements'] === false;
    }

    /**
     * Count + total of this period's gifts that have NO member donor
     * (anonymous cash, or a free-text `donorName` that didn't resolve to a
     * member) — #440 Q6 out-of-scope for statements, surfaced only as an
     * informational line on the bulk page.
     *
     * Totals are PER CURRENCY (D-139): 'totals' maps a currency to hundredths.
     *
     * @return array{count:int, totals:array<string,int>}
     */
    public static function statementsExcludedSummary(int $siteId, string $from, string $to): array
    {
        $db = App::db();
        $count  = 0;
        $totals = [];
        $stmt = $db->prepare(
            'SELECT COUNT(*) AS `n`, COALESCE(SUM(`amountPence`), 0) AS `pence`, `currency` FROM `tblGivingEntry` '
            . 'WHERE `siteID` = ? AND ' . self::countsSql('') . ' AND `donorID` IS NULL AND `donatedAt` BETWEEN ? AND ? GROUP BY `currency`'
        );
        if ($stmt !== false) {
            $stmt->bind_param('iss', $siteId, $from, $to);
            $stmt->execute();
            $rs = $stmt->get_result();
            while (($row = $rs->fetch_assoc()) !== null) {
                $count += (int) $row['n'];
                Currency::addTo($totals, (string) $row['currency'], (int) $row['pence']);
            }
            $stmt->close();
        }
        return ['count' => $count, 'totals' => $totals];
    }

    /**
     * Upsert one tblGivingStatementLog row per eligible donor for this
     * period (totals refreshed even when the row already exists — a
     * correction to a giving entry flows through on the next "Generate"
     * click). Never touches `pdfPath`/`queuedAt`/`emailedAt` — those are
     * the render/send steps' job, so dedupe survives a totals refresh.
     *
     * @return int Number of donor rows upserted.
     */
    public static function upsertStatementLogRows(int $siteId, string $from, string $to, ?int $createdByID): int
    {
        $donors = self::statementsPreview($siteId, $from, $to);
        if (count($donors) === 0) {
            return 0;
        }
        $periodKey = self::statementPeriodKey($from, $to);
        $db = App::db();
        $stmt = $db->prepare(
            'INSERT INTO tblGivingStatementLog '
            . '(siteID, donorID, periodKey, fromDate, toDate, totalPence, giftAidPence, createdByID, `currency`) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE totalPence = VALUES(totalPence), giftAidPence = VALUES(giftAidPence), '
            . '`currency` = VALUES(`currency`), updatedAt = NOW()'
        );
        if ($stmt === false) {
            return 0;
        }
        $count = 0;
        foreach ($donors as $d) {
            $donorId      = (int) $d['donorID'];
            $totalPence   = (int) $d['totalPence'];
            $giftAidPence = (int) $d['giftAidPence'];
            // 💷 One row per donor and period, one document (D-139): its totals are
            //    recorded with their currency when the donor gave in ONE currency.
            //    With two, the row records STATEMENT_SEVERAL_CURRENCIES ('*') and 0 —
            //    the statement itself lists each currency's total, and this row
            //    never adds them together. Never '': that means "not recorded".
            $logCurrency  = (string) $d['currency'];
            $stmt->bind_param(
                'iisssiiis',
                $siteId,
                $donorId,
                $periodKey,
                $from,
                $to,
                $totalPence,
                $giftAidPence,
                $createdByID,
                $logCurrency
            );
            if ($stmt->execute() === true) {
                $count++;
            }
        }
        $stmt->close();
        return $count;
    }

    /**
     * Render up to `$batchCap` still-missing PDFs for this (site, period) —
     * the "Generate" step's actual work, called repeatedly (Newsletter-
     * dispatch pattern, Newsletter::dispatch()) until nothing remains.
     * `$regenerate = true` first nulls every pdfPath for the period (a
     * post-correction refresh) — it never touches emailedAt, so dedupe
     * survives a regenerate. An ERASED donor's rows are left out of both the
     * reset and the rendering (roll-out package A2b): their statement is
     * kept as tax evidence exactly as it was issued, and rendering it again
     * would replace it with one in the name "[Deleted User]".
     * A row whose render fails gets `errorMsg` set
     * and is excluded from the next batch's selection (manual retry only —
     * never auto-retried, so a systemic failure can't loop forever).
     *
     * @return array{rendered:int, failed:int, remaining:int}
     */
    public static function renderStatementBatch(int $siteId, string $from, string $to, int $batchCap, bool $regenerate): array
    {
        $db = App::db();
        $periodKey   = self::statementPeriodKey($from, $to);
        $periodLabel = self::periodLabel($from, $to);

        if ($regenerate === true) {
            $u = $db->prepare(
                'UPDATE tblGivingStatementLog l SET l.pdfPath = NULL WHERE l.siteID = ? AND l.periodKey = ? '
                . 'AND NOT ' . self::erasedDonorSql('l.siteID', 'l.donorID')
            );
            if ($u !== false) {
                $u->bind_param('is', $siteId, $periodKey);
                $u->execute();
                $u->close();
            }
        }

        $pending = [];
        $stmt = $db->prepare(
            'SELECT l.logID, l.donorID FROM tblGivingStatementLog l '
            . 'WHERE l.siteID = ? AND l.periodKey = ? AND l.pdfPath IS NULL AND l.errorMsg IS NULL '
            . '  AND NOT ' . self::erasedDonorSql('l.siteID', 'l.donorID') . ' '
            . 'ORDER BY l.donorID LIMIT ?'
        );
        if ($stmt !== false) {
            $stmt->bind_param('isi', $siteId, $periodKey, $batchCap);
            $stmt->execute();
            $rs = $stmt->get_result();
            while ($r = $rs->fetch_assoc()) {
                $pending[] = $r;
            }
            $stmt->close();
        }

        $rendered = 0;
        $failed   = 0;
        foreach ($pending as $p) {
            $logId   = (int) $p['logID'];
            $donorId = (int) $p['donorID'];
            $path    = self::renderStatementPdf($siteId, $donorId, $from, $to, $periodLabel);
            if ($path !== false) {
                $u = $db->prepare('UPDATE tblGivingStatementLog SET pdfPath = ?, errorMsg = NULL WHERE logID = ?');
                if ($u !== false) {
                    $u->bind_param('si', $path, $logId);
                    $u->execute();
                    $u->close();
                }
                $rendered++;
            } else {
                $errMsg = 'pdf-render-failed';
                $u = $db->prepare('UPDATE tblGivingStatementLog SET errorMsg = ? WHERE logID = ?');
                if ($u !== false) {
                    $u->bind_param('si', $errMsg, $logId);
                    $u->execute();
                    $u->close();
                }
                $failed++;
            }
        }

        $remaining = 0;
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM tblGivingStatementLog l WHERE l.siteID = ? AND l.periodKey = ? AND l.pdfPath IS NULL AND l.errorMsg IS NULL '
            . 'AND NOT ' . self::erasedDonorSql('l.siteID', 'l.donorID')
        );
        if ($stmt !== false) {
            $stmt->bind_param('is', $siteId, $periodKey);
            $stmt->execute();
            $stmt->bind_result($remaining);
            $stmt->fetch();
            $stmt->close();
        }

        return ['rendered' => $rendered, 'failed' => $failed, 'remaining' => (int) $remaining];
    }

    /**
     * Email one already-rendered statement to its donor, re-validating
     * everything live (never trusting whatever was true at queue time):
     * current email address, current opt-out preference, and that the PDF
     * still exists and is small enough for Mailer to actually attach
     * (`Mailer::attach()` silently DROPS attachments over 4 MB — turned
     * into an explicit row failure here so a statement is never emailed
     * bodiless without the PDF). Shared by both the interactive handler
     * (giving/statements-email.php) and the optional cron sweeper
     * (cron/giving-statements.php) so there is exactly one send code path.
     * Recipient is ALWAYS read fresh from tblUsers by `$logRow['donorID']`
     * — never anything POSTed.
     *
     * @param array{logID:int, siteID:int, donorID:int, pdfPath:string,
     *   fromDate:string, toDate:string} $logRow
     */
    public static function sendStatementEmail(array $logRow): bool
    {
        $db      = App::db();
        $logId   = (int) $logRow['logID'];
        $siteId  = (int) $logRow['siteID'];
        $donorId = (int) $logRow['donorID'];
        $pdfPath = (string) $logRow['pdfPath'];

        $donor = null;
        $stmt = $db->prepare('SELECT fullName, emailAddress, notifyPrefs FROM tblUsers WHERE userID = ? LIMIT 1');
        if ($stmt !== false) {
            $stmt->bind_param('i', $donorId);
            $stmt->execute();
            $donor = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
        if ($donor === null) {
            self::markStatementError($logId, 'donor-not-found');
            return false;
        }

        // 📧 tblUsers.emailAddress — never `u.email` (that spelling is a
        // pre-existing bug elsewhere in the codebase, not a convention).
        $email = trim((string) ($donor['emailAddress'] ?? ''));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            self::markStatementError($logId, 'invalid-email');
            return false;
        }
        // 🔕 Re-check the opt-out at SEND time, not just preview/queue
        // time — a donor may have flipped the switch in between.
        if (self::isOptedOutOfStatements((string) ($donor['notifyPrefs'] ?? '')) === true) {
            self::markStatementError($logId, 'opted-out');
            return false;
        }

        // 🚪 SEC-01 — re-check LIVE active membership at SEND time, not
        // just whatever was true when this row was queued. A donor who
        // has since left the site is preview/download-only per
        // statementsPreview()'s own contract (#440 Q3 — "left the site
        // but gave during the period" rows are flagged `usActive = false`
        // and never auto-emailed); download stays unaffected — this gate
        // sits only in the send path, and runs BEFORE the SEC-03 claim
        // below so a row that will not be sent is never claimed.
        $stillActive = 0;
        $stmt = $db->prepare(
            'SELECT EXISTS(SELECT 1 FROM tblUserSites WHERE userID = ? AND siteID = ? AND isActive = 1)'
        );
        if ($stmt !== false) {
            $stmt->bind_param('ii', $donorId, $siteId);
            $stmt->execute();
            $stmt->bind_result($stillActive);
            $stmt->fetch();
            $stmt->close();
        }
        if ((int) $stillActive !== 1) {
            self::markStatementError($logId, 'donor-left-site');
            return false;
        }

        if ($pdfPath === '' || is_file($pdfPath) === false) {
            self::markStatementError($logId, 'pdf-missing');
            return false;
        }
        if (filesize($pdfPath) > 4 * 1024 * 1024) {
            self::markStatementError($logId, 'pdf-too-large');
            return false;
        }

        // ⚛️ SEC-03 — claim-then-send. Only the caller that wins this
        // `WHERE ... AND emailedAt IS NULL` UPDATE proceeds to actually
        // mail the donor; a concurrent UI+cron race on the same row loses
        // here (affected_rows !== 1) and does nothing — no double email.
        // Mirrors Payments::markPaymentSucceeded()'s atomic
        // `WHERE status = "pending"` transition. If Mailer then fails,
        // the claim is rolled back (emailedAt reset to NULL, the failure
        // recorded) so a treasurer's Retry can send it again — by hand only:
        // see rollbackStatementClaim() (#820).
        $claimed = 0;
        $claim = $db->prepare('UPDATE tblGivingStatementLog SET emailedAt = NOW() WHERE logID = ? AND emailedAt IS NULL');
        if ($claim !== false) {
            $claim->bind_param('i', $logId);
            $claim->execute();
            $claimed = $claim->affected_rows;
            $claim->close();
        }
        if ($claimed !== 1) {
            // Another caller already claimed (or already sent) this row.
            return false;
        }

        // 🌍 Per-site settings read via settingForSite(), NOT
        // App::settings() — this function is also called from the cron
        // sweeper looping across every site in one process, where the
        // bootstrap $SETTINGS snapshot reflects only the FIRST resolved
        // site of that request (venues/asset cron precedent —
        // cron/venue-reminders.php's own header note).
        $charityName = self::issuerName($siteId);
        $charityNo   = (string) (App::settingForSite('giving.charityNumber', $siteId) ?? '');
        $subjectTpl  = (string) (App::settingForSite('giving.statements.emailSubject', $siteId) ?? 'Your {year} giving statement');

        // 🔗 The "View Giving" button's address (#500), from PortalAddress,
        //    the one place that decides the address in a link the portal
        //    sends out, asked for THIS organisation (the sweep works through
        //    every organisation in one run). It used to be built from the
        //    request's host name ($_SERVER['HTTP_HOST'], or "localhost").
        //    With no address to give the statement is NOT sent: the
        //    template always shows the button, and a button that opens
        //    nothing does not belong in a letter about somebody's money. It
        //    is handled exactly like a send that failed, so the row can be
        //    tried again once the address is set.
        $portalUrl = PortalAddress::absolute('giving', $siteId);
        if ($portalUrl === '') {
            Logger::errorPlatform('GivingStatements', 'Error', 'NO_PORTAL_ADDRESS', 'A giving statement was not e-mailed, because the portal does not know its own web address. Set it at Admin, Settings, Organisation.', '');
            self::rollbackStatementClaim($logId, 'no-portal-address');
            return false;
        }

        $periodLabel = self::periodLabel((string) $logRow['fromDate'], (string) $logRow['toDate']);
        $year        = date('Y', (int) strtotime((string) $logRow['toDate']));
        $subject     = str_replace(['{year}', '{period}', '{charity}'], [$year, $periodLabel, $charityName], $subjectTpl);

        $fullName  = (string) $donor['fullName'];
        $firstName = trim((string) (explode(' ', $fullName)[0] ?? ''));

        $vars = [
            'donorName'     => $fullName,
            'firstName'     => $firstName !== '' ? $firstName : $fullName,
            'periodLabel'   => $periodLabel,
            'charityName'   => $charityName,
            'charityNumber' => $charityNo,
            'portalUrl'     => $portalUrl,
        ];

        try {
            // 📮 A statement run is BULK mail (#592, part 3): it goes after
            //    everything else, and once the request has used its own
            //    budget the rest is kept in the mail queue and sent by the
            //    job. `true` therefore means "sent, or kept to be sent". The
            //    queue takes a COPY of the PDF when it keeps the message, so
            //    the statement still goes if this file has been removed by
            //    then; a copy that has gone missing fails the message, and
            //    it is never sent without its statement. It is NOT marked as
            //    safe to repeat: a second copy of a statement would not do.
            //    `origin` names this row, so that the queue can tell it what
            //    became of a kept e-mail (statementMailSettled()).
            //    `siteId` names the organisation whose name and support address
            //    the footer states (#683). A statement run walks every
            //    organisation from one job, and the settings the job merged at
            //    start-up never change as it walks — so without this, every
            //    donor in every organisation received a statement footed with
            //    ONE organisation's name and support mailbox. The portal link
            //    was already right, because it is built from $siteId above.
            $ok = Mailer::sendTemplated($email, $subject, 'giving-statement', $vars, [$pdfPath], ['priority' => 'bulk', 'origin' => 'statement:' . $logId, 'siteId' => $siteId]);
        } catch (\Throwable $e) {
            Logger::errorPlatform('GivingStatements', 'Error', 'EMAIL_SEND_FAIL', 'Failed to email giving statement', $e->getMessage());
            self::rollbackStatementClaim($logId, 'send-exception');
            return false;
        }
        if ($ok !== true) {
            self::rollbackStatementClaim($logId, 'send-failed');
            return false;
        }

        // ⏳ ONLY KEPT, NOT SENT (#592). WHAT WAS WRONG: the row was recorded
        //    as e-mailed, with the address, the moment the queue took the
        //    message, and stayed so when the message later failed. Now it
        //    says "waiting" and names no address; statementMailSettled()
        //    records it as e-mailed when it has gone, or as failed.
        //    `emailedAt` is left stamped on purpose: see MAIL_WAITING.
        if (Mailer::lastIsWaiting() === true) {
            self::markStatementError($logId, self::MAIL_WAITING);

            return true;
        }

        // ✅ emailedAt was already stamped by the SEC-03 claim above —
        // only the actually-mailed address remains to record.
        $u = $db->prepare('UPDATE tblGivingStatementLog SET emailedTo = ? WHERE logID = ?');
        if ($u !== false) {
            $u->bind_param('si', $email, $logId);
            $u->execute();
            $u->close();
        }
        return true;
    }

    /**
     * 📣 The mail queue's word on a statement e-mail that was WAITING: it
     * went, or it never will (#592). MailQueue::tellOrigin() calls this;
     * nothing else should.
     *
     * Only a row that still says MAIL_WAITING is changed. When the e-mail
     * went, the row is recorded as e-mailed NOW, to the address it went to.
     * When it failed, the stamp is taken off and the row says 'send-failed',
     * exactly as a send that failed at once is recorded
     * (rollbackStatementClaim()), so a treasurer can retry it.
     *
     * @param int    $logId tblGivingStatementLog.logID.
     * @param bool   $went  True: a mail service accepted it. False: it failed or expired.
     * @param string $to    The address the message was for, as the queue held it.
     */
    public static function statementMailSettled(\mysqli $db, int $logId, bool $went, string $to): void
    {
        $waiting = self::MAIL_WAITING;
        if ($went === true) {
            $to   = mb_substr(trim($to), 0, 255);
            $stmt = $db->prepare('UPDATE tblGivingStatementLog SET emailedAt = NOW(), emailedTo = ?, errorMsg = NULL WHERE logID = ? AND errorMsg = ?');
            $stmt->bind_param('sis', $to, $logId, $waiting);
        } else {
            $failed = 'send-failed';
            $stmt   = $db->prepare('UPDATE tblGivingStatementLog SET emailedAt = NULL, errorMsg = ? WHERE logID = ? AND errorMsg = ?');
            $stmt->bind_param('sis', $failed, $logId, $waiting);
        }
        $stmt->execute();
        $stmt->close();
    }

    /**
     * Record a generate/send failure on one log row. Manual-retry-only —
     * nothing in this file ever clears a FAILURE automatically; a
     * treasurer must explicitly retry (see giving/statements-generate.php).
     * (MAIL_WAITING is written through here too. It is not a failure, and
     * statementMailSettled() replaces it by itself.)
     */
    private static function markStatementError(int $logId, string $message): void
    {
        $db = App::db();
        $stmt = $db->prepare('UPDATE tblGivingStatementLog SET errorMsg = ? WHERE logID = ?');
        if ($stmt !== false) {
            $stmt->bind_param('si', $message, $logId);
            $stmt->execute();
            $stmt->close();
        }
    }

    /**
     * SEC-03 rollback — undo a claim-then-send claim (sendStatementEmail())
     * when Mailer actually fails AFTER the atomic claim already stamped
     * `emailedAt`. Resets it back to NULL so the row is not permanently (and
     * falsely) stuck looking "sent", and records the failure in `errorMsg`.
     *
     * ⚠️ THE ROW IS NOT RETRIED BY ITSELF (#820). This used to say it "remains
     * eligible for a future retry", which read as though the scheduled job
     * would try it again — and the job never does, because it takes only rows
     * with no `errorMsg` (STATEMENTS_THE_JOB_SENDS). That is on purpose
     * (failures are retried by hand only, so a misconfiguration cannot mail
     * donors over and over): a treasurer's Retry on the statements page clears
     * `errorMsg`, and only then do the page's Email button and the job take
     * the row again.
     */
    private static function rollbackStatementClaim(int $logId, string $message): void
    {
        $db = App::db();
        $stmt = $db->prepare('UPDATE tblGivingStatementLog SET emailedAt = NULL, errorMsg = ? WHERE logID = ?');
        if ($stmt !== false) {
            $stmt->bind_param('si', $message, $logId);
            $stmt->execute();
            $stmt->close();
        }
    }

    /**
     * Whether `userID` has an active Gift Aid declaration covering `onDate`.
     */
    public static function hasActiveDeclaration(int $siteId, int $userId, string $onDate): bool
    {
        $db = App::db();
        $stmt = $db->prepare(
            'SELECT 1 FROM tblGiftAidDeclaration '
            . 'WHERE siteID = ? AND donorID = ? AND status = "active" '
            . 'AND validFrom <= ? AND (validTo IS NULL OR validTo >= ?) LIMIT 1'
        );
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('iiss', $siteId, $userId, $onDate, $onDate);
        $stmt->execute();
        $ok = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        return $ok;
    }

    // 🎯 -------------------------------------------------------------------
    // Pledge campaigns (#299 sub-feature 2)
    // -------------------------------------------------------------------

    /**
     * Resolve which campaign (and, more specifically, which pledge) a gift
     * should be attributed to. This is the ONLY code path allowed to produce
     * a `[campaignID, pledgeID]` pair — every writer of `tblGivingEntry` that
     * wants auto-attribution must call this and bind its result, never
     * derive the pair itself. Pure lookup, no writes.
     *
     * `$campaignSel` carries the treasurer's (or count-close's) choice:
     *   -1  → explicit "None" — never attribute this gift to any campaign.
     *    0  → "Auto" — attribute only if the donor holds exactly one open
     *         pledge to a campaign that is currently active and within its
     *         date window; two-or-more matches is a genuine tie, and money
     *         is never guessed into a bucket, so it resolves to no
     *         attribution (the treasurer must pick explicitly instead).
     *   >0  → an explicit campaign choice. Honoured even if the campaign is
     *         inactive or outside its date window (a deliberate treasurer
     *         override — e.g. a late cheque for a campaign that has since
     *         ended) PROVIDED the campaign belongs to this site; an invalid
     *         (wrong-site or non-existent) selection is treated as Auto.
     *
     * Anonymous gifts (`$donorId === null`) never auto-attribute (rule 0
     * needs a donor to look up pledges for) but CAN still receive an
     * explicit `campaignID` (with `pledgeID` left NULL — there is no member
     * pledge to credit).
     *
     * @return array{campaignID: ?int, pledgeID: ?int}
     */
    public static function attributeGift(int $siteId, ?int $donorId, string $donatedAt, int $campaignSel = 0): array
    {
        if ($campaignSel === -1) {
            return ['campaignID' => null, 'pledgeID' => null];
        }

        $db = App::db();

        // 🖊️ Explicit treasurer choice — validate it belongs to this site.
        if ($campaignSel > 0) {
            $explicitCampaignId = null;
            $stmt = $db->prepare('SELECT campaignID FROM tblPledgeCampaigns WHERE campaignID = ? AND siteID = ? LIMIT 1');
            if ($stmt !== false) {
                $stmt->bind_param('ii', $campaignSel, $siteId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row !== null) {
                    $explicitCampaignId = (int) $row['campaignID'];
                }
            }

            if ($explicitCampaignId !== null) {
                $pledgeId = null;
                if ($donorId !== null) {
                    $stmt = $db->prepare(
                        'SELECT pledgeID FROM tblPledges '
                        . 'WHERE siteID = ? AND userID = ? AND campaignID = ? AND status = \'open\' LIMIT 1'
                    );
                    if ($stmt !== false) {
                        $stmt->bind_param('iii', $siteId, $donorId, $explicitCampaignId);
                        $stmt->execute();
                        $prow = $stmt->get_result()->fetch_assoc();
                        $stmt->close();
                        if ($prow !== null) {
                            $pledgeId = (int) $prow['pledgeID'];
                        }
                    }
                }
                return ['campaignID' => $explicitCampaignId, 'pledgeID' => $pledgeId];
            }
            // Invalid (wrong-site or non-existent) explicit selection — fall
            // through to Auto below rather than silently discard the gift's
            // attribution.
        }

        // 🤖 Auto — only ever fires for a known donor.
        if ($donorId === null) {
            return ['campaignID' => null, 'pledgeID' => null];
        }

        $matches = [];
        $stmt = $db->prepare(
            'SELECT p.pledgeID, p.campaignID '
            . 'FROM tblPledges p '
            . 'INNER JOIN tblPledgeCampaigns c ON c.campaignID = p.campaignID '
            . 'WHERE p.siteID = ? AND p.userID = ? AND p.status = \'open\' '
            . '  AND c.isActive = 1 AND c.startDate <= ? '
            . '  AND (c.endDate IS NULL OR c.endDate >= ?)'
        );
        if ($stmt !== false) {
            $stmt->bind_param('iiss', $siteId, $donorId, $donatedAt, $donatedAt);
            $stmt->execute();
            $rs = $stmt->get_result();
            while ($r = $rs->fetch_assoc()) {
                $matches[] = $r;
            }
            $stmt->close();
        }

        if (count($matches) === 1) {
            return [
                'campaignID' => (int) $matches[0]['campaignID'],
                'pledgeID'   => (int) $matches[0]['pledgeID'],
            ];
        }

        // Zero matches (nothing open right now) or 2+ matches (an
        // unresolvable tie between multiple open pledges) both decline —
        // never guess where the money goes.
        return ['campaignID' => null, 'pledgeID' => null];
    }

    /**
     * How much a pledge is expected to have raised by `$asOf`, in integer
     * pence, given its per-instalment `$amountPence` and `$schedule`.
     *
     * Semantics (deliberate, see #299 build notes):
     *   - A one-off pledge owes its FULL amount from day one of its window
     *     (`periodsElapsed = 1`) — it counts as "behind" until paid in full.
     *   - A weekly/monthly pledge owes its first instalment as soon as its
     *     window opens (the `+ 1`), not after a full period has elapsed.
     *   - Monthly uses calendar-month arithmetic (`Y*12 + n` difference),
     *     never `daysElapsed / 30` — that would drift against real month
     *     boundaries (28-31 days).
     *
     * `$pledgeStart` = max(campaign.startDate, DATE(pledge.createdAt)) and
     * `$asOf` = min(today, campaign.endDate ?? today) — both computed by the
     * caller (they need the campaign row, which this helper deliberately
     * does not fetch, keeping it a pure date/amount function).
     */
    public static function pledgeExpectedToDate(int $amountPence, string $schedule, string $pledgeStart, string $asOf): int
    {
        $startTs = strtotime($pledgeStart);
        $asOfTs  = strtotime($asOf);
        if ($startTs === false || $asOfTs === false || $asOfTs < $startTs) {
            // Not started yet (or unparseable dates) — nothing owed yet.
            return 0;
        }

        // 🚨 A DAY IS NOT ALWAYS 86,400 SECONDS (#549's mistake 3). Both of
        //    these are bare DATES, so `strtotime()` puts them at midnight in
        //    PHP's own zone — and when a clock change falls between them the
        //    span is 23 or 25 hours short of a multiple of 86,400, so the
        //    integer division loses a day. A weekly pledge would then be a
        //    whole instalment out for the rest of its window, because
        //    `$periodsElapsed` is derived from this.
        //
        //    A date has no zone, so UTC is the honest way to read two of them:
        //    `diff()->days` then counts whole calendar days with no clock
        //    change to fall over. The monthly branch below already avoids the
        //    same trap, and its comment says why.
        $utc        = new \DateTimeZone('UTC');
        $startDay   = new \DateTimeImmutable(date('Y-m-d', $startTs) . ' 00:00:00', $utc);
        $asOfDay    = new \DateTimeImmutable(date('Y-m-d', $asOfTs) . ' 00:00:00', $utc);
        $daysElapsed = max(0, (int) $startDay->diff($asOfDay)->days);

        $periodsElapsed = match ($schedule) {
            'one-off' => 1,
            'weekly'  => intdiv($daysElapsed, 7) + 1,
            'monthly' => (
                ((int) date('Y', $asOfTs) * 12 + (int) date('n', $asOfTs))
                - ((int) date('Y', $startTs) * 12 + (int) date('n', $startTs))
            ) + 1,
            default => 1,
        };

        return $amountPence * $periodsElapsed;
    }
}
