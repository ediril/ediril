<?php
/**
 * Plugin Name: Notes List Layout
 * Description: Clean, consistent post list on /notes/ (home, archives, search) with aligned header, non-wrapping dates, excerpts for all posts, datetime on titleless posts, and automatic system dark mode.
 */

if (!defined('ABSPATH')) {
    exit;
}

function emd_notes_list_excerpt($post, $max_chars = 220) {
    $post = get_post($post);
    if (!$post) {
        return ['', false];
    }

    // Prefer manual excerpt if set; otherwise use post content.
    $raw = trim((string) $post->post_excerpt) !== ''
        ? (string) $post->post_excerpt
        : (string) $post->post_content;

    $text = wp_strip_all_tags(strip_shortcodes($raw));
    $without_urls = trim(preg_replace('#https?://\S+#i', '', $text));
    $clean = preg_replace('/\s+/u', ' ', $without_urls !== '' ? $without_urls : $text);
    $clean = trim(html_entity_decode($clean, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

    if ($clean === '') {
        if (stripos($post->post_content, 'youtube') !== false) {
            return ['Video note', false];
        }
        if (stripos($post->post_content, '<img') !== false) {
            return ['Photo note', false];
        }
        return ['', false];
    }

    $len = function_exists('mb_strlen') ? mb_strlen($clean, 'UTF-8') : strlen($clean);
    if ($len <= $max_chars) {
        return [$clean, false];
    }

    if (function_exists('mb_substr')) {
        $cut = mb_substr($clean, 0, $max_chars, 'UTF-8');
        $last_space = mb_strrpos($cut, ' ', 0, 'UTF-8');
        if ($last_space !== false && $last_space > $max_chars * 0.5) {
            $cut = mb_substr($cut, 0, $last_space, 'UTF-8');
        }
    } else {
        $cut = substr($clean, 0, $max_chars);
        $last_space = strrpos($cut, ' ');
        if ($last_space !== false && $last_space > $max_chars * 0.5) {
            $cut = substr($cut, 0, $last_space);
        }
    }

    return [rtrim($cut, " \t\n\r\0\x0B.,;:") . '…', true];
}

function emd_notes_list_render($content) {
    if (!preg_match_all('/<li\b[^>]*\bpost-(\d+)\b/', (string) $content, $matches) || empty($matches[1])) {
        return $content;
    }

    $post_ids = array_values(array_unique(array_map('intval', $matches[1])));
    $rows = [];

    foreach ($post_ids as $post_id) {
        $post = get_post($post_id);
        if (!$post) {
            continue;
        }
        $permalink = get_permalink($post_id);
        $title = trim((string) get_the_title($post_id));
        $date_iso = get_the_date(DATE_W3C, $post_id);
        $date_display = get_the_date('F j, Y', $post_id);
        [$excerpt, $truncated] = emd_notes_list_excerpt($post, $title === '' ? 240 : 200);

        if ($title !== '') {
            $excerpt_html = $excerpt !== ''
                ? '<p class="emd-note-excerpt">' . esc_html($excerpt) . '</p>'
                : '';
            $rows[] = '<li class="emd-note-row emd-note-row--titled post-' . $post_id . '">'
                . '<div class="emd-note-header">'
                . '<h2 class="emd-note-title"><a href="' . esc_url($permalink) . '">' . esc_html(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8')) . '</a></h2>'
                . '<time class="emd-note-date" datetime="' . esc_attr($date_iso) . '">' . esc_html($date_display) . '</time>'
                . '</div>'
                . $excerpt_html
                . '</li>';
        } else {
            $datetime_display = get_the_date('F j, Y · g:i A', $post_id);
            $more = $truncated
                ? ' <a class="emd-note-more" href="' . esc_url($permalink) . '">Read more &rarr;</a>'
                : '';
            $rows[] = '<li class="emd-note-row emd-note-row--micro post-' . $post_id . '">'
                . '<div class="emd-note-micro-meta">'
                . '<a class="emd-note-date-link" href="' . esc_url($permalink) . '"><time class="emd-note-date" datetime="' . esc_attr($date_iso) . '">' . esc_html($datetime_display) . '</time></a>'
                . '</div>'
                . '<p class="emd-note-excerpt emd-note-excerpt--micro">' . esc_html($excerpt) . $more . '</p>'
                . '</li>';
        }
    }

    if (empty($rows)) {
        return $content;
    }

    return '<ul class="emd-notes-list alignwide">' . "\n" . implode("\n", $rows) . "\n" . '</ul>';
}

add_filter('render_block_core/post-template', function ($content) {
    if (is_admin() || is_singular()) {
        return $content;
    }
    return emd_notes_list_render($content);
}, 20);

// Print late (priority 100) so container width, header typography, and dark mode
// CSS variables cleanly override WordPress global-styles-inline-css.
add_action('wp_head', function () {
    ?>
<style id="emd-notes-list-css">
:root {
    color-scheme: light dark;
}
body {
    --wp--style--global--wide-size: 820px;
}
header.wp-block-template-part .wp-block-site-title {
    font-size: clamp(1.5rem, 1.35rem + 0.8vw, 2rem) !important;
    font-weight: 700;
    line-height: 1.15;
    letter-spacing: -0.02em;
}
.emd-notes-list {
    list-style: none;
    margin: 1.5rem auto 2rem;
    padding: 0;
    max-width: var(--wp--style--global--wide-size, 820px);
}
.emd-note-row {
    padding: 1.25rem 0;
    border-bottom: 1px solid rgba(128, 128, 128, 0.18);
}
.emd-note-row:last-child {
    border-bottom: none;
}
.emd-note-header {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 1.5rem;
}
.emd-note-title {
    margin: 0;
    font-family: var(--wp--preset--font-family--heading, Georgia, serif);
    font-size: clamp(1.25rem, 1.25rem + ((1vw - 0.2rem) * 0.9), 1.75rem);
    font-weight: 400;
    line-height: 1.2;
    min-width: 0;
    flex: 1 1 auto;
}
.emd-note-title a {
    color: var(--wp--preset--color--contrast, inherit);
    text-decoration: none;
}
.emd-note-title a:hover {
    text-decoration: underline;
    text-underline-offset: 3px;
}
.emd-note-date {
    font-family: var(--wp--preset--font-family--body, sans-serif);
    font-size: 0.9rem;
    color: var(--wp--preset--color--contrast-2, #636363);
    white-space: nowrap;
    flex-shrink: 0;
}
.emd-note-date-link {
    text-decoration: none;
    display: inline-block;
}
.emd-note-date-link:hover .emd-note-date {
    text-decoration: underline;
}
.emd-note-micro-meta {
    margin-bottom: 0.4rem;
}
.emd-note-excerpt {
    margin: 0.45rem 0 0;
    font-family: var(--wp--preset--font-family--body, sans-serif);
    font-size: 0.95rem;
    line-height: 1.55;
    color: var(--wp--preset--color--contrast-2, #555);
    max-width: 68ch;
}
.emd-note-excerpt--micro {
    margin: 0;
    color: var(--wp--preset--color--contrast, inherit);
    border-left: 2px solid rgba(128, 128, 128, 0.35);
    padding-left: 0.9rem;
}
.emd-note-more {
    white-space: nowrap;
    font-size: 0.9em;
    color: var(--wp--preset--color--contrast-2, #636363);
    text-decoration: none;
}
.emd-note-more:hover {
    color: var(--wp--preset--color--contrast, inherit);
    text-decoration: underline;
}
@media (max-width: 640px) {
    .emd-note-header {
        flex-direction: column;
        gap: 0.25rem;
    }
}
@media (prefers-color-scheme: dark) {
    :root,
    body {
        --wp--preset--color--base: #111315;
        --wp--preset--color--base-2: #1a1d21;
        --wp--preset--color--contrast: #e8eaed;
        --wp--preset--color--contrast-2: #9aa0a6;
        --wp--preset--color--contrast-3: #33383f;
    }
    html,
    body {
        background-color: var(--wp--preset--color--base);
        color: var(--wp--preset--color--contrast);
    }
    .wp-block-navigation__responsive-container.is-menu-open {
        background-color: var(--wp--preset--color--base) !important;
        color: var(--wp--preset--color--contrast) !important;
    }
    input,
    textarea,
    select {
        background-color: var(--wp--preset--color--base-2);
        color: var(--wp--preset--color--contrast);
        border-color: var(--wp--preset--color--contrast-3);
    }
    .wp-block-code,
    pre {
        background-color: var(--wp--preset--color--base-2);
        border-color: var(--wp--preset--color--contrast-3);
    }
    .wp-block-quote {
        border-color: var(--wp--preset--color--contrast-3);
    }
    .emd-note-row {
        border-bottom-color: rgba(255, 255, 255, 0.1);
    }
    .emd-note-excerpt--micro {
        border-left-color: rgba(255, 255, 255, 0.25);
    }
}
</style>
    <?php
}, 100);
