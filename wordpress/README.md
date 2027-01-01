# WordPress code for /notes

/notes is a WordPress install that isn't tracked in this repo. Code for it
lives here, and gets copied into the install by hand.

## mu-plugins/subtitle.php

Gives each post an optional `subtitle`. When a post has one:

- it shows under the post title on the post's page
- it becomes the page's `<title>` tag, the headline Google shows in search
  results ("How I got better at piano by ear – Emrah's Notes")

Posts without a subtitle look and behave as before.

The subtitle is a post meta field named `subtitle`, exposed in the REST API
(`meta.subtitle`), so wpsync can read and write it.

### Install

Copy the file into the WordPress install's must-use plugins folder:

```sh
mkdir -p _public_html_/notes/wp-content/mu-plugins
cp wordpress/mu-plugins/subtitle.php _public_html_/notes/wp-content/mu-plugins/
```

On the server, that's `/var/www/emrahdiril/notes/wp-content/mu-plugins/`.
WordPress loads every PHP file in that folder automatically. There's nothing
to activate, and it shows under Plugins → Must-Use.

To remove it, delete the file. Subtitles already saved stay in the database
but have no effect.

### Set a subtitle by hand

Until wpsync supports `subtitle`, set one through the REST API:

```sh
curl -u 'USER:APP_PASSWORD' -X POST \
  -H 'Content-Type: application/json' \
  -d '{"meta":{"subtitle":"How I got better at piano by ear"}}' \
  https://emrahdiril.com/notes/wp-json/wp/v2/posts/POST_ID
```

## mu-plugins/sitemap.php

Trims `/notes/wp-sitemap.xml` down to posts and pages (which includes the
`/notes/` index) by removing the `users` (author archive) and `taxonomies`
(category/tag archives) sitemap providers.

### Install

```sh
mkdir -p _public_html_/notes/wp-content/mu-plugins
cp wordpress/mu-plugins/sitemap.php _public_html_/notes/wp-content/mu-plugins/
```

On the server, copy it into `/var/www/emrahdiril/notes/wp-content/mu-plugins/`
(and `/var/www/emrahdiril/millionminds/notes/wp-content/mu-plugins/` for Million Minds).
To undo, delete the file.

## mu-plugins/quick-post.php

Adds a private X/Twitter-style composer at `/notes/wp-admin/quick-post` (also
linked under Posts → Quick Post and the admin bar's `+ New` menu) for
publishing titleless posts directly to WordPress:

- Returns a standard `404` when not logged in (or without `publish_posts`).
- Markdown input + rich-text toolbar (paragraphs, bullet/numbered lists, bold, italic, strikethrough, inline & fenced code, quotes, headings, links) + clean paste from X.
- Images from local drive (file picker, drag-and-drop, clipboard paste to Media Library) or image URLs (`IMG URL` button or pasted directly, including `pbs.twimg.com`); renders full-width for 1 image or an X-style side-by-side grid for 2+ images.
- Auto-detects YouTube URLs and X/Twitter status URLs (saves native WordPress embed blocks and registers `x.com` oEmbed) plus web links (fetches Open Graph preview image/title/description and embeds a dismissible link preview card).
- **Load post** button to load and edit an existing post by ID, slug, or URL (or via `?edit=<ID>`), switching the action button to **Update**.
- Auto-filled, editable HTML `<title>` field (stored in `_emd_seo_title` for browser tabs & search results while keeping `post_title` blank) and URL slug preview, category picker, optional tags, optional past date/datetime/timestamp (supports picker, `YYYY-MM-DD HH:MM`, ISO 8601, Unix seconds/ms, or X timestamps like `3:45 PM · Dec 15, 2026`; blank = now; future rejected), and `Cmd+Enter` to post.
- Renders titleless posts as clean excerpts in `/notes/` (with clickable date permalinks and "Read more →" when truncated) and sets `<title>` automatically.

### Install

```sh
mkdir -p _public_html_/notes/wp-content/mu-plugins
cp wordpress/mu-plugins/quick-post.php _public_html_/notes/wp-content/mu-plugins/
```

On the server, copy it into `/var/www/emrahdiril/notes/wp-content/mu-plugins/`.
No rewrite flush or activation needed. To remove it, delete the file.

## mu-plugins/notes-list.php

Replaces the `/notes/` post list (home, archives, search) with a clean,
consistent layout across titled essays and titleless quick-posts, aligns the
site header with the posts, and adds automatic system dark mode:

- Centers the header (`Emrah's Notes`, larger typography), post list, and
  footer in a clean `680px` reading column.
- Date-only display (`December 30, 2026`, with time hidden from public HTML
  while still sorting by exact timestamp) under titles and as a clickable
  permalink above titleless posts.
- Automatic excerpts on all posts (`Read more →` when truncated on titleless
  posts) and system dark mode via `prefers-color-scheme: dark`.

### Install

```sh
mkdir -p _public_html_/notes/wp-content/mu-plugins
cp wordpress/mu-plugins/notes-list.php _public_html_/notes/wp-content/mu-plugins/
```

On the server, copy it into `/var/www/emrahdiril/notes/wp-content/mu-plugins/`.
To undo, delete the file.
