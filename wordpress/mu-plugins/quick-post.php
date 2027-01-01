<?php
/**
 * Plugin Name: Quick Post Composer
 * Description: Private X/Twitter-style composer at /notes/wp-admin/quick-post (404 when logged out) for publishing titleless posts with rich text, images, YouTube & X embeds, and link preview cards.
 */

if (!defined('ABSPATH')) {
    exit;
}

const EMD_QP_SLUG = 'wp-admin/quick-post';
const EMD_QP_REST_NS = 'emd-quick-post/v1';

// WordPress core registers twitter.com oEmbed but not x.com; register x.com so
// native embed blocks render X posts via X's official publish.x.com oEmbed API.
add_action('init', function () {
    wp_oembed_add_provider(
        '#https?://(?:www\.|mobile\.)?x\.com/[A-Za-z0-9_]{1,15}/status(?:es)?/\d+(?:[/?].*)?$#i',
        'https://publish.x.com/oembed',
        true
    );
});

// Make X/Twitter embeds follow the visitor's OS dark mode setting by setting
// data-theme="dark" synchronously before platform.x.com/widgets.js hydrates them.
add_filter('embed_oembed_html', function ($html) {
    if (!is_string($html) || !str_contains($html, 'twitter-tweet')) {
        return $html;
    }
    $theme_js = '<script>(function(){if(window.matchMedia&&window.matchMedia("(prefers-color-scheme: dark)").matches){document.querySelectorAll("blockquote.twitter-tweet:not([data-theme])").forEach(function(b){b.setAttribute("data-theme","dark");});}})();</script>';
    if (preg_match('#<script\b[^>]*platform\.(?:x|twitter)\.com/widgets\.js#i', $html)) {
        return preg_replace(
            '#(<script\b[^>]*platform\.(?:x|twitter)\.com/widgets\.js)#i',
            $theme_js . "\n$1",
            $html,
            1
        );
    }
    return $html . "\n" . $theme_js;
}, 20);

/**
 * Helper: extract plain-text snippet from a post's content (used for <title>
 * and listing rows when a post has no title).
 */
function emd_qp_text_snippet($post, $max_chars = 80) {
    $post = get_post($post);
    if (!$post) {
        return '';
    }
    $text = wp_strip_all_tags(strip_shortcodes((string) $post->post_content));
    // Remove bare URLs when other text exists so titles read naturally.
    $without_urls = trim(preg_replace('#https?://\S+#i', '', $text));
    $clean = preg_replace('/\s+/u', ' ', $without_urls !== '' ? $without_urls : $text);
    $clean = trim(html_entity_decode($clean, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($clean === '') {
        if (stripos($post->post_content, 'youtube') !== false) {
            return 'Video note';
        }
        if (stripos($post->post_content, '<img') !== false) {
            return 'Photo note';
        }
        return 'Note';
    }
    if (function_exists('mb_strlen') && mb_strlen($clean, 'UTF-8') > $max_chars) {
        $cut = mb_substr($clean, 0, $max_chars, 'UTF-8');
        $last_space = mb_strrpos($cut, ' ', 0, 'UTF-8');
        if ($last_space !== false && $last_space > $max_chars * 0.5) {
            $cut = mb_substr($cut, 0, $last_space, 'UTF-8');
        }
        return rtrim($cut, " \t\n\r\0\x0B.,;:") . '…';
    }
    if (strlen($clean) > $max_chars) {
        $cut = substr($clean, 0, $max_chars);
        $last_space = strrpos($cut, ' ');
        if ($last_space !== false && $last_space > $max_chars * 0.5) {
            $cut = substr($cut, 0, $last_space);
        }
        return rtrim($cut, " \t\n\r\0\x0B.,;:") . '…';
    }
    return $clean;
}

/**
 * Helper: extract YouTube video ID from common YouTube URL formats.
 */
function emd_qp_youtube_id($url) {
    $parts = wp_parse_url($url);
    if (!$parts || empty($parts['host'])) {
        return null;
    }
    $host = strtolower(preg_replace('/^www\./', '', $parts['host']));
    $path = $parts['path'] ?? '';

    if ($host === 'youtu.be') {
        if (preg_match('#^/([A-Za-z0-9_-]{11})(?:[/?]|$)#', $path, $m)) {
            return $m[1];
        }
    } elseif (in_array($host, ['youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtube-nocookie.com'], true)) {
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $q);
            if (!empty($q['v']) && preg_match('/^[A-Za-z0-9_-]{11}$/', (string) $q['v'])) {
                return $q['v'];
            }
        }
        if (preg_match('#^/(?:shorts|embed|live|v)/([A-Za-z0-9_-]{11})(?:[/?]|$)#', $path, $m)) {
            return $m[1];
        }
    }
    return null;
}

/**
 * Helper: parse an X/Twitter status URL into a canonical x.com URL + metadata.
 */
function emd_qp_x_status($url) {
    $parts = wp_parse_url($url);
    if (!$parts || empty($parts['host'])) {
        return null;
    }
    $host = strtolower(preg_replace('/^(?:www\.|mobile\.)/', '', $parts['host']));
    if ($host !== 'x.com' && $host !== 'twitter.com') {
        return null;
    }
    $path = $parts['path'] ?? '';
    if (preg_match('#^/([A-Za-z0-9_]{1,15})/status(?:es)?/(\d+)(?:[/?]|$)#i', $path, $m)) {
        return [
            'id' => $m[2],
            'handle' => $m[1],
            'url' => 'https://x.com/' . $m[1] . '/status/' . $m[2],
        ];
    }
    if (preg_match('#^/i/web/status/(\d+)(?:[/?]|$)#i', $path, $m)) {
        return [
            'id' => $m[1],
            'handle' => '',
            'url' => 'https://x.com/i/web/status/' . $m[1],
        ];
    }
    return null;
}

/**
 * Helper: check if a URL clearly points to an image (by extension or X pbs.twimg.com media path).
 */
function emd_qp_is_image_url($url) {
    $parts = wp_parse_url($url);
    if (!$parts || empty($parts['host'])) {
        return false;
    }
    $path = strtolower($parts['path'] ?? '');
    if (preg_match('/\.(?:jpe?g|png|gif|webp|avif)$/i', $path)) {
        return true;
    }
    $host = strtolower($parts['host']);
    if ($host === 'pbs.twimg.com' && str_starts_with($path, '/media/')) {
        return true;
    }
    return false;
}

/**
 * Helper: resolve a potentially relative URL (such as og:image) against a base URL.
 */
function emd_qp_resolve_url($maybe_relative, $base_url) {
    $maybe_relative = trim((string) $maybe_relative);
    if ($maybe_relative === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $maybe_relative)) {
        return $maybe_relative;
    }
    $base = wp_parse_url($base_url);
    if (!$base || empty($base['scheme']) || empty($base['host'])) {
        return '';
    }
    $port = !empty($base['port']) ? ':' . $base['port'] : '';
    if (str_starts_with($maybe_relative, '//')) {
        return $base['scheme'] . ':' . $maybe_relative;
    }
    if (str_starts_with($maybe_relative, '/')) {
        return $base['scheme'] . '://' . $base['host'] . $port . $maybe_relative;
    }
    $dir = preg_replace('#/[^/]*$#', '/', $base['path'] ?? '/');
    return $base['scheme'] . '://' . $base['host'] . $port . $dir . $maybe_relative;
}

/**
 * Helper: parse Open Graph / Twitter Card / HTML metadata from an HTML string.
 */
function emd_qp_parse_html_meta($html, $page_url) {
    $meta = [
        'title' => '',
        'description' => '',
        'image' => '',
        'site_name' => '',
    ];

    $head = $html;
    if (preg_match('#<head\b[^>]*>(.*?)</head>#is', $html, $hm)) {
        $head = $hm[1];
    } elseif (strlen($html) > 65536) {
        $head = substr($html, 0, 65536);
    }

    $tags = [];
    if (preg_match_all('#<meta\b[^>]+>#i', $head, $matches)) {
        foreach ($matches[0] as $tag) {
            $key = '';
            $content = '';
            if (preg_match('/\b(?:property|name)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $km)) {
                $key = strtolower(trim($km[1] !== '' ? $km[1] : ($km[2] !== '' ? $km[2] : $km[3])));
            }
            if (preg_match('/\bcontent\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/is', $tag, $cm)) {
                $content = trim($cm[1] !== '' ? $cm[1] : $cm[2]);
            }
            if ($key !== '' && $content !== '' && !isset($tags[$key])) {
                $tags[$key] = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
    }

    $meta['title'] = $tags['og:title'] ?? $tags['twitter:title'] ?? '';
    if ($meta['title'] === '' && preg_match('#<title\b[^>]*>(.*?)</title>#is', $head, $tm)) {
        $meta['title'] = trim(html_entity_decode(wp_strip_all_tags($tm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    $meta['description'] = $tags['og:description'] ?? $tags['twitter:description'] ?? $tags['description'] ?? '';
    $raw_image = $tags['og:image:secure_url'] ?? $tags['og:image'] ?? $tags['twitter:image'] ?? $tags['twitter:image:src'] ?? '';
    $meta['image'] = emd_qp_resolve_url($raw_image, $page_url);
    $meta['site_name'] = $tags['og:site_name'] ?? '';

    return $meta;
}

/**
 * Helper: render inline Markdown (**bold**, *italic*, ~~strike~~, `code`, [label](url))
 * and auto-linkify bare http(s) URLs while leaving existing HTML tags, <code>, and <a> intact.
 */
function emd_qp_inline_markdown($html) {
    // 1. Convert inline `code` spans outside HTML tags first so their contents aren't formatted.
    $parts = preg_split('#(<code\b[^>]*>.*?</code>|<a\b[^>]*>.*?</a>|<[^>]+>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) {
        return $html;
    }
    foreach ($parts as $i => $part) {
        if ($i % 2 === 1) {
            continue;
        }
        $parts[$i] = preg_replace_callback('/`([^`\n]+)`/', fn($m) => '<code>' . $m[1] . '</code>', $part);
    }
    $html = implode('', $parts);

    // 2. Convert Markdown links [text](https://...) outside <code> / <a> / tags.
    $parts = preg_split('#(<code\b[^>]*>.*?</code>|<a\b[^>]*>.*?</a>|<[^>]+>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) {
        return $html;
    }
    foreach ($parts as $i => $part) {
        if ($i % 2 === 1) {
            continue;
        }
        $parts[$i] = preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^\s\)]+)\)/i',
            fn($m) => '<a href="' . esc_url($m[2]) . '" target="_blank" rel="noopener noreferrer">' . $m[1] . '</a>',
            $part
        );
    }
    $html = implode('', $parts);

    // 3. Convert **bold**, __bold__, ~~strike~~, *italic*, _italic_, and bare URLs outside <code> / <a> / tags.
    $parts = preg_split('#(<code\b[^>]*>.*?</code>|<a\b[^>]*>.*?</a>|<[^>]+>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) {
        return $html;
    }
    foreach ($parts as $i => $part) {
        if ($i % 2 === 1) {
            continue;
        }
        $text = $part;
        $text = preg_replace('/\*\*([^\s*](?:[^*\n]*?[^\s*])?)\*\*/', '<strong>$1</strong>', $text);
        $text = preg_replace('/(?<!\w)__([^\s_](?:[^_\n]*?[^\s_])?)__(?!\w)/', '<strong>$1</strong>', $text);
        $text = preg_replace('/~~([^\s~](?:[^~\n]*?[^\s~])?)~~/', '<s>$1</s>', $text);
        $text = preg_replace('/(?<!\*)\*([^\s*](?:[^*\n]*?[^\s*])?)\*(?!\*)/', '<em>$1</em>', $text);
        $text = preg_replace('/(?<!\w)_([^\s_](?:[^_\n]*?[^\s_])?)_(?!\w)/', '<em>$1</em>', $text);
        $text = preg_replace_callback(
            '#\b(https?://[^\s<>"\'\)\]]+)#i',
            function ($m) {
                $url = $m[1];
                $trail = '';
                while ($url !== '' && preg_match('/[.,!?;:]$/', $url)) {
                    $trail = substr($url, -1) . $trail;
                    $url = substr($url, 0, -1);
                }
                return '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($url) . '</a>' . $trail;
            },
            $text
        );
        $parts[$i] = $text;
    }
    return implode('', $parts);
}

/**
 * Helper: parse Markdown lines (preserving inline HTML from toolbar) into WordPress Gutenberg blocks.
 */
function emd_qp_markdown_lines_to_blocks($raw_text, &$blocks, &$embedded_yt_ids, $explicit_yt_by_id, &$embedded_x_ids, $explicit_x_by_id, $attached_image_urls = []) {
    $text = str_replace(["\r\n", "\r"], "\n", $raw_text);
    $text = preg_replace('#<br\s*/?>#i', "\n", $text);
    $lines = explode("\n", $text);
    $n = count($lines);
    $i = 0;

    while ($i < $n) {
        $line = $lines[$i];
        $trimmed = trim($line);

        if ($trimmed === '') {
            $i++;
            continue;
        }

        // Fenced code block: ```lang ... ```
        if (preg_match('/^```([a-zA-Z0-9_-]*)\s*$/', $trimmed, $cm)) {
            $i++;
            $code_lines = [];
            while ($i < $n && !preg_match('/^```\s*$/', trim($lines[$i]))) {
                $code_lines[] = $lines[$i];
                $i++;
            }
            if ($i < $n) {
                $i++; // consume closing ```
            }
            $code_body = esc_html(html_entity_decode(implode("\n", $code_lines), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $blocks[] = "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>" . $code_body . "</code></pre>\n<!-- /wp:code -->";
            continue;
        }

        // Horizontal rule: --- or ***
        if (preg_match('/^(?:---+|\*\*\*+|___+)$/', $trimmed)) {
            $blocks[] = "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->";
            $i++;
            continue;
        }

        // Heading: # .. ######
        if (preg_match('/^(#{1,6})\s+(.+)$/', $trimmed, $hm)) {
            $level = strlen($hm[1]);
            $heading = emd_qp_inline_markdown(trim($hm[2]));
            $attrs = $level === 2 ? '' : ' {"level":' . $level . '}';
            $blocks[] = "<!-- wp:heading{$attrs} -->\n<h{$level} class=\"wp-block-heading\">{$heading}</h{$level}>\n<!-- /wp:heading -->";
            $i++;
            continue;
        }

        // Blockquote: > ... (handles HTML-escaped &gt; as well)
        if (preg_match('/^(?:>|&gt;)\s?(.*)$/', $trimmed)) {
            $q_lines = [];
            while ($i < $n && preg_match('/^(?:>|&gt;)\s?(.*)$/', trim($lines[$i]), $qm)) {
                $q_lines[] = $qm[1];
                $i++;
            }
            $q_body = emd_qp_inline_markdown(implode('<br>', $q_lines));
            $blocks[] = "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><p>{$q_body}</p></blockquote>\n<!-- /wp:quote -->";
            continue;
        }

        // Unordered list: * item / - item / + item (supports tight and loose blank-line-separated items)
        if (preg_match('/^[-*+]\s+(.+)$/', $trimmed)) {
            $items = [];
            while ($i < $n) {
                $t = trim($lines[$i]);
                if (preg_match('/^[-*+]\s+(.+)$/', $t, $lm)) {
                    $items[] = emd_qp_inline_markdown(trim($lm[1]));
                    $i++;
                    // Allow a single blank line if followed by another list item (loose list).
                    if ($i < $n && trim($lines[$i]) === '' && ($i + 1) < $n && preg_match('/^[-*+]\s+(.+)$/', trim($lines[$i + 1]))) {
                        $i++;
                    }
                } else {
                    break;
                }
            }
            $items_html = '';
            foreach ($items as $item) {
                $items_html .= "<!-- wp:list-item -->\n<li>{$item}</li>\n<!-- /wp:list-item -->\n";
            }
            $blocks[] = "<!-- wp:list -->\n<ul class=\"wp-block-list\">\n{$items_html}</ul>\n<!-- /wp:list -->";
            continue;
        }

        // Ordered list: 1. item (supports tight and loose lists)
        if (preg_match('/^\d+\.\s+(.+)$/', $trimmed)) {
            $items = [];
            while ($i < $n) {
                $t = trim($lines[$i]);
                if (preg_match('/^\d+\.\s+(.+)$/', $t, $lm)) {
                    $items[] = emd_qp_inline_markdown(trim($lm[1]));
                    $i++;
                    if ($i < $n && trim($lines[$i]) === '' && ($i + 1) < $n && preg_match('/^\d+\.\s+(.+)$/', trim($lines[$i + 1]))) {
                        $i++;
                    }
                } else {
                    break;
                }
            }
            $items_html = '';
            foreach ($items as $item) {
                $items_html .= "<!-- wp:list-item -->\n<li>{$item}</li>\n<!-- /wp:list-item -->\n";
            }
            $blocks[] = "<!-- wp:list {\"ordered\":true} -->\n<ol class=\"wp-block-list\">\n{$items_html}</ol>\n<!-- /wp:list -->";
            continue;
        }

        // Paragraph: collect contiguous non-blank lines that don't begin another block construct.
        $p_lines = [];
        while ($i < $n) {
            $t = trim($lines[$i]);
            if ($t === '') {
                break;
            }
            if (!empty($p_lines) && (
                preg_match('/^```/', $t)
                || preg_match('/^(?:---+|\*\*\*+|___+)$/', $t)
                || preg_match('/^#{1,6}\s+/', $t)
                || preg_match('/^(?:>|&gt;)\s?/', $t)
                || preg_match('/^[-*+]\s+/', $t)
                || preg_match('/^\d+\.\s+/', $t)
            )) {
                break;
            }
            $p_lines[] = $t;
            $i++;
        }

        $joined = implode("\n", $p_lines);
        $plain = trim(wp_strip_all_tags($joined));
        $vid = emd_qp_youtube_id($plain);
        if ($vid && isset($explicit_yt_by_id[$vid])) {
            if (!isset($embedded_yt_ids[$vid])) {
                $embedded_yt_ids[$vid] = true;
                $blocks[] = emd_qp_youtube_block($explicit_yt_by_id[$vid]);
            }
            continue;
        }
        $xs = emd_qp_x_status($plain);
        if ($xs && isset($explicit_x_by_id[$xs['id']])) {
            if (!isset($embedded_x_ids[$xs['id']])) {
                $embedded_x_ids[$xs['id']] = true;
                $blocks[] = emd_qp_x_block($explicit_x_by_id[$xs['id']]);
            }
            continue;
        }
        // If a standalone line is an image URL already attached in the media grid, don't duplicate the raw URL as text.
        if (isset($attached_image_urls[$plain])) {
            continue;
        }
        if (preg_match('/^!\[[^\]]*\]\((https?:\/\/[^\s\)]+)\)$/i', $plain, $mdimg) && isset($attached_image_urls[$mdimg[1]])) {
            continue;
        }

        $rendered_lines = array_map('emd_qp_inline_markdown', $p_lines);
        $blocks[] = "<!-- wp:paragraph -->\n<p>" . implode("<br>", $rendered_lines) . "</p>\n<!-- /wp:paragraph -->";
    }
}

/**
 * Helper: convert sanitized composer HTML/Markdown + attachments + embeds into WordPress Gutenberg blocks.
 */
function emd_qp_build_blocks($raw_html, $youtube_urls = [], $images = [], $link_preview = null, $x_urls = []) {
    $allowed = [
        'p' => [],
        'div' => [],
        'br' => [],
        'strong' => [],
        'b' => [],
        'em' => [],
        'i' => [],
        's' => [],
        'del' => [],
        'code' => [],
        'blockquote' => [],
        'ul' => [],
        'ol' => [],
        'li' => [],
        'a' => [
            'href' => true,
            'target' => true,
            'rel' => true,
        ],
    ];

    $clean = trim(wp_kses((string) $raw_html, $allowed));
    // Normalize line endings and <b>/<i> to semantic tags.
    $clean = str_replace(["\r\n", "\r"], "\n", $clean);
    $clean = preg_replace('#<(/?)b\b#i', '<$1strong', $clean);
    $clean = preg_replace('#<(/?)i\b#i', '<$1em', $clean);

    // Ensure top-level text and divs become clean Markdown/Gutenberg blocks via DOMDocument.
    $blocks = [];
    $embedded_yt_ids = [];
    $explicit_yt_by_id = [];
    foreach ((array) $youtube_urls as $yt_url) {
        $vid = emd_qp_youtube_id((string) $yt_url);
        if ($vid) {
            $explicit_yt_by_id[$vid] = 'https://www.youtube.com/watch?v=' . $vid;
        }
    }
    $embedded_x_ids = [];
    $explicit_x_by_id = [];
    foreach ((array) $x_urls as $x_url) {
        $xs = emd_qp_x_status((string) $x_url);
        if ($xs) {
            $explicit_x_by_id[$xs['id']] = $xs['url'];
        }
    }

    $valid_images = [];
    $attached_image_urls = [];
    foreach ((array) $images as $img) {
        if (!is_array($img) || empty($img['url'])) {
            continue;
        }
        $img_id = isset($img['id']) ? (int) $img['id'] : 0;
        $img_url = esc_url_raw((string) $img['url']);
        $img_alt = sanitize_text_field((string) ($img['alt'] ?? ''));
        if ($img_url !== '' && preg_match('#^https?://#i', $img_url)) {
            $valid_images[] = ['id' => $img_id, 'url' => $img_url, 'alt' => $img_alt];
            $attached_image_urls[$img_url] = true;
        }
    }

    if ($clean !== '' && class_exists('DOMDocument')) {
        $prev = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->loadHTML('<?xml encoding="UTF-8"><div id="emd-root">' . $clean . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $root = $dom->getElementById('emd-root');
        if ($root) {
            $md_buf = [];
            $flush_md = function () use (&$md_buf, &$blocks, &$embedded_yt_ids, $explicit_yt_by_id, &$embedded_x_ids, $explicit_x_by_id, $attached_image_urls) {
                if (empty($md_buf)) {
                    return;
                }
                $joined = implode("\n", $md_buf);
                $md_buf = [];
                emd_qp_markdown_lines_to_blocks($joined, $blocks, $embedded_yt_ids, $explicit_yt_by_id, $embedded_x_ids, $explicit_x_by_id, $attached_image_urls);
            };

            $inline_line = '';
            $push_inline = function () use (&$inline_line, &$md_buf) {
                if ($inline_line !== '') {
                    $md_buf[] = $inline_line;
                    $inline_line = '';
                }
            };

            $has_block_child = function ($el) {
                foreach ($el->childNodes as $c) {
                    if ($c->nodeType === XML_ELEMENT_NODE && in_array(strtolower($c->nodeName), ['div', 'p', 'blockquote', 'ul', 'ol'], true)) {
                        return true;
                    }
                }
                return false;
            };

            $walk_node = null;
            $walk_node = function ($node) use (&$walk_node, $dom, $has_block_child, &$inline_line, $push_inline, &$md_buf, $flush_md, &$blocks) {
                if ($node->nodeType === XML_TEXT_NODE) {
                    $inline_line .= esc_html($node->nodeValue);
                    return;
                }
                if ($node->nodeType !== XML_ELEMENT_NODE) {
                    return;
                }
                $tag = strtolower($node->nodeName);
                if ($tag === 'br') {
                    $inline_line .= "\n";
                } elseif (in_array($tag, ['p', 'div'], true)) {
                    $push_inline();
                    if ($has_block_child($node)) {
                        foreach ($node->childNodes as $child) {
                            $walk_node($child);
                        }
                        $push_inline();
                        if ($tag === 'p') {
                            $md_buf[] = '';
                        }
                        return;
                    }
                    $inner = '';
                    foreach ($node->childNodes as $child) {
                        $inner .= $dom->saveHTML($child);
                    }
                    // Empty <div><br></div> represents a blank line in contenteditable.
                    $plain_inner = trim(preg_replace('#<br\s*/?>#i', '', $inner));
                    if ($plain_inner === '') {
                        $md_buf[] = '';
                    } else {
                        $md_buf[] = $inner;
                        if ($tag === 'p') {
                            $md_buf[] = '';
                        }
                    }
                } elseif ($tag === 'blockquote') {
                    $push_inline();
                    $flush_md();
                    $inner = '';
                    foreach ($node->childNodes as $child) {
                        $inner .= $dom->saveHTML($child);
                    }
                    $inner = trim(emd_qp_inline_markdown($inner));
                    if ($inner !== '') {
                        if (!preg_match('#^<p\b#i', $inner)) {
                            $inner = '<p>' . $inner . '</p>';
                        }
                        $blocks[] = "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\">" . $inner . "</blockquote>\n<!-- /wp:quote -->";
                    }
                } elseif ($tag === 'ul' || $tag === 'ol') {
                    $push_inline();
                    $flush_md();
                    $items_html = '';
                    foreach ($node->childNodes as $li) {
                        if ($li->nodeType === XML_ELEMENT_NODE && strtolower($li->nodeName) === 'li') {
                            $li_inner = '';
                            foreach ($li->childNodes as $c) {
                                $li_inner .= $dom->saveHTML($c);
                            }
                            $li_inner = trim(emd_qp_inline_markdown($li_inner));
                            if ($li_inner !== '') {
                                $items_html .= "<!-- wp:list-item -->\n<li>" . $li_inner . "</li>\n<!-- /wp:list-item -->\n";
                            }
                        }
                    }
                    if ($items_html !== '') {
                        $ordered = $tag === 'ol' ? ' {"ordered":true}' : '';
                        $blocks[] = "<!-- wp:list{$ordered} -->\n<{$tag} class=\"wp-block-list\">\n{$items_html}</{$tag}>\n<!-- /wp:list -->";
                    }
                } else {
                    $inline_line .= $dom->saveHTML($node);
                }
            };

            foreach ($root->childNodes as $node) {
                $walk_node($node);
            }
            $push_inline();
            $flush_md();
        }
    } elseif ($clean !== '') {
        emd_qp_markdown_lines_to_blocks($clean, $blocks, $embedded_yt_ids, $explicit_yt_by_id, $embedded_x_ids, $explicit_x_by_id, $attached_image_urls);
    }

    // Append any explicit YouTube or X embeds that weren't already placed inline.
    foreach ($explicit_yt_by_id as $vid => $canonical_yt) {
        if (!isset($embedded_yt_ids[$vid])) {
            $embedded_yt_ids[$vid] = true;
            $blocks[] = emd_qp_youtube_block($canonical_yt);
        }
    }
    foreach ($explicit_x_by_id as $xid => $canonical_x) {
        if (!isset($embedded_x_ids[$xid])) {
            $embedded_x_ids[$xid] = true;
            $blocks[] = emd_qp_x_block($canonical_x);
        }
    }

    // Append attached images: full width when single, X-style side-by-side grid when 2+.
    $img_count = count($valid_images);
    if ($img_count === 1) {
        $blocks[] = emd_qp_image_block($valid_images[0], 'emd-media-single');
    } elseif ($img_count > 1) {
        $inner_imgs = [];
        foreach ($valid_images as $img) {
            $inner_imgs[] = emd_qp_image_block($img);
        }
        $variant = $img_count <= 4 ? (string) $img_count : 'many';
        $grid_classes = 'emd-media-grid emd-media-grid--' . $variant;
        $gallery_attrs = wp_json_encode([
            'columns' => 2,
            'linkTo' => 'media',
            'className' => $grid_classes,
        ], JSON_UNESCAPED_SLASHES);
        $blocks[] = "<!-- wp:gallery {$gallery_attrs} -->\n<figure class=\"wp-block-gallery has-nested-images columns-2 is-cropped {$grid_classes}\">\n"
            . implode("\n\n", $inner_imgs)
            . "\n</figure>\n<!-- /wp:gallery -->";
    }

    // Append link preview card if kept.
    if (is_array($link_preview) && !empty($link_preview['url'])) {
        $card_html = emd_qp_link_card_html($link_preview);
        if ($card_html !== '') {
            $blocks[] = "<!-- wp:html -->\n" . $card_html . "\n<!-- /wp:html -->";
        }
    }

    return implode("\n\n", $blocks);
}

function emd_qp_youtube_block($url) {
    $safe = esc_url_raw($url);
    $attrs = wp_json_encode([
        'url' => $safe,
        'type' => 'video',
        'providerNameSlug' => 'youtube',
        'responsive' => true,
        'className' => 'wp-embed-aspect-16-9 wp-has-aspect-ratio',
    ], JSON_UNESCAPED_SLASHES);

    return "<!-- wp:embed {$attrs} -->\n"
        . "<figure class=\"wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube wp-embed-aspect-16-9 wp-has-aspect-ratio\"><div class=\"wp-block-embed__wrapper\">\n"
        . esc_url($safe) . "\n"
        . "</div></figure>\n"
        . "<!-- /wp:embed -->";
}

function emd_qp_x_block($url) {
    $safe = esc_url_raw($url);
    $attrs = wp_json_encode([
        'url' => $safe,
        'type' => 'rich',
        'providerNameSlug' => 'twitter',
        'responsive' => true,
    ], JSON_UNESCAPED_SLASHES);

    return "<!-- wp:embed {$attrs} -->\n"
        . "<figure class=\"wp-block-embed is-type-rich is-provider-twitter wp-block-embed-twitter\"><div class=\"wp-block-embed__wrapper\">\n"
        . esc_url($safe) . "\n"
        . "</div></figure>\n"
        . "<!-- /wp:embed -->";
}

function emd_qp_image_block($img, $extra_class = '') {
    $attrs = ['sizeSlug' => 'large', 'linkDestination' => 'media'];
    $img_class = '';
    if (!empty($img['id'])) {
        $attrs['id'] = (int) $img['id'];
        $img_class = ' class="wp-image-' . (int) $img['id'] . '"';
    }
    if ($extra_class !== '') {
        $attrs['className'] = $extra_class;
    }
    $figure_class = trim('wp-block-image size-large ' . $extra_class);
    $json = wp_json_encode($attrs, JSON_UNESCAPED_SLASHES);
    $safe_url = esc_url($img['url']);
    return "<!-- wp:image {$json} -->\n"
        . '<figure class="' . esc_attr($figure_class) . '"><a href="' . $safe_url . '" target="_blank" rel="noopener"><img src="' . $safe_url . '" alt="' . esc_attr($img['alt']) . '"' . $img_class . ' loading="lazy" referrerpolicy="no-referrer"/></a></figure>'
        . "\n<!-- /wp:image -->";
}

function emd_qp_link_card_html($preview) {
    $url = esc_url_raw((string) ($preview['url'] ?? ''));
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        return '';
    }
    $title = sanitize_text_field((string) ($preview['title'] ?? ''));
    $desc = sanitize_text_field((string) ($preview['description'] ?? ''));
    $domain = sanitize_text_field((string) ($preview['domain'] ?? wp_parse_url($url, PHP_URL_HOST)));
    $image = esc_url_raw((string) ($preview['image'] ?? ''));
    if ($image !== '' && !preg_match('#^https?://#i', $image)) {
        $image = '';
    }
    if ($title === '' && $desc === '' && $image === '') {
        return '';
    }

    $html = '<a class="emd-link-card" href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">';
    if ($image !== '') {
        $html .= '<span class="emd-link-card__media"><img src="' . esc_url($image) . '" alt="' . esc_attr($title ?: $domain) . '" loading="lazy" referrerpolicy="no-referrer" /></span>';
    }
    $html .= '<span class="emd-link-card__body">';
    if ($domain !== '') {
        $html .= '<span class="emd-link-card__domain">' . esc_html($domain) . '</span>';
    }
    if ($title !== '') {
        $html .= '<span class="emd-link-card__title">' . esc_html($title) . '</span>';
    }
    if ($desc !== '') {
        $html .= '<span class="emd-link-card__desc">' . esc_html($desc) . '</span>';
    }
    $html .= '</span></a>';
    return $html;
}

/**
 * Helper: parse an optional past date, datetime, ISO 8601 string, Unix timestamp
 * (seconds or milliseconds), or X/Twitter timestamp ("3:45 PM · Dec 15, 2026").
 * Blank returns null (= publish now). Future or invalid values return WP_Error.
 */
function emd_qp_parse_past_date($raw, ?DateTimeImmutable $now = null) {
    $raw = trim((string) $raw);
    if ($raw === '') {
        return null;
    }

    $now = $now ?? current_datetime();
    $tz = $now->getTimezone();
    $dt = null;

    if (preg_match('/^\d{10}$/', $raw)) {
        // Unix timestamp in seconds
        $dt = (new DateTimeImmutable('@' . $raw))->setTimezone($tz);
    } elseif (preg_match('/^\d{13}$/', $raw)) {
        // Unix timestamp in milliseconds
        $secs = intdiv((int) $raw, 1000);
        $dt = (new DateTimeImmutable('@' . $secs))->setTimezone($tz);
    } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m)) {
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return new WP_Error('invalid_date', 'Invalid date.', ['status' => 400]);
        }
        $today = $now->format('Y-m-d');
        if ($raw > $today) {
            return new WP_Error('future_date', 'Future dates are not allowed.', ['status' => 400]);
        }
        $dt = ($raw === $today)
            ? $now
            : new DateTimeImmutable($raw . ' 12:00:00', $tz);
    } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', $raw, $m)) {
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (isset($m[6]) && (int) $m[6] > 59)) {
            return new WP_Error('invalid_date', 'Invalid date or time.', ['status' => 400]);
        }
        $sec = $m[6] ?? '00';
        $dt = new DateTimeImmutable("{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$sec}", $tz);
    } else {
        // Normalize X/Twitter style "3:45 PM · Dec 15, 2026" -> "Dec 15, 2026 3:45 PM"
        $normalized = $raw;
        if (preg_match('/^(\d{1,2}:\d{2}(?::\d{2})?\s*[ap]m)\s*[·•|\-]\s*(.+)$/iu', $normalized, $xm)) {
            $normalized = trim($xm[2]) . ' ' . trim($xm[1]);
        }
        try {
            $parsed = new DateTimeImmutable($normalized, $tz);
            // Convert any explicit offset (e.g. ISO 8601 Z / +02:00) into the site timezone.
            $dt = $parsed->setTimezone($tz);
        } catch (Exception $e) {
            return new WP_Error('invalid_date', 'Unrecognized date or timestamp.', ['status' => 400]);
        }
    }

    if ($dt > $now) {
        return new WP_Error('future_date', 'Future dates are not allowed.', ['status' => 400]);
    }

    return [
        'post_date' => $dt->format('Y-m-d H:i:s'),
        'post_date_gmt' => $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
    ];
}

/**
 * Helper: reconstruct composer state from a WordPress post (prefers saved _emd_quick_post_state
 * meta for exact round-tripping, and falls back to parsing Gutenberg blocks for older posts).
 */
function emd_qp_extract_post_state($post) {
    $saved = function_exists('get_post_meta')
        ? get_post_meta($post->ID, '_emd_quick_post_state', true)
        : '';
    if (is_string($saved) && $saved !== '') {
        $decoded = json_decode($saved, true);
        if (is_array($decoded) && array_key_exists('html', $decoded)) {
            return [
                'html' => (string) ($decoded['html'] ?? ''),
                'images' => is_array($decoded['images'] ?? null) ? $decoded['images'] : [],
                'youtube_urls' => is_array($decoded['youtube_urls'] ?? null) ? $decoded['youtube_urls'] : [],
                'x_urls' => is_array($decoded['x_urls'] ?? null) ? $decoded['x_urls'] : [],
                'link_preview' => is_array($decoded['link_preview'] ?? null) ? $decoded['link_preview'] : null,
            ];
        }
    }

    $content = (string) $post->post_content;
    $text_chunks = [];
    $images = [];
    $youtube_urls = [];
    $x_urls = [];
    $link_preview = null;

    $extract_img = function ($block) use (&$images) {
        $html = (string) ($block['innerHTML'] ?? '');
        if (preg_match('/<img\b[^>]*\bsrc=["\']([^"\']+)["\']/i', $html, $im)) {
            $alt = '';
            if (preg_match('/\balt=["\']([^"\']*)["\']/i', $html, $am)) {
                $alt = html_entity_decode($am[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            $images[] = [
                'id' => (int) ($block['attrs']['id'] ?? 0),
                'url' => html_entity_decode($im[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'alt' => $alt,
            ];
        }
    };

    $blocks = function_exists('parse_blocks') ? parse_blocks($content) : [];
    if (empty($blocks) && trim($content) !== '') {
        $text_chunks[] = trim($content);
    }

    foreach ($blocks as $block) {
        $name = $block['blockName'] ?? null;
        $inner = trim((string) ($block['innerHTML'] ?? ''));

        if ($name === 'core/embed') {
            $embed_url = trim((string) ($block['attrs']['url'] ?? wp_strip_all_tags($inner)));
            if ($embed_url !== '') {
                if (emd_qp_youtube_id($embed_url)) {
                    $youtube_urls[] = $embed_url;
                    $text_chunks[] = esc_html($embed_url);
                } elseif (emd_qp_x_status($embed_url)) {
                    $x_urls[] = $embed_url;
                    $text_chunks[] = esc_html($embed_url);
                } else {
                    $text_chunks[] = esc_html($embed_url);
                }
            }
        } elseif ($name === 'core/image') {
            $extract_img($block);
        } elseif ($name === 'core/gallery') {
            foreach ((array) ($block['innerBlocks'] ?? []) as $child) {
                if (($child['blockName'] ?? '') === 'core/image') {
                    $extract_img($child);
                }
            }
        } elseif ($name === 'core/html' && str_contains($inner, 'emd-link-card')) {
            if (preg_match('/<a\b[^>]*\bhref=["\']([^"\']+)["\']/i', $inner, $hm)) {
                $lp_url = html_entity_decode($hm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $lp_img = '';
                if (preg_match('/<img\b[^>]*\bsrc=["\']([^"\']+)["\']/i', $inner, $im)) {
                    $lp_img = html_entity_decode($im[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                $grab = function ($cls) use ($inner) {
                    return preg_match('/class=["\'][^"\']*' . preg_quote($cls, '/') . '[^"\']*["\'][^>]*>(.*?)<\/span>/is', $inner, $m)
                        ? trim(html_entity_decode(wp_strip_all_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                        : '';
                };
                $link_preview = [
                    'type' => 'link',
                    'url' => $lp_url,
                    'domain' => $grab('emd-link-card__domain') ?: preg_replace('/^www\./i', '', (string) wp_parse_url($lp_url, PHP_URL_HOST)),
                    'title' => $grab('emd-link-card__title'),
                    'description' => $grab('emd-link-card__desc'),
                    'image' => $lp_img,
                ];
            }
        } elseif ($name === 'core/paragraph') {
            if (preg_match('#<p\b[^>]*>(.*?)</p>#is', $inner, $pm)) {
                $text_chunks[] = trim($pm[1]);
            } elseif ($inner !== '') {
                $text_chunks[] = $inner;
            }
        } elseif ($name === 'core/list') {
            $ordered = !empty($block['attrs']['ordered']);
            $lines = [];
            $idx = 1;
            $items = !empty($block['innerBlocks']) ? $block['innerBlocks'] : [];
            if (!empty($items)) {
                foreach ($items as $li_block) {
                    $li_html = (string) ($li_block['innerHTML'] ?? '');
                    if (preg_match('#<li\b[^>]*>(.*?)</li>#is', $li_html, $lm)) {
                        $prefix = $ordered ? ($idx++ . '. ') : '* ';
                        $lines[] = $prefix . trim($lm[1]);
                    }
                }
            } elseif (preg_match_all('#<li\b[^>]*>(.*?)</li>#is', $inner, $lms)) {
                foreach ($lms[1] as $li_body) {
                    $prefix = $ordered ? ($idx++ . '. ') : '* ';
                    $lines[] = $prefix . trim($li_body);
                }
            }
            if (!empty($lines)) {
                $text_chunks[] = implode('<br>', $lines);
            }
        } elseif ($name === 'core/quote') {
            $q_parts = [];
            foreach ((array) ($block['innerBlocks'] ?? []) as $qb) {
                $q_parts[] = trim(wp_strip_all_tags((string) ($qb['innerHTML'] ?? '')));
            }
            if (empty($q_parts)) {
                $q_parts[] = trim(wp_strip_all_tags($inner));
            }
            $q_lines = array_map(fn($l) => '&gt; ' . esc_html($l), array_filter($q_parts));
            if (!empty($q_lines)) {
                $text_chunks[] = implode('<br>', $q_lines);
            }
        } elseif ($name === 'core/heading') {
            $level = max(1, min(6, (int) ($block['attrs']['level'] ?? 2)));
            $h_text = preg_replace('#^<h[1-6]\b[^>]*>|</h[1-6]>$#i', '', $inner);
            $text_chunks[] = str_repeat('#', $level) . ' ' . trim($h_text);
        } elseif ($name === 'core/code') {
            if (preg_match('#<code\b[^>]*>(.*?)</code>#is', $inner, $cm)) {
                $code_text = html_entity_decode($cm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $text_chunks[] = '```<br>' . nl2br(esc_html($code_text), false) . '<br>```';
            }
        } elseif ($name === 'core/separator') {
            $text_chunks[] = '---';
        } elseif ($inner !== '') {
            $text_chunks[] = $inner;
        }
    }

    $html = implode('<br><br>', array_filter($text_chunks, fn($c) => trim($c) !== ''));

    return [
        'html' => $html,
        'images' => $images,
        'youtube_urls' => $youtube_urls,
        'x_urls' => $x_urls,
        'link_preview' => $link_preview,
    ];
}

/**
 * Titleless post display improvements:
 * 1) Give titleless single posts a sensible <title> from their content (unless subtitle.php already set one).
 * 2) In post lists (/notes/ index, archives), render a clean excerpt (with a "Read more" link when truncated)
 *    and make the date link to the post permalink — no fake truncated headline and no full-post wall of text.
 * 3) Style .emd-micro-post and .emd-link-card cleanly on the front end.
 */
add_filter('document_title_parts', function ($parts) {
    if (is_singular('post')) {
        $post_id = get_queried_object_id();
        $seo_title = trim((string) get_post_meta($post_id, '_emd_seo_title', true));
        if ($seo_title !== '') {
            $parts['title'] = $seo_title;
        } elseif (trim((string) ($parts['title'] ?? '')) === '') {
            $parts['title'] = emd_qp_text_snippet($post_id, 65);
        }
    }
    return $parts;
}, 20);

add_filter('render_block_core/post-title', function ($content, $block, $instance) {
    if (function_exists('emd_notes_list_render') || trim((string) $content) !== '') {
        return $content;
    }
    $is_link = !empty($block['attrs']['isLink']);
    if (!$is_link && is_singular('post')) {
        return $content;
    }
    $post_id = isset($instance->context['postId']) ? (int) $instance->context['postId'] : get_the_ID();
    if (!$post_id || trim((string) get_the_title($post_id)) !== '') {
        return $content;
    }
    $post = get_post($post_id);
    if (!$post) {
        return $content;
    }
    $permalink = get_permalink($post_id);
    $excerpt = emd_qp_text_snippet($post_id, 240);
    $more = ($permalink && str_ends_with($excerpt, '…'))
        ? ' <a class="emd-micro-more" href="' . esc_url($permalink) . '">Read more &rarr;</a>'
        : '';
    return '<div class="emd-micro-post"><p>' . esc_html($excerpt) . $more . '</p></div>';
}, 10, 3);

add_filter('render_block_core/post-date', function ($content, $block, $instance) {
    if (function_exists('emd_notes_list_render') || is_singular('post') || str_contains((string) $content, '<a ')) {
        return $content;
    }
    $post_id = isset($instance->context['postId']) ? (int) $instance->context['postId'] : get_the_ID();
    if (!$post_id || trim((string) get_the_title($post_id)) !== '') {
        return $content;
    }
    $permalink = get_permalink($post_id);
    if (!$permalink) {
        return $content;
    }
    return preg_replace(
        '#(<time\b[^>]*>.*?</time>)#is',
        '<a class="emd-micro-date-link" href="' . esc_url($permalink) . '">$1</a>',
        $content,
        1
    );
}, 10, 3);

add_action('wp_head', function () {
    ?>
<style id="emd-quick-post-front">
.wp-block-group:has(> .emd-micro-post){flex-wrap:wrap !important;align-items:flex-start !important;gap:0.35rem 1rem;}
.wp-block-group:has(> .emd-micro-post) > .wp-block-spacer{display:none;}
.wp-block-group:has(> .emd-micro-post) > .wp-block-post-date{order:-1;width:100%;text-align:left !important;font-size:.85rem;opacity:.68;}
.emd-micro-date-link{color:inherit;text-decoration:none;}
.emd-micro-date-link:hover{text-decoration:underline;}
.emd-micro-post{width:100%;border-left:2px solid rgba(128,128,128,.3);padding-left:1rem;margin:.15rem 0 .5rem;font-size:1rem;line-height:1.6;}
.emd-micro-more{white-space:nowrap;font-size:.9em;opacity:.75;text-decoration:none;}
.emd-micro-more:hover{opacity:1;text-decoration:underline;}
.emd-micro-post > :first-child{margin-top:0;}
.emd-micro-post > :last-child{margin-bottom:0;}
.emd-micro-post p,.emd-micro-post ul,.emd-micro-post ol,.emd-micro-post blockquote,.emd-micro-post pre{margin:.65rem 0;}
.emd-micro-post ul,.emd-micro-post ol{padding-left:1.35rem;}
.emd-micro-post li{margin:.3rem 0;}
.entry-content code,.emd-micro-post code{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:.9em;background:rgba(128,128,128,.12);padding:.1em .35em;border-radius:4px;}
.entry-content pre code,.emd-micro-post pre code{background:none;padding:0;}
.emd-media-single{margin:1.25rem 0;border-radius:14px;overflow:hidden;}
.emd-media-single a,.emd-media-single img{display:block;width:100%;height:auto;}
.wp-block-gallery.emd-media-grid{display:grid !important;grid-template-columns:1fr 1fr !important;gap:4px !important;border-radius:14px;overflow:hidden;margin:1.25rem 0;}
.wp-block-gallery.emd-media-grid > .wp-block-image{width:100% !important;max-width:none !important;margin:0 !important;flex:none !important;overflow:hidden;background:rgba(128,128,128,.08);}
.wp-block-gallery.emd-media-grid > .wp-block-image a{display:block;width:100%;height:100%;}
.wp-block-gallery.emd-media-grid > .wp-block-image img{display:block;width:100% !important;height:100% !important;object-fit:cover !important;}
.wp-block-gallery.emd-media-grid--2 > .wp-block-image{aspect-ratio:6/5;}
.wp-block-gallery.emd-media-grid--3 > .wp-block-image:first-child{grid-row:1 / 3;aspect-ratio:auto;height:100%;}
.wp-block-gallery.emd-media-grid--3 > .wp-block-image:not(:first-child){aspect-ratio:16/10;}
.wp-block-gallery.emd-media-grid--4 > .wp-block-image{aspect-ratio:16/10;}
.wp-block-gallery.emd-media-grid--many > .wp-block-image{aspect-ratio:4/3;}
.emd-link-card{display:flex;flex-direction:column;border:1px solid rgba(128,128,128,.28);border-radius:14px;overflow:hidden;text-decoration:none !important;color:inherit !important;margin:1.25rem 0;transition:border-color .15s ease,background-color .15s ease;}
.emd-link-card:hover{border-color:rgba(128,128,128,.55);background-color:rgba(128,128,128,.04);}
.emd-link-card__media{display:block;width:100%;max-height:340px;overflow:hidden;background:rgba(128,128,128,.08);border-bottom:1px solid rgba(128,128,128,.18);}
.emd-link-card__media img{display:block;width:100%;height:100%;max-height:340px;object-fit:cover;margin:0;}
.emd-link-card__body{display:flex;flex-direction:column;gap:.25rem;padding:.85rem 1rem;}
.emd-link-card__domain{font-size:.8rem;opacity:.68;}
.emd-link-card__title{font-size:1rem;font-weight:600;line-height:1.35;}
.emd-link-card__desc{font-size:.88rem;line-height:1.4;opacity:.8;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;}
</style>
    <?php
});

/**
 * REST endpoints for the logged-in composer (preview, image upload, publish).
 */
add_action('rest_api_init', function () {
    $perm = fn() => is_user_logged_in() && current_user_can('publish_posts');

    register_rest_route(EMD_QP_REST_NS, '/preview', [
        'methods' => 'POST',
        'permission_callback' => $perm,
        'callback' => function (WP_REST_Request $req) {
            $url = esc_url_raw(trim((string) $req->get_param('url')));
            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                return new WP_Error('invalid_url', 'Invalid URL.', ['status' => 400]);
            }

            $yt_id = emd_qp_youtube_id($url);
            if ($yt_id) {
                $canonical = 'https://www.youtube.com/watch?v=' . $yt_id;
                $oembed = wp_safe_remote_get(
                    'https://www.youtube.com/oembed?url=' . rawurlencode($canonical) . '&format=json',
                    ['timeout' => 5]
                );
                $title = 'YouTube Video';
                $author = '';
                $thumb = 'https://i.ytimg.com/vi/' . $yt_id . '/hqdefault.jpg';
                if (!is_wp_error($oembed) && wp_remote_retrieve_response_code($oembed) === 200) {
                    $data = json_decode(wp_remote_retrieve_body($oembed), true);
                    if (is_array($data)) {
                        $title = (string) ($data['title'] ?? $title);
                        $author = (string) ($data['author_name'] ?? '');
                        $thumb = (string) ($data['thumbnail_url'] ?? $thumb);
                    }
                }
                return rest_ensure_response([
                    'type' => 'youtube',
                    'video_id' => $yt_id,
                    'url' => $canonical,
                    'title' => $title,
                    'author' => $author,
                    'image' => $thumb,
                    'domain' => 'youtube.com',
                ]);
            }

            $x_post = emd_qp_x_status($url);
            if ($x_post) {
                $oembed = wp_safe_remote_get(
                    'https://publish.x.com/oembed?url=' . rawurlencode($x_post['url']) . '&omit_script=true',
                    ['timeout' => 5]
                );
                $author = $x_post['handle'] ? '@' . $x_post['handle'] : 'X post';
                $text = '';
                if (!is_wp_error($oembed) && wp_remote_retrieve_response_code($oembed) === 200) {
                    $data = json_decode(wp_remote_retrieve_body($oembed), true);
                    if (is_array($data)) {
                        if (!empty($data['author_name'])) {
                            $author = $data['author_name'] . ($x_post['handle'] ? ' (@' . $x_post['handle'] . ')' : '');
                        }
                        if (!empty($data['html']) && preg_match('#<p\b[^>]*>(.*?)</p>#is', (string) $data['html'], $pm)) {
                            $text = trim(html_entity_decode(wp_strip_all_tags($pm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                        }
                    }
                }
                return rest_ensure_response([
                    'type' => 'x',
                    'status_id' => $x_post['id'],
                    'url' => $x_post['url'],
                    'author' => $author,
                    'text' => $text,
                    'domain' => 'x.com',
                ]);
            }

            if (emd_qp_is_image_url($url)) {
                return rest_ensure_response([
                    'type' => 'image',
                    'id' => 0,
                    'url' => $url,
                    'alt' => '',
                ]);
            }

            $resp = wp_safe_remote_get($url, [
                'timeout' => 6,
                'redirection' => 3,
                'limit_response_size' => 524288,
                'headers' => [
                    'User-Agent' => 'Mozilla/5.0 (compatible; EmrahNotesPreview/1.0; +' . home_url('/') . ')',
                    'Accept' => 'text/html,application/xhtml+xml,image/*',
                ],
            ]);
            if (is_wp_error($resp)) {
                return new WP_Error('fetch_failed', $resp->get_error_message(), ['status' => 422]);
            }
            $code = wp_remote_retrieve_response_code($resp);
            if ($code < 200 || $code >= 400) {
                return new WP_Error('fetch_status', 'Remote returned HTTP ' . $code, ['status' => 422]);
            }
            $ctype = strtolower((string) wp_remote_retrieve_header($resp, 'content-type'));
            if (str_starts_with($ctype, 'image/')) {
                return rest_ensure_response([
                    'type' => 'image',
                    'id' => 0,
                    'url' => $url,
                    'alt' => '',
                ]);
            }
            if ($ctype !== '' && !str_contains($ctype, 'text/html') && !str_contains($ctype, 'application/xhtml')) {
                return new WP_Error('not_html', 'URL is not an HTML page.', ['status' => 422]);
            }

            $body = (string) wp_remote_retrieve_body($resp);
            $meta = emd_qp_parse_html_meta($body, $url);
            $host = preg_replace('/^www\./i', '', (string) wp_parse_url($url, PHP_URL_HOST));

            return rest_ensure_response([
                'type' => 'link',
                'url' => $url,
                'domain' => $host,
                'title' => $meta['title'],
                'description' => $meta['description'],
                'image' => $meta['image'],
                'site_name' => $meta['site_name'],
            ]);
        },
    ]);

    register_rest_route(EMD_QP_REST_NS, '/upload', [
        'methods' => 'POST',
        'permission_callback' => fn() => is_user_logged_in() && current_user_can('upload_files'),
        'callback' => function () {
            if (empty($_FILES['file'])) {
                return new WP_Error('no_file', 'No file uploaded.', ['status' => 400]);
            }
            $allowed_mimes = [
                'jpg|jpeg|jpe' => 'image/jpeg',
                'png' => 'image/png',
                'gif' => 'image/gif',
                'webp' => 'image/webp',
            ];
            $check = wp_check_filetype_and_ext($_FILES['file']['tmp_name'], $_FILES['file']['name'], $allowed_mimes);
            if (empty($check['type'])) {
                return new WP_Error('invalid_type', 'Only JPEG, PNG, GIF, and WebP images are allowed.', ['status' => 400]);
            }

            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';

            $attachment_id = media_handle_upload('file', 0, [], [
                'test_form' => false,
                'mimes' => $allowed_mimes,
            ]);
            if (is_wp_error($attachment_id)) {
                return $attachment_id;
            }
            $url = wp_get_attachment_image_url($attachment_id, 'large') ?: wp_get_attachment_url($attachment_id);
            return rest_ensure_response([
                'id' => (int) $attachment_id,
                'url' => $url,
                'alt' => '',
            ]);
        },
    ]);

    register_rest_route(EMD_QP_REST_NS, '/load', [
        'methods' => 'POST',
        'permission_callback' => $perm,
        'callback' => function (WP_REST_Request $req) {
            $raw = trim((string) ($req->get_param('id') ?? ''));
            if ($raw === '') {
                return new WP_Error('invalid_id', 'Enter a post ID or URL.', ['status' => 400]);
            }

            $post_id = 0;
            if (preg_match('/^\d+$/', $raw)) {
                $post_id = (int) $raw;
            } elseif (preg_match('#^https?://#i', $raw)) {
                $post_id = (int) url_to_postid($raw);
            } else {
                // Allow passing a bare slug as well.
                $found = get_page_by_path(trim($raw, '/'), OBJECT, 'post');
                if ($found) {
                    $post_id = (int) $found->ID;
                }
            }

            $post = $post_id > 0 ? get_post($post_id) : null;
            if (!$post || $post->post_type !== 'post') {
                return new WP_Error('not_found', 'Post not found.', ['status' => 404]);
            }
            if (!current_user_can('edit_post', $post->ID)) {
                return new WP_Error('forbidden', 'You cannot edit this post.', ['status' => 403]);
            }

            $state = emd_qp_extract_post_state($post);
            $cat_ids = array_map('intval', (array) wp_get_post_categories($post->ID));
            $tag_names = wp_get_post_tags($post->ID, ['fields' => 'names']);
            $tags = is_array($tag_names) ? implode(', ', $tag_names) : '';
            $seo_title = trim((string) get_post_meta($post->ID, '_emd_seo_title', true));
            if ($seo_title === '' && trim((string) $post->post_title) === '') {
                $seo_title = emd_qp_text_snippet($post, 65);
            }

            return rest_ensure_response([
                'id' => (int) $post->ID,
                'title' => (string) $post->post_title,
                'seo_title' => $seo_title,
                'slug' => (string) $post->post_name,
                'date' => substr((string) $post->post_date, 0, 16),
                'categories' => $cat_ids,
                'tags' => $tags,
                'html' => $state['html'],
                'images' => $state['images'],
                'youtube_urls' => $state['youtube_urls'],
                'x_urls' => $state['x_urls'],
                'link_preview' => $state['link_preview'],
                'url' => get_permalink($post->ID),
                'edit_url' => get_edit_post_link($post->ID, 'raw'),
            ]);
        },
    ]);

    register_rest_route(EMD_QP_REST_NS, '/publish', [
        'methods' => 'POST',
        'permission_callback' => $perm,
        'callback' => function (WP_REST_Request $req) {
            $edit_id = (int) ($req->get_param('post_id') ?? 0);
            $existing_post = null;
            if ($edit_id > 0) {
                $existing_post = get_post($edit_id);
                if (!$existing_post || $existing_post->post_type !== 'post') {
                    return new WP_Error('not_found', 'Post not found.', ['status' => 404]);
                }
                if (!current_user_can('edit_post', $edit_id)) {
                    return new WP_Error('forbidden', 'You cannot edit this post.', ['status' => 403]);
                }
            }

            $html = (string) ($req->get_param('html') ?? '');
            $youtube_urls = (array) ($req->get_param('youtube_urls') ?? []);
            $x_urls = (array) ($req->get_param('x_urls') ?? []);
            $images = (array) ($req->get_param('images') ?? []);
            $link_preview = $req->get_param('link_preview');
            $status = $req->get_param('status') === 'draft' ? 'draft' : 'publish';
            $cat_ids = array_values(array_filter(array_map('intval', (array) ($req->get_param('categories') ?? []))));
            $tags_raw = (string) ($req->get_param('tags') ?? '');
            $tags = array_values(array_filter(array_map('trim', explode(',', $tags_raw))));
            $parsed_date = emd_qp_parse_past_date($req->get_param('date') ?? '');
            if (is_wp_error($parsed_date)) {
                return $parsed_date;
            }

            $blocks = emd_qp_build_blocks($html, $youtube_urls, $images, is_array($link_preview) ? $link_preview : null, $x_urls);
            if (trim($blocks) === '') {
                return new WP_Error('empty_post', 'Write something or attach media before posting.', ['status' => 400]);
            }

            // Use custom slug if supplied; otherwise keep existing slug on edit or derive from first ~6 words on create.
            $custom_slug = trim((string) ($req->get_param('slug') ?? ''));
            if ($custom_slug !== '') {
                $post_name = sanitize_title($custom_slug);
            } elseif ($existing_post) {
                $post_name = (string) $existing_post->post_name;
            } else {
                $plain = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($html)));
                $plain_no_urls = trim(preg_replace('#https?://\S+#i', '', $plain));
                $plain_no_md = trim(preg_replace('/[*_`#>~\[\]]+/', '', $plain_no_urls));
                $words = preg_split('/\s+/u', $plain_no_md, 7);
                $slug_seed = implode(' ', array_slice(array_filter($words), 0, 6));
                $post_name = sanitize_title($slug_seed);
            }

            if ($existing_post) {
                $post_args = [
                    'ID' => $edit_id,
                    'post_name' => $post_name,
                    'post_content' => $blocks,
                ];
                if ($parsed_date !== null) {
                    $post_args['post_date'] = $parsed_date['post_date'];
                    $post_args['post_date_gmt'] = $parsed_date['post_date_gmt'];
                    $post_args['edit_date'] = true;
                }
                if (!empty($cat_ids)) {
                    $post_args['post_category'] = $cat_ids;
                }
                $post_id = wp_update_post($post_args, true);
            } else {
                $post_args = [
                    'post_type' => 'post',
                    'post_status' => $status,
                    'post_title' => '',
                    'post_name' => $post_name,
                    'post_content' => $blocks,
                    'post_author' => get_current_user_id(),
                ];
                if ($parsed_date !== null) {
                    $post_args['post_date'] = $parsed_date['post_date'];
                    $post_args['post_date_gmt'] = $parsed_date['post_date_gmt'];
                    $post_args['edit_date'] = true;
                }
                if (!empty($cat_ids)) {
                    $post_args['post_category'] = $cat_ids;
                }
                $post_id = wp_insert_post($post_args, true);
            }

            if (is_wp_error($post_id)) {
                return $post_id;
            }
            wp_set_post_tags($post_id, $tags, false);
            $seo_title = sanitize_text_field(trim((string) ($req->get_param('seo_title') ?? '')));
            if ($seo_title !== '') {
                update_post_meta($post_id, '_emd_seo_title', $seo_title);
            } else {
                delete_post_meta($post_id, '_emd_seo_title');
            }
            update_post_meta($post_id, '_emd_quick_post', '1');
            update_post_meta($post_id, '_emd_quick_post_state', wp_slash(wp_json_encode([
                'html' => $html,
                'images' => $images,
                'youtube_urls' => $youtube_urls,
                'x_urls' => $x_urls,
                'link_preview' => is_array($link_preview) ? $link_preview : null,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));

            return rest_ensure_response([
                'id' => (int) $post_id,
                'updated' => (bool) $existing_post,
                'status' => get_post_status($post_id),
                'url' => get_permalink($post_id),
                'edit_url' => get_edit_post_link($post_id, 'raw'),
            ]);
        },
    ]);
});

/**
 * Add Quick Post shortcuts in the WP Admin sidebar (under Posts) and top admin bar.
 */
add_action('admin_menu', function () {
    global $submenu;
    if (current_user_can('publish_posts')) {
        $submenu['edit.php'][] = [
            'Quick Post',
            'publish_posts',
            esc_url(home_url('/' . EMD_QP_SLUG)),
        ];
    }
});

add_action('admin_bar_menu', function ($wp_admin_bar) {
    if (!current_user_can('publish_posts')) {
        return;
    }
    $wp_admin_bar->add_node([
        'id' => 'emd-quick-post',
        'parent' => 'new-content',
        'title' => 'Quick Post',
        'href' => home_url('/' . EMD_QP_SLUG),
    ]);
}, 100);

/**
 * Intercept /notes/wp-admin/quick-post without needing rewrite rule flushes.
 * If not logged in (or cannot publish), do nothing so WordPress returns a standard 404.
 */
add_action('template_redirect', function () {
    $home_path = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
    $req_path = trim((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
    $rel_path = $home_path !== '' && str_starts_with($req_path, $home_path . '/')
        ? substr($req_path, strlen($home_path) + 1)
        : ($req_path === $home_path ? '' : $req_path);

    if ($rel_path !== EMD_QP_SLUG) {
        return;
    }

    if (!is_user_logged_in() || !current_user_can('publish_posts')) {
        // Fall through silently to WordPress's standard 404.
        return;
    }

    status_header(200);
    nocache_headers();
    header('X-Robots-Tag: noindex, nofollow');
    emd_qp_render_composer();
    exit;
}, 1);

function emd_qp_render_composer() {
    $categories = get_categories(['hide_empty' => false, 'orderby' => 'name', 'order' => 'ASC']);
    $default_cat_id = (int) get_option('default_category', 1);
    $nonce = wp_create_nonce('wp_rest');
    $rest_base = esc_url_raw(rest_url(EMD_QP_REST_NS));
    $site_name = get_bloginfo('name');
    $home = home_url('/');
    $admin = admin_url('edit.php');
    $user = wp_get_current_user();
    $avatar = get_avatar_url($user->ID, ['size' => 80]);
    $now_local = current_datetime()->format('Y-m-d\TH:i');
    $mtime = @filemtime(__FILE__) ?: time();
    $last_updated = function_exists('wp_date')
        ? wp_date('M j, Y · g:i:s A T', $mtime)
        : date('M j, Y · g:i:s A T', $mtime);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Quick Post — <?php echo esc_html($site_name); ?></title>
<style>
:root {
    --bg: #f7f8fa;
    --card: #ffffff;
    --text: #0f1419;
    --muted: #536471;
    --border: #e1e8ed;
    --accent: #1d9bf0;
    --accent-hover: #1a8cd8;
    --chip-bg: #eff3f4;
    --danger: #e0245e;
    --ok-bg: #e8f5ee;
    --ok-text: #11663a;
    --err-bg: #fdecef;
    --err-text: #b81446;
}
@media (prefers-color-scheme: dark) {
    :root {
        --bg: #000000;
        --card: #111418;
        --text: #e7e9ea;
        --muted: #8b98a5;
        --border: #2f3336;
        --accent: #1d9bf0;
        --accent-hover: #1a8cd8;
        --chip-bg: #1e2329;
        --danger: #f4212e;
        --ok-bg: #0d2b1c;
        --ok-text: #6ee7a8;
        --err-bg: #2f0e18;
        --err-text: #ff8fa8;
    }
}
* { box-sizing: border-box; }
body {
    margin: 0;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
    background: var(--bg);
    color: var(--text);
    line-height: 1.5;
    padding: 1.25rem 1rem 3rem;
}
.shell {
    max-width: 620px;
    margin: 0 auto;
}
.topbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 1rem;
    font-size: 0.9rem;
}
.topbar__brand {
    font-weight: 700;
    color: var(--text);
    text-decoration: none;
}
.topbar__links {
    display: flex;
    gap: 1rem;
}
.topbar__links a {
    color: var(--muted);
    text-decoration: none;
}
.topbar__links a:hover { color: var(--text); text-decoration: underline; }
.topbar__btn {
    border: 1px solid var(--border);
    background: var(--card);
    color: var(--text);
    border-radius: 999px;
    padding: 0.22rem 0.7rem;
    font-size: 0.82rem;
    font-weight: 600;
    cursor: pointer;
}
.topbar__btn:hover { border-color: var(--accent); color: var(--accent); }
.edit-bar {
    display: none;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    margin-bottom: 0.75rem;
    padding: 0.5rem 0.85rem;
    border-radius: 12px;
    background: rgba(29, 155, 240, 0.12);
    border: 1px solid rgba(29, 155, 240, 0.35);
    font-size: 0.85rem;
}
.edit-bar.show { display: flex; }
.edit-bar__cancel {
    border: none;
    background: transparent;
    color: var(--accent);
    font-weight: 600;
    font-size: 0.82rem;
    cursor: pointer;
    padding: 0.15rem 0.4rem;
}
.edit-bar__cancel:hover { text-decoration: underline; }

.card {
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 16px;
    padding: 1rem 1.15rem;
    transition: border-color .15s ease;
}
.card.dragover {
    border-color: var(--accent);
    box-shadow: 0 0 0 3px rgba(29, 155, 240, .18);
}

.composer-head {
    display: flex;
    gap: 0.75rem;
    align-items: flex-start;
}
.avatar {
    width: 40px;
    height: 40px;
    border-radius: 50%;
    object-fit: cover;
    flex-shrink: 0;
    background: var(--chip-bg);
}
.editor-wrap {
    flex: 1;
    min-width: 0;
}
.editor {
    min-height: 130px;
    font-size: 1.125rem;
    line-height: 1.5;
    outline: none;
    word-wrap: break-word;
    white-space: pre-wrap;
}
.editor:empty::before {
    content: attr(data-placeholder);
    color: var(--muted);
    pointer-events: none;
}
.editor p { margin: 0 0 0.65rem; }
.editor p:last-child { margin-bottom: 0; }
.editor blockquote {
    margin: 0.5rem 0;
    padding-left: 0.85rem;
    border-left: 3px solid var(--border);
    color: var(--muted);
}
.editor code {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 0.9em;
    background: var(--chip-bg);
    padding: 0.1em 0.35em;
    border-radius: 4px;
}
.editor a { color: var(--accent); }
.editor ul, .editor ol { margin: 0.4rem 0; padding-left: 1.35rem; }

.previews {
    margin-top: 0.85rem;
    display: flex;
    flex-direction: column;
    gap: 0.75rem;
}
.media-grid {
    display: grid;
    gap: 4px;
    border-radius: 14px;
    overflow: hidden;
    border: 1px solid var(--border);
}
.media-grid--1 {
    grid-template-columns: 1fr;
}
.media-grid--2,
.media-grid--3,
.media-grid--4,
.media-grid--many {
    grid-template-columns: 1fr 1fr;
}
.media-item {
    position: relative;
    overflow: hidden;
    background: var(--chip-bg);
}
.media-grid--1 .media-item img {
    width: 100%;
    height: auto;
    max-height: 440px;
    object-fit: cover;
    display: block;
}
.media-grid--2 .media-item { aspect-ratio: 6 / 5; }
.media-grid--3 .media-item:first-child { grid-row: 1 / 3; height: 100%; }
.media-grid--3 .media-item:not(:first-child) { aspect-ratio: 16 / 10; }
.media-grid--4 .media-item { aspect-ratio: 16 / 10; }
.media-grid--many .media-item { aspect-ratio: 4 / 3; }
.media-grid:not(.media-grid--1) .media-item img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}
.dismiss-btn {
    position: absolute;
    top: 6px;
    right: 6px;
    width: 26px;
    height: 26px;
    border-radius: 50%;
    border: none;
    background: rgba(15, 20, 25, .78);
    color: #fff;
    font-size: 15px;
    line-height: 1;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
}
.dismiss-btn:hover { background: rgba(15, 20, 25, .95); }

.preview-card {
    position: relative;
    border: 1px solid var(--border);
    border-radius: 14px;
    overflow: hidden;
    background: var(--bg);
}
.preview-card__img {
    width: 100%;
    max-height: 260px;
    object-fit: cover;
    display: block;
    background: var(--chip-bg);
}
.preview-card__body {
    padding: 0.7rem 0.9rem;
}
.preview-card__domain {
    font-size: 0.78rem;
    color: var(--muted);
    display: flex;
    align-items: center;
    gap: 0.4rem;
}
.preview-card__badge {
    display: inline-block;
    background: #ff0000;
    color: #fff;
    font-size: 0.68rem;
    font-weight: 700;
    padding: 0.08rem 0.4rem;
    border-radius: 4px;
}
.preview-card__badge--x {
    background: #0f1419;
    border: 1px solid var(--border);
}
.preview-card__title {
    font-weight: 600;
    font-size: 0.95rem;
    margin-top: 0.15rem;
}
.preview-card__desc {
    font-size: 0.85rem;
    color: var(--muted);
    margin-top: 0.15rem;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
}

.meta-row {
    margin-top: 0.9rem;
    padding-top: 0.8rem;
    border-top: 1px solid var(--border);
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
    align-items: center;
}
.slug-row {
    margin-top: 0.65rem;
    padding-top: 0.6rem;
    border-top: 1px solid var(--border);
    display: flex;
    align-items: center;
    gap: 0.35rem;
    font-size: 0.82rem;
    color: var(--muted);
}
.slug-row + .slug-row {
    margin-top: 0.35rem;
    padding-top: 0;
    border-top: none;
}
.slug-prefix {
    white-space: nowrap;
    flex-shrink: 0;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}
.slug-input {
    flex: 1;
    min-width: 0;
    background: transparent;
    border: 1px solid transparent;
    border-radius: 8px;
    padding: 0.22rem 0.45rem;
    color: var(--text);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 0.82rem;
    outline: none;
}
.slug-input:hover { border-color: var(--border); }
.slug-input:focus { border-color: var(--accent); background: var(--bg); }
.cat-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 0.35rem;
}
.cat-chip {
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
    padding: 0.28rem 0.68rem;
    border-radius: 999px;
    background: var(--chip-bg);
    color: var(--text);
    font-size: 0.82rem;
    cursor: pointer;
    user-select: none;
    border: 1px solid transparent;
}
.cat-chip input { display: none; }
.cat-chip.selected {
    background: rgba(29, 155, 240, .14);
    color: var(--accent);
    border-color: rgba(29, 155, 240, .4);
    font-weight: 600;
}
.tags-input {
    flex: 1;
    min-width: 140px;
    background: transparent;
    border: 1px solid var(--border);
    border-radius: 999px;
    padding: 0.28rem 0.75rem;
    color: var(--text);
    font-size: 0.82rem;
    outline: none;
}
.tags-input:focus { border-color: var(--accent); }
.date-field {
    position: relative;
    display: inline-flex;
    align-items: center;
    border: 1px solid var(--border);
    border-radius: 999px;
    padding: 0 0.35rem 0 0.7rem;
    min-width: 210px;
}
.date-field:focus-within { border-color: var(--accent); }
.date-input {
    background: transparent;
    border: none;
    padding: 0.28rem 0;
    color: var(--text);
    font-family: inherit;
    font-size: 0.82rem;
    outline: none;
    width: 100%;
    min-width: 0;
}
.date-picker-btn {
    border: none;
    background: transparent;
    color: var(--muted);
    cursor: pointer;
    padding: 0.15rem 0.3rem;
    font-size: 0.85rem;
    line-height: 1;
    border-radius: 50%;
}
.date-picker-btn:hover { background: var(--chip-bg); color: var(--text); }
.date-picker-hidden {
    position: absolute;
    opacity: 0;
    pointer-events: none;
    width: 1px;
    height: 1px;
    right: 0;
    bottom: 0;
    color-scheme: light dark;
}

.toolbar {
    margin-top: 0.8rem;
    padding-top: 0.75rem;
    border-top: 1px solid var(--border);
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
}
.fmt-buttons {
    display: flex;
    flex-wrap: wrap;
    gap: 0.2rem;
    align-items: center;
}
.fmt-btn {
    border: none;
    background: transparent;
    color: var(--muted);
    width: 34px;
    height: 34px;
    border-radius: 50%;
    cursor: pointer;
    font-size: 0.92rem;
    font-weight: 600;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    transition: background .12s ease, color .12s ease;
}
.fmt-btn:hover { background: var(--chip-bg); color: var(--accent); }

.actions {
    display: flex;
    align-items: center;
    gap: 0.65rem;
}
.char-count {
    font-size: 0.82rem;
    color: var(--muted);
    font-variant-numeric: tabular-nums;
}
.btn {
    border: none;
    border-radius: 999px;
    font-weight: 700;
    font-size: 0.92rem;
    padding: 0.5rem 1.15rem;
    cursor: pointer;
    transition: opacity .15s ease, background .15s ease;
}
.btn:disabled { opacity: 0.5; cursor: not-allowed; }
.btn--primary { background: var(--accent); color: #fff; }
.btn--primary:hover:not(:disabled) { background: var(--accent-hover); }
.btn--ghost { background: transparent; color: var(--muted); border: 1px solid var(--border); font-weight: 600; }
.btn--ghost:hover:not(:disabled) { color: var(--text); border-color: var(--muted); }

.banner {
    margin-top: 0.9rem;
    padding: 0.75rem 1rem;
    border-radius: 12px;
    font-size: 0.9rem;
    display: none;
}
.banner.show { display: block; }
.banner.ok { background: var(--ok-bg); color: var(--ok-text); }
.banner.err { background: var(--err-bg); color: var(--err-text); }
.banner a { color: inherit; font-weight: 600; }

.hint {
    margin-top: 0.75rem;
    text-align: center;
    font-size: 0.78rem;
    color: var(--muted);
}
</style>
</head>
<body>
<div class="shell">
    <div class="topbar">
        <a class="topbar__brand" href="<?php echo esc_url($home); ?>"><?php echo esc_html($site_name); ?></a>
        <div class="topbar__links" style="align-items:center;">
            <button type="button" class="topbar__btn" id="loadPostBtn">Load post</button>
            <a href="<?php echo esc_url($home); ?>">View Notes</a>
            <a href="<?php echo esc_url($admin); ?>">WP Admin</a>
        </div>
    </div>

    <div class="edit-bar" id="editBar">
        <span id="editBarLabel"></span>
        <button type="button" class="edit-bar__cancel" id="cancelEditBtn">Cancel edit</button>
    </div>

    <div class="card" id="composerCard">
        <div class="composer-head">
            <img class="avatar" src="<?php echo esc_url($avatar); ?>" alt="">
            <div class="editor-wrap">
                <div id="editor" class="editor" contenteditable="true" role="textbox" aria-multiline="true" data-placeholder="What's on your mind? Paste text, links, YouTube URLs, or images…"></div>

                <div class="previews" id="previews">
                    <div class="media-grid" id="mediaGrid" style="display:none;"></div>
                    <div id="youtubeList"></div>
                    <div id="xList"></div>
                    <div id="linkCardSlot"></div>
                </div>
            </div>
        </div>

        <div class="slug-row">
            <span class="slug-prefix">&lt;title&gt;</span>
            <input type="text" id="seoTitleInput" class="slug-input" style="font-family:inherit;" placeholder="HTML &lt;title&gt; (auto-filled for browser tab &amp; Google)" title="HTML &lt;title&gt; tag only — post stays titleless on the page" aria-label="HTML title tag">
        </div>

        <div class="slug-row">
            <span class="slug-prefix"><?php echo esc_html(preg_replace('#^https?://#', '', trailingslashit($home))); ?></span>
            <input type="text" id="slugInput" class="slug-input" placeholder="auto-slug" title="URL slug (auto-generated; edit to customize)" aria-label="Post URL slug">
        </div>

        <div class="meta-row">
            <div class="cat-chips" id="catChips">
                <?php foreach ($categories as $cat):
                    $checked = ((int) $cat->term_id === $default_cat_id);
                ?>
                <label class="cat-chip <?php echo $checked ? 'selected' : ''; ?>">
                    <input type="checkbox" name="cat" value="<?php echo (int) $cat->term_id; ?>" <?php echo $checked ? 'checked' : ''; ?>>
                    <?php echo esc_html($cat->name); ?>
                </label>
                <?php endforeach; ?>
            </div>
            <input type="text" id="tagsInput" class="tags-input" placeholder="Tags (comma separated)">
            <div class="date-field">
                <input type="text" id="dateInput" class="date-input" placeholder="Date / timestamp (blank = now)" title="Accepts YYYY-MM-DD, YYYY-MM-DD HH:MM, ISO 8601, Unix timestamp, or X timestamp (past only; blank = now)" aria-label="Publish date or timestamp (blank = now)">
                <button type="button" class="date-picker-btn" id="datePickerBtn" title="Pick date &amp; time" aria-label="Pick date and time">📅</button>
                <input type="datetime-local" id="datePicker" class="date-picker-hidden" max="<?php echo esc_attr($now_local); ?>" tabindex="-1" aria-hidden="true">
            </div>
        </div>

        <div class="toolbar">
            <div class="fmt-buttons">
                <button type="button" class="fmt-btn" data-cmd="bold" title="Bold (⌘B)"><b>B</b></button>
                <button type="button" class="fmt-btn" data-cmd="italic" title="Italic (⌘I)"><i>I</i></button>
                <button type="button" class="fmt-btn" data-cmd="strikeThrough" title="Strikethrough"><s>S</s></button>
                <button type="button" class="fmt-btn" data-cmd="code" title="Inline code">&lt;/&gt;</button>
                <button type="button" class="fmt-btn" data-cmd="blockquote" title="Quote">“”</button>
                <button type="button" class="fmt-btn" data-cmd="insertUnorderedList" title="Bullet list">•</button>
                <button type="button" class="fmt-btn" data-cmd="link" title="Link (⌘K)">🔗</button>
                <button type="button" class="fmt-btn" id="imageBtn" title="Upload image from computer">🖼</button>
                <button type="button" class="fmt-btn" id="imageUrlBtn" title="Add image by URL" style="width:auto;padding:0 0.45rem;border-radius:999px;font-size:0.75rem;">IMG URL</button>
                <input type="file" id="imageInput" accept="image/jpeg,image/png,image/gif,image/webp" multiple style="display:none;">
            </div>

            <div class="actions">
                <span class="char-count" id="charCount">0</span>
                <button type="button" class="btn btn--ghost" id="clearBtn" title="Clear composer and start over">Clear</button>
                <button type="button" class="btn btn--primary" id="publishBtn">Post</button>
            </div>
        </div>
    </div>

    <div class="banner" id="banner"></div>
    <p class="hint">⌘+Enter to publish · Paste or drag images directly · YouTube, X &amp; web links auto-preview</p>
    <p class="hint" style="margin-top:0.25rem;opacity:0.75;">Last updated: <?php echo esc_html($last_updated); ?></p>
</div>

<script>
(() => {
    const REST_BASE = <?php echo wp_json_encode($rest_base); ?>;
    const NONCE = <?php echo wp_json_encode($nonce); ?>;

    const editor = document.getElementById('editor');
    const card = document.getElementById('composerCard');
    const mediaGrid = document.getElementById('mediaGrid');
    const youtubeList = document.getElementById('youtubeList');
    const xList = document.getElementById('xList');
    const linkCardSlot = document.getElementById('linkCardSlot');
    const charCount = document.getElementById('charCount');
    const publishBtn = document.getElementById('publishBtn');
    const clearBtn = document.getElementById('clearBtn');
    const loadPostBtn = document.getElementById('loadPostBtn');
    const editBar = document.getElementById('editBar');
    const editBarLabel = document.getElementById('editBarLabel');
    const cancelEditBtn = document.getElementById('cancelEditBtn');
    const banner = document.getElementById('banner');
    const imageBtn = document.getElementById('imageBtn');
    const imageUrlBtn = document.getElementById('imageUrlBtn');
    const imageInput = document.getElementById('imageInput');
    const seoTitleInput = document.getElementById('seoTitleInput');
    const slugInput = document.getElementById('slugInput');
    const tagsInput = document.getElementById('tagsInput');
    const dateInput = document.getElementById('dateInput');
    const datePickerBtn = document.getElementById('datePickerBtn');
    const datePicker = document.getElementById('datePicker');

    let seoTitleManual = false;
    let slugManual = false;

    function autoSeoTitle(text) {
        const cleaned = (text || '')
            .replace(/https?:\/\/\S+/gi, '')
            .replace(/[*_`#>~\[\]]+/g, '')
            .replace(/\s+/g, ' ')
            .trim();
        if (!cleaned) return '';
        const max = 65;
        if (cleaned.length <= max) return cleaned;
        let cut = cleaned.slice(0, max);
        const lastSpace = cut.lastIndexOf(' ');
        if (lastSpace > max * 0.5) cut = cut.slice(0, lastSpace);
        return cut.replace(/[.,;:\s]+$/, '') + '…';
    }

    function slugify(text) {
        const cleaned = (text || '')
            .replace(/https?:\/\/\S+/gi, '')
            .replace(/[*_`#>~\[\]()]+/g, ' ')
            .trim();
        const words = cleaned.split(/\s+/).filter(Boolean).slice(0, 6).join(' ');
        return words
            .toLowerCase()
            .normalize('NFKD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '');
    }

    function syncAutoFields() {
        const text = editor.innerText || '';
        if (!seoTitleManual) {
            seoTitleInput.value = autoSeoTitle(text);
        }
        if (!slugManual) {
            slugInput.value = slugify(text);
        }
    }

    seoTitleInput.addEventListener('input', () => {
        seoTitleManual = seoTitleInput.value.trim() !== '';
    });
    seoTitleInput.addEventListener('blur', () => {
        if (seoTitleInput.value.trim() === '') {
            seoTitleManual = false;
            syncAutoFields();
        }
    });

    slugInput.addEventListener('input', () => {
        const val = slugInput.value.trim();
        slugManual = val !== '';
    });
    slugInput.addEventListener('blur', () => {
        if (slugInput.value.trim() === '') {
            slugManual = false;
            syncAutoFields();
        } else {
            slugInput.value = slugInput.value
                .toLowerCase()
                .replace(/[^a-z0-9-]+/g, '-')
                .replace(/^-+|-+$/g, '');
        }
    });

    function localNowIso() {
        const d = new Date();
        const pad = (n) => String(n).padStart(2, '0');
        return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
    }

    datePickerBtn.addEventListener('click', () => {
        datePicker.max = localNowIso();
        if (typeof datePicker.showPicker === 'function') {
            datePicker.showPicker();
        } else {
            datePicker.focus();
            datePicker.click();
        }
    });

    datePicker.addEventListener('change', () => {
        if (datePicker.value) {
            dateInput.value = datePicker.value.replace('T', ' ');
        }
    });

    const DEFAULT_CAT_ID = <?php echo (int) $default_cat_id; ?>;
    const state = {
        editingId: null,
        images: [],          // [{ id, url, alt }]
        dismissedImages: new Set(),
        youtube: new Map(),  // videoId -> preview object
        dismissedYt: new Set(),
        xPosts: new Map(),   // statusId -> preview object
        dismissedX: new Set(),
        linkPreview: null,
        dismissedUrls: new Set(),
        pendingUrls: new Set(),
        uploading: 0,
    };

    function resetComposer() {
        state.editingId = null;
        editBar.classList.remove('show');
        editBarLabel.textContent = '';
        publishBtn.textContent = 'Post';
        editor.innerHTML = '';
        seoTitleInput.value = '';
        seoTitleManual = false;
        slugInput.value = '';
        slugManual = false;
        tagsInput.value = '';
        dateInput.value = '';
        datePicker.value = '';
        document.querySelectorAll('.cat-chip input').forEach((input) => {
            input.checked = Number(input.value) === DEFAULT_CAT_ID;
            input.closest('.cat-chip').classList.toggle('selected', input.checked);
        });
        state.images = [];
        state.dismissedImages.clear();
        state.youtube.clear();
        state.dismissedYt.clear();
        state.xPosts.clear();
        state.dismissedX.clear();
        state.linkPreview = null;
        state.dismissedUrls.clear();
        renderMedia();
        renderYoutube();
        renderXPosts();
        renderLinkCard();
        updateCharCount();
        editor.focus();
    }

    async function loadPostForEdit(idOrUrl) {
        const query = String(idOrUrl || '').trim();
        if (!query) return;
        loadPostBtn.disabled = true;
        clearBanner();
        try {
            const resp = await fetch(`${REST_BASE}/load`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': NONCE,
                },
                credentials: 'same-origin',
                body: JSON.stringify({ id: query }),
            });
            const data = await resp.json();
            if (!resp.ok) throw new Error(data.message || 'Failed to load post');

            resetComposer();
            state.editingId = Number(data.id);
            editBarLabel.innerHTML = `Editing post <strong>#${data.id}</strong>${data.title ? ` (“${esc(data.title)}”)` : ''}`;
            editBar.classList.add('show');
            publishBtn.textContent = 'Update';

            editor.innerHTML = data.html || '';
            seoTitleInput.value = data.seo_title || '';
            seoTitleManual = Boolean(data.seo_title);
            slugInput.value = data.slug || '';
            slugManual = Boolean(data.slug);
            tagsInput.value = data.tags || '';
            dateInput.value = data.date || '';

            const catSet = new Set((data.categories || []).map(Number));
            document.querySelectorAll('.cat-chip input').forEach((input) => {
                input.checked = catSet.has(Number(input.value));
                input.closest('.cat-chip').classList.toggle('selected', input.checked);
            });

            state.images = Array.isArray(data.images) ? data.images.map((im) => ({
                id: Number(im.id || 0),
                url: String(im.url || ''),
                alt: String(im.alt || ''),
            })).filter((im) => im.url) : [];
            renderMedia();

            if (data.link_preview && data.link_preview.url) {
                state.linkPreview = data.link_preview;
                renderLinkCard();
            }

            for (const ytUrl of (data.youtube_urls || [])) {
                fetchPreview(ytUrl);
            }
            for (const xUrl of (data.x_urls || [])) {
                fetchPreview(xUrl);
            }

            updateCharCount();
            editor.focus();
        } catch (err) {
            showBanner('err', esc(err.message));
        } finally {
            loadPostBtn.disabled = false;
        }
    }

    loadPostBtn.addEventListener('click', () => {
        const input = prompt('Enter post ID, slug, or post URL to load:');
        if (input && input.trim()) {
            loadPostForEdit(input.trim());
        }
    });

    cancelEditBtn.addEventListener('click', () => {
        clearBanner();
        resetComposer();
    });

    clearBtn.addEventListener('click', () => {
        const hasContent = Boolean(
            (editor.innerText || '').trim()
            || state.images.length
            || state.youtube.size
            || state.xPosts.size
            || state.linkPreview
            || seoTitleInput.value.trim()
            || slugInput.value.trim()
            || tagsInput.value.trim()
            || dateInput.value.trim()
            || state.editingId
        );
        if (hasContent && !confirm('Clear the composer and start over?')) {
            return;
        }
        clearBanner();
        resetComposer();
    });

    const URL_RE = /\bhttps?:\/\/[^\s<>"'\)\]]+/gi;

    function showBanner(type, html) {
        banner.className = 'banner show ' + type;
        banner.innerHTML = html;
    }

    function clearBanner() {
        banner.className = 'banner';
        banner.innerHTML = '';
    }

    function esc(str) {
        const d = document.createElement('div');
        d.textContent = str || '';
        return d.innerHTML;
    }

    function stripTrailingPunct(url) {
        return url.replace(/[.,!?;:]+$/, '');
    }

    function extractYoutubeId(url) {
        try {
            const u = new URL(url);
            const host = u.hostname.replace(/^www\./, '').toLowerCase();
            if (host === 'youtu.be') {
                const m = u.pathname.match(/^\/([A-Za-z0-9_-]{11})(?:\/|$)/);
                return m ? m[1] : null;
            }
            if (['youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtube-nocookie.com'].includes(host)) {
                const v = u.searchParams.get('v');
                if (v && /^[A-Za-z0-9_-]{11}$/.test(v)) return v;
                const m = u.pathname.match(/^\/(?:shorts|embed|live|v)\/([A-Za-z0-9_-]{11})(?:\/|$)/);
                return m ? m[1] : null;
            }
        } catch {}
        return null;
    }

    function extractXStatusId(url) {
        try {
            const u = new URL(url);
            const host = u.hostname.replace(/^(?:www\.|mobile\.)/, '').toLowerCase();
            if (host !== 'x.com' && host !== 'twitter.com') return null;
            const m = u.pathname.match(/^\/(?:[A-Za-z0-9_]{1,15}|i\/web)\/status(?:es)?\/(\d+)(?:\/|$)/i);
            return m ? m[1] : null;
        } catch {}
        return null;
    }

    function isLikelyImageUrl(url) {
        try {
            const u = new URL(url);
            if (/\.(?:jpe?g|png|gif|webp|avif)$/i.test(u.pathname)) return true;
            if (u.hostname.toLowerCase() === 'pbs.twimg.com' && u.pathname.startsWith('/media/')) return true;
        } catch {}
        return false;
    }

    function addImageUrl(url) {
        const clean = (url || '').trim();
        if (!/^https?:\/\//i.test(clean)) return false;
        if (state.images.some((im) => im.url === clean)) return false;
        state.images.push({ id: 0, url: clean, alt: '' });
        renderMedia();
        return true;
    }

    function updateCharCount() {
        const text = (editor.innerText || '').trim();
        charCount.textContent = text.length;
        syncAutoFields();
    }

    // Category chips toggle styling
    document.querySelectorAll('.cat-chip input').forEach((input) => {
        input.addEventListener('change', () => {
            input.closest('.cat-chip').classList.toggle('selected', input.checked);
        });
    });

    // Formatting toolbar
    document.querySelectorAll('.fmt-btn[data-cmd]').forEach((btn) => {
        btn.addEventListener('mousedown', (e) => e.preventDefault());
        btn.addEventListener('click', () => {
            editor.focus();
            const cmd = btn.dataset.cmd;
            if (cmd === 'code') {
                const sel = window.getSelection();
                if (sel && sel.rangeCount && !sel.isCollapsed) {
                    const code = document.createElement('code');
                    code.textContent = sel.toString();
                    const range = sel.getRangeAt(0);
                    range.deleteContents();
                    range.insertNode(code);
                    range.setStartAfter(code);
                    range.collapse(true);
                    sel.removeAllRanges();
                    sel.addRange(range);
                }
            } else if (cmd === 'blockquote') {
                document.execCommand('formatBlock', false, 'blockquote');
            } else if (cmd === 'link') {
                const url = prompt('Enter URL (https://...)');
                if (url && /^https?:\/\//i.test(url.trim())) {
                    const sel = window.getSelection();
                    if (sel && sel.isCollapsed) {
                        document.execCommand('insertHTML', false, `<a href="${esc(url.trim())}" target="_blank" rel="noopener noreferrer">${esc(url.trim())}</a>`);
                    } else {
                        document.execCommand('createLink', false, url.trim());
                    }
                    scheduleUrlScan();
                }
            } else {
                document.execCommand(cmd, false, null);
            }
            updateCharCount();
        });
    });

    // Keyboard shortcuts
    editor.addEventListener('keydown', (e) => {
        if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') {
            e.preventDefault();
            submitPost('publish');
        } else if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
            e.preventDefault();
            document.querySelector('.fmt-btn[data-cmd="link"]').click();
        }
    });

    // Clean paste for text/HTML from X & support pasting images directly
    editor.addEventListener('paste', async (e) => {
        const items = Array.from(e.clipboardData?.items || []);
        const imageFiles = items
            .filter((it) => it.kind === 'file' && it.type.startsWith('image/'))
            .map((it) => it.getAsFile())
            .filter(Boolean);

        if (imageFiles.length > 0) {
            e.preventDefault();
            for (const file of imageFiles) {
                await uploadImage(file);
            }
            return;
        }

        const html = e.clipboardData?.getData('text/html');
        const text = e.clipboardData?.getData('text/plain') || '';
        if (html) {
            e.preventDefault();
            const cleaned = sanitizePastedHtml(html);
            document.execCommand('insertHTML', false, cleaned || esc(text).replace(/\n/g, '<br>'));
            updateCharCount();
            scheduleUrlScan();
        } else if (text) {
            e.preventDefault();
            document.execCommand('insertText', false, text);
            updateCharCount();
            scheduleUrlScan();
        }
    });

    function sanitizePastedHtml(raw) {
        const doc = new DOMParser().parseFromString(raw, 'text/html');
        const allowed = new Set(['P', 'DIV', 'BR', 'STRONG', 'B', 'EM', 'I', 'S', 'DEL', 'CODE', 'BLOCKQUOTE', 'UL', 'OL', 'LI', 'A']);
        function walk(node) {
            if (node.nodeType === Node.TEXT_NODE) {
                return esc(node.nodeValue);
            }
            if (node.nodeType !== Node.ELEMENT_NODE) return '';
            const tag = node.tagName.toUpperCase();
            if (tag === 'SCRIPT' || tag === 'STYLE') return '';
            let inner = '';
            node.childNodes.forEach((c) => { inner += walk(c); });
            if (!allowed.has(tag)) return inner;
            if (tag === 'BR') return '<br>';
            if (tag === 'A') {
                const href = node.getAttribute('href') || '';
                if (!/^https?:\/\//i.test(href)) return inner;
                return `<a href="${esc(href)}" target="_blank" rel="noopener noreferrer">${inner}</a>`;
            }
            const outTag = tag === 'B' ? 'strong' : (tag === 'I' ? 'em' : tag.toLowerCase());
            return `<${outTag}>${inner}</${outTag}>`;
        }
        return walk(doc.body);
    }

    // Drag & drop + file picker + URL images
    imageBtn.addEventListener('click', () => imageInput.click());
    imageUrlBtn.addEventListener('click', () => {
        const raw = prompt('Paste image URL (https://...)');
        if (!raw) return;
        const url = raw.trim();
        if (!/^https?:\/\//i.test(url)) {
            showBanner('err', 'Please enter a valid http(s) image URL.');
            return;
        }
        state.dismissedImages.delete(url);
        addImageUrl(url);
        clearBanner();
    });
    imageInput.addEventListener('change', async () => {
        const files = Array.from(imageInput.files || []);
        imageInput.value = '';
        for (const f of files) {
            await uploadImage(f);
        }
    });

    card.addEventListener('dragover', (e) => {
        e.preventDefault();
        card.classList.add('dragover');
    });
    card.addEventListener('dragleave', () => card.classList.remove('dragover'));
    card.addEventListener('drop', async (e) => {
        e.preventDefault();
        card.classList.remove('dragover');
        const files = Array.from(e.dataTransfer?.files || []).filter((f) => f.type.startsWith('image/'));
        for (const f of files) {
            await uploadImage(f);
        }
    });

    async function uploadImage(file) {
        state.uploading++;
        publishBtn.disabled = true;
        clearBanner();
        try {
            const fd = new FormData();
            fd.append('file', file, file.name || 'paste.png');
            const resp = await fetch(`${REST_BASE}/upload`, {
                method: 'POST',
                headers: { 'X-WP-Nonce': NONCE },
                credentials: 'same-origin',
                body: fd,
            });
            const data = await resp.json();
            if (!resp.ok) throw new Error(data.message || 'Image upload failed');
            state.images.push(data);
            renderMedia();
        } catch (err) {
            showBanner('err', esc(err.message));
        } finally {
            state.uploading--;
            publishBtn.disabled = state.uploading > 0;
        }
    }

    function renderMedia() {
        const count = state.images.length;
        if (count === 0) {
            mediaGrid.style.display = 'none';
            mediaGrid.className = 'media-grid';
            mediaGrid.innerHTML = '';
            return;
        }
        const variant = count <= 4 ? String(count) : 'many';
        mediaGrid.style.display = 'grid';
        mediaGrid.className = `media-grid media-grid--${variant}`;
        mediaGrid.innerHTML = state.images.map((img, i) => `
            <div class="media-item">
                <img src="${esc(img.url)}" alt="" referrerpolicy="no-referrer">
                <button type="button" class="dismiss-btn" data-remove-img="${i}" title="Remove image">&times;</button>
            </div>
        `).join('');
        mediaGrid.querySelectorAll('[data-remove-img]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const idx = Number(btn.dataset.removeImg);
                const removed = state.images[idx];
                if (removed && !removed.id && removed.url) {
                    state.dismissedImages.add(removed.url);
                }
                state.images.splice(idx, 1);
                renderMedia();
            });
        });
    }

    // URL detection & preview fetching
    let scanTimer = null;
    function scheduleUrlScan() {
        clearTimeout(scanTimer);
        scanTimer = setTimeout(scanUrls, 500);
    }

    editor.addEventListener('input', () => {
        updateCharCount();
        scheduleUrlScan();
    });

    function collectUrls() {
        const urls = new Set();
        const text = editor.innerText || '';
        const matches = text.match(URL_RE) || [];
        matches.forEach((m) => urls.add(stripTrailingPunct(m)));
        editor.querySelectorAll('a[href]').forEach((a) => {
            if (/^https?:\/\//i.test(a.href)) urls.add(a.href);
        });
        return Array.from(urls);
    }

    async function scanUrls() {
        const urls = collectUrls();

        // Detect image URLs, YouTube, & X links first
        for (const url of urls) {
            if (isLikelyImageUrl(url)) {
                if (!state.dismissedImages.has(url)) {
                    addImageUrl(url);
                }
                continue;
            }
            const ytId = extractYoutubeId(url);
            if (ytId && !state.youtube.has(ytId) && !state.dismissedYt.has(ytId) && !state.pendingUrls.has(url)) {
                fetchPreview(url);
                continue;
            }
            const xId = extractXStatusId(url);
            if (xId && !state.xPosts.has(xId) && !state.dismissedX.has(xId) && !state.pendingUrls.has(url)) {
                fetchPreview(url);
            }
        }

        // Detect first non-YouTube/non-X/non-image web link for a preview card (if we don't have one yet)
        if (!state.linkPreview) {
            for (const url of urls) {
                if (isLikelyImageUrl(url) || extractYoutubeId(url) || extractXStatusId(url)) continue;
                if (state.dismissedUrls.has(url) || state.dismissedImages.has(url) || state.pendingUrls.has(url)) continue;
                fetchPreview(url);
                break;
            }
        }
    }

    async function fetchPreview(url) {
        state.pendingUrls.add(url);
        try {
            const resp = await fetch(`${REST_BASE}/preview`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': NONCE,
                },
                credentials: 'same-origin',
                body: JSON.stringify({ url }),
            });
            if (!resp.ok) return;
            const data = await resp.json();
            if (data.type === 'image' && data.url) {
                if (!state.dismissedImages.has(data.url)) {
                    addImageUrl(data.url);
                }
            } else if (data.type === 'youtube' && data.video_id) {
                if (!state.dismissedYt.has(data.video_id)) {
                    state.youtube.set(data.video_id, data);
                    renderYoutube();
                }
            } else if (data.type === 'x' && data.status_id) {
                if (!state.dismissedX.has(data.status_id)) {
                    state.xPosts.set(data.status_id, data);
                    renderXPosts();
                }
            } else if (data.type === 'link' && (data.title || data.image || data.description)) {
                if (!state.linkPreview && !state.dismissedUrls.has(url)) {
                    state.linkPreview = data;
                    renderLinkCard();
                }
            }
        } catch {
            // Silently ignore unreachable preview URLs
        } finally {
            state.pendingUrls.delete(url);
        }
    }

    function renderYoutube() {
        if (state.youtube.size === 0) {
            youtubeList.innerHTML = '';
            return;
        }
        youtubeList.innerHTML = Array.from(state.youtube.values()).map((yt) => `
            <div class="preview-card" style="margin-bottom:0.5rem;">
                <button type="button" class="dismiss-btn" data-remove-yt="${esc(yt.video_id)}" title="Don't embed video">&times;</button>
                ${yt.image ? `<img class="preview-card__img" src="${esc(yt.image)}" alt="">` : ''}
                <div class="preview-card__body">
                    <div class="preview-card__domain"><span class="preview-card__badge">YouTube</span> ${esc(yt.author || 'youtube.com')}</div>
                    <div class="preview-card__title">${esc(yt.title)}</div>
                </div>
            </div>
        `).join('');
        youtubeList.querySelectorAll('[data-remove-yt]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const id = btn.dataset.removeYt;
                state.youtube.delete(id);
                state.dismissedYt.add(id);
                renderYoutube();
            });
        });
    }

    function renderXPosts() {
        if (state.xPosts.size === 0) {
            xList.innerHTML = '';
            return;
        }
        xList.innerHTML = Array.from(state.xPosts.values()).map((xp) => `
            <div class="preview-card" style="margin-bottom:0.5rem;">
                <button type="button" class="dismiss-btn" data-remove-x="${esc(xp.status_id)}" title="Don't embed X post">&times;</button>
                <div class="preview-card__body">
                    <div class="preview-card__domain"><span class="preview-card__badge preview-card__badge--x">𝕏</span> ${esc(xp.author)}</div>
                    ${xp.text ? `<div class="preview-card__title" style="font-weight:400;">${esc(xp.text)}</div>` : `<div class="preview-card__desc">${esc(xp.url)}</div>`}
                </div>
            </div>
        `).join('');
        xList.querySelectorAll('[data-remove-x]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const id = btn.dataset.removeX;
                state.xPosts.delete(id);
                state.dismissedX.add(id);
                renderXPosts();
            });
        });
    }

    function renderLinkCard() {
        const lp = state.linkPreview;
        if (!lp) {
            linkCardSlot.innerHTML = '';
            return;
        }
        linkCardSlot.innerHTML = `
            <div class="preview-card">
                <button type="button" class="dismiss-btn" id="dismissLinkCard" title="Remove link preview">&times;</button>
                ${lp.image ? `<img class="preview-card__img" src="${esc(lp.image)}" alt="" referrerpolicy="no-referrer">` : ''}
                <div class="preview-card__body">
                    <div class="preview-card__domain">${esc(lp.domain)}</div>
                    ${lp.title ? `<div class="preview-card__title">${esc(lp.title)}</div>` : ''}
                    ${lp.description ? `<div class="preview-card__desc">${esc(lp.description)}</div>` : ''}
                </div>
            </div>
        `;
        document.getElementById('dismissLinkCard').addEventListener('click', () => {
            state.dismissedUrls.add(lp.url);
            state.linkPreview = null;
            renderLinkCard();
            scanUrls();
        });
    }

    async function submitPost(status) {
        if (state.uploading > 0) return;
        const html = editor.innerHTML.trim();
        const youtubeUrls = Array.from(state.youtube.values()).map((y) => y.url);
        const xUrls = Array.from(state.xPosts.values()).map((x) => x.url);
        if (!html && state.images.length === 0 && youtubeUrls.length === 0 && xUrls.length === 0 && !state.linkPreview) {
            showBanner('err', 'Write something or attach media first.');
            return;
        }

        const postDate = dateInput.value.trim();

        const categories = Array.from(document.querySelectorAll('.cat-chip input:checked')).map((el) => Number(el.value));
        publishBtn.disabled = true;
        clearBanner();

        try {
            const resp = await fetch(`${REST_BASE}/publish`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': NONCE,
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    post_id: state.editingId || 0,
                    html,
                    youtube_urls: youtubeUrls,
                    x_urls: xUrls,
                    images: state.images,
                    link_preview: state.linkPreview,
                    categories,
                    tags: tagsInput.value,
                    seo_title: seoTitleInput.value.trim(),
                    slug: slugInput.value.trim(),
                    date: postDate,
                    status,
                }),
            });
            const data = await resp.json();
            if (!resp.ok) throw new Error(data.message || 'Publish failed');

            const verb = data.updated ? `Updated #${data.id}!` : `Published #${data.id}!`;
            showBanner('ok', `${verb} <a href="${esc(data.url)}" target="_blank">View post</a> · <a href="${esc(data.edit_url)}" target="_blank">Edit in WP</a>`);

            resetComposer();
        } catch (err) {
            showBanner('err', esc(err.message));
        } finally {
            publishBtn.disabled = false;
        }
    }

    publishBtn.addEventListener('click', () => submitPost('publish'));

    const editParam = new URLSearchParams(window.location.search).get('edit');
    if (editParam) {
        loadPostForEdit(editParam);
    } else {
        editor.focus();
    }
})();
</script>
</body>
</html>
    <?php
}
