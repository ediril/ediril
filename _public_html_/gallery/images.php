<?php
// Shared by the gallery and the site's front page so both agree on which images exist and their order.

const GALLERY_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

// Each folder in static/ is a gallery tab. Returns folder => filenames in reverse natural order
// (206_… before 10_… before 2_…), folders alphabetical so the first one is the default tab.
// An image's page URL is its filename without the extension, so files that differ only by extension
// (x.png next to x.jpg) are one image; the extension listed first in GALLERY_IMAGE_EXTENSIONS wins.
function gallery_groups() {
    $groups = [];
    foreach (glob(__DIR__ . '/static/*', GLOB_ONLYDIR) as $dir) {
        $by_name = [];
        foreach (scandir($dir) as $file) {
            $rank = array_search(strtolower(pathinfo($file, PATHINFO_EXTENSION)), GALLERY_IMAGE_EXTENSIONS, true);
            $name = pathinfo($file, PATHINFO_FILENAME);
            if ($file[0] !== '.' && $rank !== false && (!isset($by_name[$name]) || $rank < $by_name[$name]['rank'])) {
                $by_name[$name] = ['file' => $file, 'rank' => $rank];
            }
        }
        $files = array_column($by_name, 'file');
        usort($files, fn($a, $b) => strnatcasecmp($b, $a));
        if ($files) {
            $groups[basename($dir)] = $files;
        }
    }
    return $groups;
}

// URL path of an image file relative to the gallery root.
function gallery_image_path($folder, $file) {
    return 'static/' . rawurlencode($folder) . '/' . rawurlencode($file);
}

// URL path of an image's own page relative to the gallery root, e.g. abstract/206_s0.77_7b530af9.
function gallery_page_path($folder, $file) {
    return rawurlencode($folder) . '/' . rawurlencode(pathinfo($file, PATHINFO_FILENAME));
}

// Human-readable label for a gallery folder (e.g. "abstract" -> "Abstract").
function gallery_group_label($folder) {
    return ucwords(str_replace(['-', '_'], ' ', $folder));
}

// Unique, human-readable metadata for a single artwork derived from its folder, filename, and
// 1-based catalog number (counted oldest-first so numbers stay stable as new works are added).
function gallery_artwork_meta($folder, $file, $catalog_number, $width = null, $height = null) {
    $slug = pathinfo($file, PATHINFO_FILENAME);
    $collection = gallery_group_label($folder);
    $singular = match (strtolower($folder)) {
        'abstract' => 'Abstract Artwork',
        'drawings' => 'Drawing',
        default => $collection . ' Artwork',
    };

    $date_iso = null;
    $date_human = null;

    if (preg_match('/^(\d{2})(\d{2})(\d{2})-\d{6}_IMG_(\d+)$/', $slug, $m)) {
        $date_iso = "20{$m[1]}-{$m[2]}-{$m[3]}";
        $ts = strtotime($date_iso);
        $date_human = $ts ? date('F j, Y', $ts) : $date_iso;
        $code = $m[4];
    } elseif (preg_match('/^(\d{4}-[0-9a-f]+)_/i', $slug, $m)) {
        $code = $m[1];
    } else {
        $code = strlen($slug) > 20 ? substr($slug, 0, 20) : $slug;
    }

    $title = "{$singular} #{$catalog_number} ({$code})";
    $alt = "Original " . strtolower($singular) . " #{$catalog_number} ({$code}) by Emrah Diril"
        . ($date_human ? ", {$date_human}" : '');

    $dims = ($width && $height) ? " ({$width}×{$height}px)" : '';
    $created = $date_human ? ", created {$date_human}" : '';
    $description = "Original " . strtolower($singular) . " #{$catalog_number} ({$code}) by Emrah Diril{$created}{$dims}. Part of the {$collection} collection in Emrah Diril's art gallery.";

    return [
        'slug' => $slug,
        'code' => $code,
        'collection' => $collection,
        'title' => $title,
        'alt' => $alt,
        'description' => $description,
        'date_iso' => $date_iso,
        'date_human' => $date_human,
        'catalog_number' => $catalog_number,
    ];
}
