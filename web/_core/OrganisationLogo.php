<?php
// Path: _core/OrganisationLogo.php
/**
 * -----------------------------------------------------------------------------
 * An organisation's uploaded logo 🖼️
 * -----------------------------------------------------------------------------
 * The ONE place that knows how an uploaded logo is checked, stored and
 * addressed. Admin → Organisations stores one; `brand/logo` serves it;
 * Site::branding('logo') asks for its address.
 *
 * `tblSites.logoPath` holds either what it always held (a typed path such as
 * /assets/images/logo.svg, still used exactly as before) or, for an uploaded
 * logo, the word "upload:" and the stored file's name. A name and not an
 * address is stored because the address depends on how organisations are told
 * apart (Site::url() may put an organisation's key in front of it), and an
 * address written into the database would go wrong the day that changed.
 *
 * WHAT IT DOES NOT DO: delete an older logo when a new one replaces it. The
 * files are small, and a database backup from last week still names the old
 * one, so removing it would leave a restored portal with a broken picture.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class OrganisationLogo
{
    /** What an uploaded logo's `logoPath` starts with. */
    public const PREFIX = 'upload:';

    public const MAX_BYTES = 2097152;

    /**
     * Sniffed type => the extension the file is stored under. SVG is
     * deliberately absent: an SVG is a document that can carry script, and
     * this file is served from the portal's own address to anybody.
     */
    public const TYPES = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ];

    /** The only shape of name ever stored, and the only shape ever looked for on disk. */
    public const NAME_PATTERN = '/\A[a-f0-9]{32}\.(png|jpg|webp)\z/';

    public static function folder(): string
    {
        return PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'brand';
    }

    /**
     * The file name inside a stored `logoPath`, or null when the value is not
     * an uploaded logo (a typed path, or anything malformed).
     */
    public static function nameIn(string $logoPath): ?string
    {
        if (str_starts_with($logoPath, self::PREFIX) === false) {
            return null;
        }
        $name = substr($logoPath, strlen(self::PREFIX));

        return preg_match(self::NAME_PATTERN, $name) === 1 ? $name : null;
    }

    /**
     * The address a browser loads for this stored `logoPath`; null when it is
     * an upload whose file is not there, so the caller shows the standard
     * logo and not a broken picture. A typed path comes back unchanged.
     */
    public static function addressFor(string $logoPath): ?string
    {
        if (str_starts_with($logoPath, self::PREFIX) === false) {
            return $logoPath === '' ? null : $logoPath;
        }
        $name = self::nameIn($logoPath);
        if ($name === null || is_file(self::folder() . DIRECTORY_SEPARATOR . $name) === false) {
            return null;
        }

        return Site::url('brand/logo') . '?f=' . $name;
    }

    /**
     * Judge one entry of $_FILES without changing anything.
     *
     * @param mixed $file The entry, or null when the form sent none.
     *
     * @return array{chosen:bool, why:?string, extension:string} `chosen` is
     *         false when no file was picked at all; `why` is the refusal in
     *         plain English, or null when the file can be stored.
     */
    public static function judge(mixed $file): array
    {
        $no = static fn (string $why): array => ['chosen' => true, 'why' => $why, 'extension' => ''];
        if (is_array($file) === false) {
            return ['chosen' => false, 'why' => null, 'extension' => ''];
        }
        $error = $file['error'] ?? null;
        if (is_int($error) === false) {
            return $no('Choose one logo file. Nothing was saved.');
        }
        if ($error === UPLOAD_ERR_NO_FILE) {
            return ['chosen' => false, 'why' => null, 'extension' => ''];
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return $no('That logo file is too big. A logo can be 2 MB at most; choose a smaller copy of it. Nothing was saved.');
        }
        if ($error !== UPLOAD_ERR_OK) {
            return $no('The logo file did not arrive whole, so nothing was saved. Choose it again and press Save.');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || is_uploaded_file($tmp) === false) {
            return $no('The logo file did not arrive whole, so nothing was saved. Choose it again and press Save.');
        }
        $size = filesize($tmp);
        if ($size === false || $size === 0) {
            return $no('That logo file is empty. Choose another. Nothing was saved.');
        }
        if ($size > self::MAX_BYTES) {
            return $no('That logo file is too big. A logo can be 2 MB at most; choose a smaller copy of it. Nothing was saved.');
        }
        if (class_exists(\finfo::class) === false) {
            return $no('This server cannot check what kind of file that is (PHP\'s fileinfo extension is missing), so logos cannot be uploaded here. Ask your hosting company to switch it on. Nothing was saved.');
        }
        // The kind is read from the file's own bytes. Its name and the type
        // the browser claims for it are both chosen by the sender.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (is_string($mime) === false || isset(self::TYPES[$mime]) === false) {
            return $no($mime === 'image/svg+xml'
                ? 'An SVG file cannot be used as the logo, because an SVG can carry program code. Save the logo as a PNG, JPEG or WebP picture and choose that. Nothing was saved.'
                : 'That file is not a PNG, JPEG or WebP picture, so it cannot be the logo. Choose a picture in one of those three formats. Nothing was saved.');
        }

        return ['chosen' => true, 'why' => null, 'extension' => self::TYPES[$mime]];
    }

    /**
     * Put a judged upload into the logo folder under a new random name.
     *
     * @return string|null The value for `tblSites.logoPath`, or null when the
     *                     file could not be stored.
     */
    public static function store(string $tmpName, string $extension): ?string
    {
        $folder = self::folder();
        if (is_dir($folder) === false && @mkdir($folder, 0755, true) === false && is_dir($folder) === false) {
            return null;
        }
        $name = bin2hex(random_bytes(16)) . '.' . $extension;
        if (@move_uploaded_file($tmpName, $folder . DIRECTORY_SEPARATOR . $name) === false) {
            return null;
        }

        return self::PREFIX . $name;
    }

    /** Take back a file stored a moment ago, when the database write that would have named it failed. */
    public static function discard(string $logoPath): void
    {
        $name = self::nameIn($logoPath);
        if ($name !== null) {
            @unlink(self::folder() . DIRECTORY_SEPARATOR . $name);
        }
    }
}
