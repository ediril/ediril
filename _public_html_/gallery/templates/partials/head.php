<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <title><?php echo escape_html($full_title ?? (!empty($page_title) ? $page_title . ' - Emrah Diril Gallery' : 'Emrah Diril Gallery')); ?></title>
    <?php if (!empty($meta_description)): ?>
    <meta name="description" content="<?php echo escape_html($meta_description); ?>">
    <?php endif; ?>
    <?php if (!empty($robots)): ?>
    <meta name="robots" content="<?php echo escape_html($robots); ?>">
    <?php endif; ?>
    <?php if (!empty($canonical)): ?>
    <link rel="canonical" href="<?php echo escape_html($canonical); ?>">
    <?php endif; ?>
    <?php if (!empty($rel_prev)): ?>
    <link rel="prev" href="<?php echo escape_html($rel_prev); ?>">
    <?php endif; ?>
    <?php if (!empty($rel_next)): ?>
    <link rel="next" href="<?php echo escape_html($rel_next); ?>">
    <?php endif; ?>
    <?php if (isset($og)): ?>
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?php echo escape_html($og['title']); ?>">
    <?php if (!empty($og['description'])): ?>
    <meta property="og:description" content="<?php echo escape_html($og['description']); ?>">
    <?php endif; ?>
    <meta property="og:url" content="<?php echo escape_html($og['url']); ?>">
    <?php if (!empty($og['image'])): ?>
    <meta property="og:image" content="<?php echo escape_html($og['image']); ?>">
    <meta name="twitter:card" content="summary_large_image">
    <?php endif; ?>
    <?php endif; ?>
    <?php if (!empty($json_ld)): ?>
    <script type="application/ld+json"><?php echo json_encode($json_ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></script>
    <?php endif; ?>

    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- Custom CSS -->
    <link rel="stylesheet" href="<?php echo get_asset_url('styles.css'); ?>">
</head>
<body<?php if (!empty($client_shuffle)): ?> data-shuffle="<?php echo escape_html($client_shuffle); ?>"<?php endif; ?>>
