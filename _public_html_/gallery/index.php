<?php
require_once __DIR__ . '/images.php';

const IMAGES_PER_PAGE = 9;
const CANONICAL_ORIGIN = 'https://emrahdiril.com';

define('BASE', rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/');

function escape_html($string) {
    return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
}

function get_asset_url($asset_path) {
    return BASE . 'static/' . $asset_path . '?v=' . filemtime(__DIR__ . '/static/' . $asset_path);
}

function group_label($folder) {
    return gallery_group_label($folder);
}

function canonical_url($path) {
    return CANONICAL_ORIGIN . $path;
}

function grid_url($folder, $page = 1, $shuffle = null) {
    $query = array_filter([
        'g' => $folder === DEFAULT_GROUP ? null : $folder,
        'page' => $page > 1 ? $page : null,
        'shuffle' => $shuffle,
    ], fn($v) => $v !== null);
    return BASE . ($query ? '?' . http_build_query($query) : '');
}

function page_url($folder, $file, $shuffle = null) {
    $url = BASE . gallery_page_path($folder, $file);
    return $shuffle !== null ? $url . '?shuffle=' . rawurlencode($shuffle) : $url;
}

// Same seed, same order, so a shuffled visit can page back and forth through one random order.
function shuffled($files, $seed) {
    $keys = array_map(fn($file) => md5("$seed/$file"), $files);
    array_multisort($keys, $files);
    return $files;
}

function redirect($url, $status = 301) {
    header("Location: $url", true, $status);
    exit;
}

function not_found() {
    http_response_code(404);
    $full_title = '404 - Page Not Found - Emrah Diril Gallery';
    $robots = 'noindex';
    include __DIR__ . '/templates/404.php';
    exit;
}

function render_sitemap($canonical_groups, $catalog_numbers) {
    header('Content-Type: application/xml; charset=UTF-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
    echo '        xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

    foreach ($canonical_groups as $folder => $files) {
        $latest_mtime = 0;
        foreach ($files as $file) {
            $mtime = @filemtime(__DIR__ . "/static/$folder/$file") ?: 0;
            if ($mtime > $latest_mtime) {
                $latest_mtime = $mtime;
            }
        }

        $group_url = canonical_url(grid_url($folder, 1));
        echo "  <url>\n";
        echo '    <loc>' . escape_html($group_url) . "</loc>\n";
        if ($latest_mtime > 0) {
            echo '    <lastmod>' . gmdate('Y-m-d', $latest_mtime) . "</lastmod>\n";
        }
        echo "  </url>\n";

        foreach ($files as $file) {
            $img_page = canonical_url(page_url($folder, $file));
            $img_loc = canonical_url(BASE . gallery_image_path($folder, $file));
            $meta = gallery_artwork_meta($folder, $file, $catalog_numbers[$folder][$file]);
            $mtime = @filemtime(__DIR__ . "/static/$folder/$file") ?: 0;

            echo "  <url>\n";
            echo '    <loc>' . escape_html($img_page) . "</loc>\n";
            if ($mtime > 0) {
                echo '    <lastmod>' . gmdate('Y-m-d', $mtime) . "</lastmod>\n";
            }
            echo "    <image:image>\n";
            echo '      <image:loc>' . escape_html($img_loc) . "</image:loc>\n";
            echo '      <image:title>' . escape_html($meta['title']) . "</image:title>\n";
            echo '      <image:caption>' . escape_html($meta['alt']) . "</image:caption>\n";
            echo "    </image:image>\n";
            echo "  </url>\n";
        }
    }

    echo "</urlset>\n";
    exit;
}

$canonical_groups = gallery_groups();
define('DEFAULT_GROUP', array_key_first($canonical_groups));

// Assign stable 1-based catalog numbers (oldest = #1) from the canonical unshuffled order.
$catalog_numbers = [];
foreach ($canonical_groups as $folder => $files) {
    $count = count($files);
    foreach ($files as $i => $file) {
        $catalog_numbers[$folder][$file] = $count - $i;
    }
}

$request_uri = $_SERVER['REQUEST_URI'] ?? BASE;
$request_path = parse_url($request_uri, PHP_URL_PATH) ?? BASE;
$request_query = parse_url($request_uri, PHP_URL_QUERY);

// Validate ?shuffle= param if present: valid values are 'off' or 1..999999999.
$has_shuffle_param = array_key_exists('shuffle', $_GET);
$raw_shuffle = $_GET['shuffle'] ?? null;
$valid_shuffle_param = match (true) {
    $raw_shuffle === 'off' => 'off',
    is_string($raw_shuffle) && (bool) preg_match('/^[1-9]\d{0,8}$/', $raw_shuffle) => $raw_shuffle,
    default => null,
};

if ($request_path === rtrim(BASE, '/')) {
    $params = [];
    if ($request_query !== null && $request_query !== '') {
        parse_str($request_query, $params);
    }
    $target_group = array_key_exists($params['g'] ?? '', $canonical_groups) ? $params['g'] : DEFAULT_GROUP;
    $target_page = (isset($params['page']) && preg_match('/^[1-9]\d*$/', (string) $params['page'])) ? (int) $params['page'] : 1;
    redirect(grid_url($target_group, $target_page, $valid_shuffle_param));
}
if (!str_starts_with($request_path, BASE)) {
    not_found();
}

$rel_path = substr($request_path, strlen(BASE));
if ($rel_path === 'sitemap.xml') {
    render_sitemap($canonical_groups, $catalog_numbers);
}

$trimmed_rel = rtrim($rel_path, '/');
$segments = $trimmed_rel === '' ? [''] : array_map('rawurldecode', explode('/', $trimmed_rel));

if ($segments === [''] || $segments === ['index.php']) {
    if (isset($_GET['g']) && !array_key_exists($_GET['g'], $canonical_groups)) {
        not_found();
    }
    $current_group = $_GET['g'] ?? DEFAULT_GROUP;
    $canonical_files = $current_group === null ? [] : $canonical_groups[$current_group];
    $total_pages = max(1, (int) ceil(count($canonical_files) / IMAGES_PER_PAGE));

    if (isset($_GET['page'])) {
        if (!is_string($_GET['page']) || !preg_match('/^[1-9]\d*$/', $_GET['page'])) {
            redirect(grid_url($current_group, 1, $valid_shuffle_param));
        }
        $current_page = (int) $_GET['page'];
        if (count($canonical_files) > 0 && $current_page > $total_pages) {
            not_found();
        }
    } else {
        $current_page = 1;
    }

    // Normalize non-canonical grid URLs (/gallery/index.php, ?g=abstract, ?page=1, invalid ?shuffle=).
    $expected_grid_uri = grid_url($current_group, $current_page, $valid_shuffle_param);
    if ($request_uri !== $expected_grid_uri) {
        redirect($expected_grid_uri);
    }

    // Reshuffle fresh on every load/refresh of page 1 when no ?shuffle= param is set.
    // Page 2+ without ?shuffle= stays deterministic for crawlers.
    if ($valid_shuffle_param === 'off') {
        $shuffle_seed = null;
    } elseif ($valid_shuffle_param !== null) {
        $shuffle_seed = $valid_shuffle_param;
    } elseif ($current_page === 1) {
        $shuffle_seed = (string) random_int(1, 999999999);
    } else {
        $shuffle_seed = null;
    }
    define('SHUFFLE', $shuffle_seed);

    // Carried by client-side clicks in script.js so HTML <a href> links stay clean for search engines.
    $client_shuffle = SHUFFLE ?? ($valid_shuffle_param === 'off' ? 'off' : null);

    $groups = SHUFFLE
        ? array_map(fn($files) => shuffled($files, SHUFFLE), $canonical_groups)
        : $canonical_groups;
    $group_files = $current_group === null ? [] : $groups[$current_group];

    $images = array_map(function ($file) use ($current_group, $catalog_numbers) {
        $meta = gallery_artwork_meta($current_group, $file, $catalog_numbers[$current_group][$file]);
        return [
            'src' => BASE . gallery_image_path($current_group, $file),
            'href' => page_url($current_group, $file),
            'alt' => $meta['alt'],
        ];
    }, array_slice($group_files, ($current_page - 1) * IMAGES_PER_PAGE, IMAGES_PER_PAGE));

    $canonical_grid_path = grid_url($current_group, $current_page);
    $group_name_label = $current_group !== null ? group_label($current_group) : 'Gallery';
    $full_title = $current_page > 1
        ? "{$group_name_label} (Page {$current_page}) - Emrah Diril Gallery"
        : "{$group_name_label} - Emrah Diril Gallery";
    $meta_description = "Original " . strtolower($group_name_label) . " by Emrah Diril — "
        . count($canonical_files) . " works"
        . ($current_page > 1 ? ", page {$current_page} of {$total_pages}" : '') . ".";
    $canonical = canonical_url($canonical_grid_path);
    $robots = $has_shuffle_param ? 'noindex, follow' : null;
    $rel_prev = $current_page > 1 ? canonical_url(grid_url($current_group, $current_page - 1)) : null;
    $rel_next = $current_page < $total_pages ? canonical_url(grid_url($current_group, $current_page + 1)) : null;
    $og = [
        'title' => $full_title,
        'description' => $meta_description,
        'url' => $canonical,
        'image' => isset($images[0]) ? canonical_url($images[0]['src']) : null,
    ];

    include __DIR__ . '/templates/index.php';
    exit;
}

if (!isset($canonical_groups[$segments[0]])) {
    not_found();
}
$folder = $segments[0];

if (count($segments) === 1) {
    redirect(grid_url($folder, 1, $valid_shuffle_param));
}

$canonical_index = count($segments) === 2
    ? array_search($segments[1], array_map(fn($file) => pathinfo($file, PATHINFO_FILENAME), $canonical_groups[$folder]), true)
    : false;
if ($canonical_index === false) {
    not_found();
}

$file = $canonical_groups[$folder][$canonical_index];
$canonical_image_path = page_url($folder, $file);

// 301 redirect trailing slashes, invalid ?shuffle= values, or extra query parameters.
$extra_params = array_diff_key($_GET, ['shuffle' => true]);
$invalid_shuffle = $has_shuffle_param && $valid_shuffle_param === null;
if (str_ends_with($request_path, '/') || !empty($extra_params) || $invalid_shuffle) {
    redirect(page_url($folder, $file, $valid_shuffle_param));
}

// Only shuffle image pages when explicitly requested via ?shuffle=<seed>, so direct/crawler hits stay deterministic.
$shuffle_seed = ($valid_shuffle_param !== null && $valid_shuffle_param !== 'off') ? $valid_shuffle_param : null;
define('SHUFFLE', $shuffle_seed);
$client_shuffle = SHUFFLE ?? ($valid_shuffle_param === 'off' ? 'off' : null);

$files = SHUFFLE ? shuffled($canonical_groups[$folder], SHUFFLE) : $canonical_groups[$folder];
$index = array_search($file, $files, true);

[$width, $height] = getimagesize(__DIR__ . "/static/$folder/$file") ?: [1, 1];
$meta = gallery_artwork_meta($folder, $file, $catalog_numbers[$folder][$file], $width, $height);

$image = [
    'src' => BASE . gallery_image_path($folder, $file),
    'alt' => $meta['alt'],
    'title' => $meta['title'],
    'collection' => $meta['collection'],
    'date_human' => $meta['date_human'],
    'position' => $index + 1,
    'count' => count($files),
    'width' => $width,
    'height' => $height,
];

$prev_url = isset($files[$index - 1]) ? page_url($folder, $files[$index - 1]) : null;
$next_url = isset($files[$index + 1]) ? page_url($folder, $files[$index + 1]) : null;
$next_image_src = isset($files[$index + 1]) ? BASE . gallery_image_path($folder, $files[$index + 1]) : null;
$back_url = grid_url($folder, intdiv($index, IMAGES_PER_PAGE) + 1);

$page_title = $meta['collection'];
$full_title = "{$meta['title']} - Emrah Diril Gallery";
$meta_description = $meta['description'];
$canonical = canonical_url($canonical_image_path);
$robots = $has_shuffle_param ? 'noindex, follow' : null;
$og = [
    'title' => $full_title,
    'description' => $meta['description'],
    'url' => $canonical,
    'image' => canonical_url($image['src']),
];

$json_ld = [
    '@context' => 'https://schema.org',
    '@type' => 'VisualArtwork',
    'name' => $meta['title'],
    'description' => $meta['description'],
    'url' => $canonical,
    'image' => [
        '@type' => 'ImageObject',
        'url' => canonical_url($image['src']),
        'contentUrl' => canonical_url($image['src']),
        'width' => $width,
        'height' => $height,
        'caption' => $meta['alt'],
    ],
    'creator' => [
        '@type' => 'Person',
        'name' => 'Emrah Diril',
        'url' => CANONICAL_ORIGIN,
    ],
    'isPartOf' => [
        '@type' => 'CollectionPage',
        'name' => "{$meta['collection']} - Emrah Diril Gallery",
        'url' => canonical_url(grid_url($folder, 1)),
    ],
];
if ($meta['date_iso']) {
    $json_ld['dateCreated'] = $meta['date_iso'];
}

include __DIR__ . '/templates/image.php';
