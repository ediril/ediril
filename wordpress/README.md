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
