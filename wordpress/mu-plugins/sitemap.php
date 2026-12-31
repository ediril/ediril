<?php
/**
 * Plugin Name: Lean sitemap
 * Description: Keep wp-sitemap.xml focused on posts and pages by removing author and taxonomy archives.
 */

// On a single-author blog, author and category sitemaps only duplicate the
// post list (and the author archive exposes the WordPress login username).
// Keep 'posts' (which covers posts plus the /notes/ index under pages).
add_filter('wp_sitemaps_add_provider', function ($provider, $name) {
    if ($name === 'users' || $name === 'taxonomies') {
        return false;
    }
    return $provider;
}, 10, 2);
