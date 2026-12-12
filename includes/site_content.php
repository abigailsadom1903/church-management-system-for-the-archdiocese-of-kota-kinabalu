<?php
// Site-wide settings that are not parish data: the editable "About Us" section, the footer's contact details
// (superadmin/about.php) and the four "Archdiocese at a glance" figures on the Home page (superadmin/statistics.php).
// They are kept in a small JSON file, uploads/site/site-data.json (not in the database); anything never saved uses
// the defaults below.

const SITE_CONTENT_DEFAULTS = [
    'about_eyebrow' => 'Who we are',
    'about_title'   => 'Catholic Archdiocesan Centre (CAC)',
    'about_body'    => 'As we moved forward into a more connected era, the Archdiocese of Kota Kinabalu remains committed to serving our faithful through both traditional devotion and modern stewardship.',
    'about_photo'   => '',   // file name inside uploads/site/; empty = assets/images/cac.jpg
    'contact_address' => "Catholic Archdiocesan Centre (CAC)\nJalan Sang Kancil 3, Karamunsing\n88300 Kota Kinabalu Sabah",
    'contact_phone' => '088-203300 / 276006 / 211722',
    'contact_fax'   => '088-203292',
    'contact_email' => 'adkkadmin@catholicadkk.org',
    'map_query'     => 'Catholic Archdiocesan Centre, Jalan Sang Kancil 3, Karamunsing, 88300 Kota Kinabalu, Sabah',
];

// The Home page figures, in the order shown: key => [label, default value].
const SITE_STATS_DEFAULTS = [
    'population'  => ['Catholic Population', 250255],
    'parishes'    => ['Parishes', 23],
    'outstations' => ['Outstations', 284],
    'priests'     => ['Priests', 45],
];

function site_data_file(): string
{
    return dirname(__DIR__) . '/uploads/site/site-data.json';
}

/** Everything saved in the file: ['content' => [...], 'stats' => [...], 'stats_changed' => [at, by], ...]. */
function site_data(bool $fresh = false): array
{
    static $data = null;
    if ($data === null || $fresh) {
        $raw = @file_get_contents(site_data_file());
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    }
    return $data;
}

/** Saves some parts of the file (the others are kept). Returns false if it could not be written. */
function site_data_save(array $parts): bool
{
    $dir = dirname(site_data_file());
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $fh = @fopen(site_data_file(), 'c+');
    if (!$fh) return false;
    flock($fh, LOCK_EX);   // two admins saving at once must not lose each other's part
    $data = json_decode(stream_get_contents($fh) ?: '', true) ?: [];
    $data = array_replace($data, $parts);
    ftruncate($fh, 0);
    rewind($fh);
    $ok = fwrite($fh, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false;
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    site_data(true);
    return $ok;
}

/** Every About / contact value, saved or default. */
function site_content(): array
{
    $content = SITE_CONTENT_DEFAULTS;
    foreach ((array)(site_data()['content'] ?? []) as $k => $v) {
        if (array_key_exists($k, $content) && is_string($v)) $content[$k] = $v;
    }
    return $content;
}

/** The Home page figures in order: [['stat_key', 'stat_label', 'stat_value'], ...]. */
function site_stats(): array
{
    $saved = (array)(site_data()['stats'] ?? []);
    $rows = [];
    foreach (SITE_STATS_DEFAULTS as $key => [$label, $value]) {
        $rows[] = ['stat_key' => $key, 'stat_label' => $label, 'stat_value' => (int)($saved[$key] ?? $value)];
    }
    return $rows;
}

/** The About photo's path from the site root: the uploaded one if it is still there, else the original. */
function site_about_photo(): string
{
    $file = site_content()['about_photo'];
    if ($file !== '' && preg_match('/^[\w.-]+$/', $file) && is_file(dirname(__DIR__) . '/uploads/site/' . $file)) {
        return 'uploads/site/' . $file;
    }
    return 'assets/images/cac.jpg';
}
