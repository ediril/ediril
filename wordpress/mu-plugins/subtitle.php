<?php
/**
 * Plugin Name: Post subtitle
 * Description: Optional searchable subtitle for posts. Shown under the post title, and used as the page's <title> tag.
 */

// The subtitle is a plain post meta field, readable and writable through the
// REST API so wpsync can sync it. Posts without one behave as before.
add_action('init', function () {
    register_post_meta('post', 'subtitle', [
        'type' => 'string',
        'single' => true,
        'default' => '',
        'show_in_rest' => true,
        'sanitize_callback' => 'sanitize_text_field',
    ]);
});

function emd_post_subtitle($post = null) {
    $post = get_post($post);
    return $post ? trim((string) get_post_meta($post->ID, 'subtitle', true)) : '';
}

// The subtitle is written to be found in search, so it becomes the <title>.
// WordPress still appends the site name.
add_filter('document_title_parts', function ($parts) {
    if (is_singular('post')) {
        $subtitle = emd_post_subtitle(get_queried_object_id());
        if ($subtitle !== '') {
            $parts['title'] = $subtitle;
        }
    }
    return $parts;
});

// Show the subtitle under the post's own title on its page. Post titles in
// lists (related posts, archives) sit inside a query loop and are skipped.
add_filter('render_block_core/post-title', function ($content, $block, $instance) {
    if (!is_singular('post') || isset($instance->context['queryId'])) {
        return $content;
    }
    $postId = $instance->context['postId'] ?? 0;
    if ((int) $postId !== get_queried_object_id()) {
        return $content;
    }
    $subtitle = emd_post_subtitle($postId);
    if ($subtitle === '') {
        return $content;
    }
    return $content . '<p class="post-subtitle">' . esc_html($subtitle) . '</p>';
}, 10, 3);

add_action('wp_head', function () {
    if (!is_singular('post') || emd_post_subtitle(get_queried_object_id()) === '') {
        return;
    }
    echo '<style>.post-subtitle{margin-top:0.5rem;font-size:var(--wp--preset--font-size--large);line-height:1.4;color:var(--wp--preset--color--contrast-2,inherit);}</style>' . "\n";
});
