<?php
require_once 'common.php';
require_once 'gallery/images.php';
?>

<!DOCTYPE HTML>
<html>
<?php
$pageTitle = 'EMRAH DIRIL';
$canonicalUrl = 'https://emrahdiril.com';
include '_partials/head.php';
?>
<body>

<div class="container">
	<?php include '_partials/header.php'; ?>

	<?php
	$galleryGroups = gallery_groups();
	$galleryFolder = array_key_first($galleryGroups);
	$galleryFiles = $galleryGroups[$galleryFolder] ?? [];
	$galleryCatalog = [];
	$galleryCount = count($galleryFiles);
	foreach ($galleryFiles as $i => $f) {
		$galleryCatalog[$f] = $galleryCount - $i;
	}
	$galleryPicks = $galleryFiles;
	shuffle($galleryPicks);
	?>
	<?php if ($galleryFolder !== null): ?>
	<div class="p-4 mb-5">
		<h2 class="mb-3"><a href="/gallery/">GALLERY <i class="fa-solid fa-angle-right"></i></a></h2>
		<div class="gallery-strip">
			<?php foreach (array_slice($galleryPicks, 0, 4) as $file): ?>
			<?php $galleryMeta = gallery_artwork_meta($galleryFolder, $file, $galleryCatalog[$file]); ?>
			<a href="/gallery/<?php echo htmlspecialchars(gallery_page_path($galleryFolder, $file)); ?>">
				<img src="/gallery/<?php echo htmlspecialchars(gallery_image_path($galleryFolder, $file)); ?>" alt="<?php echo htmlspecialchars($galleryMeta['alt']); ?>" loading="lazy">
			</a>
			<?php endforeach; ?>
		</div>
	</div>
	<?php endif; ?>

	<div class="p-4 mb-5">
        <h2 class="mb-3" id="projects"><a href="#projects" class="text-decoration-none text-reset">PROJECTS</a></h2>
		<div class="mb-0">
			<?php
			$recentProjects = getProjects();
			$highlightedProjects = [];
			$otherProjects = [];

			foreach ($recentProjects as $project) {
				if (!empty($project['highlight']) && count($highlightedProjects) < 4) {
					$highlightedProjects[] = $project;
				} else {
					$otherProjects[] = $project;
				}
			}
			?>
			<?php if (!empty($highlightedProjects)): ?>
			<div class="project-cards">
				<?php foreach ($highlightedProjects as $project): ?>
				<div class="project-card" id="<?php echo htmlspecialchars($project['id']); ?>">
					<div class="project-card-header">
						<?php if (!empty($project['url'])): ?>
							<a class="project-card-title" href="<?php echo htmlspecialchars($project['url']); ?>"><?php echo htmlspecialchars($project['name']); ?></a>
						<?php else: ?>
							<span class="project-card-title project-name"><?php echo htmlspecialchars($project['name']); ?></span>
						<?php endif; ?>
						<?php if (!empty($project['github_url']) || !empty($project['instagram_url'])): ?>
						<span class="project-card-links">
							<?php if (!empty($project['github_url'])): ?>
								<a href="<?php echo htmlspecialchars($project['github_url']); ?>" title="GitHub"><i class="fab fa-github"></i></a>
							<?php endif; ?>
							<?php if (!empty($project['instagram_url'])): ?>
								<a href="<?php echo htmlspecialchars($project['instagram_url']); ?>" title="Instagram"><i class="fab fa-instagram"></i></a>
							<?php endif; ?>
						</span>
						<?php endif; ?>
					</div>
					<p class="project-card-desc"><?php echo htmlspecialchars($project['description']); ?></p>
				</div>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>
			<?php if (!empty($otherProjects)): ?>
			<ul class="list-unstyled">
			<?php
			foreach ($otherProjects as $project) {
				echo '<li id="' . htmlspecialchars($project['id']) . '">';

				// Projects still in private development may not have a public URL yet.
				if (!empty($project['url'])) {
					echo '<a href="' . htmlspecialchars($project['url']) . '">' . htmlspecialchars($project['name']) . '</a>';
				} else {
					echo '<span class="project-name">' . htmlspecialchars($project['name']) . '</span>';
				}
				
				// Add GitHub link if available
				if (isset($project['github_url']) && !empty($project['github_url'])) {
					echo ' <a href="' . htmlspecialchars($project['github_url']) . '"><i class="fab fa-github"></i></a>';
				}
				
				// Add Instagram link if available
				if (isset($project['instagram_url']) && !empty($project['instagram_url'])) {
					echo ' <a href="' . htmlspecialchars($project['instagram_url']) . '"><i class="fab fa-instagram"></i></a>';
				}
				
				echo '<p>' . htmlspecialchars($project['description']) . '</p>';
				echo '</li>';
			}
			?>
			</ul>
			<?php endif; ?>
		</div>
	</div>

    <div class="p-4 mb-4">
        <h2 class="mb-3"><a href="/notes">NOTES <i class="fa-solid fa-angle-right"></i></a></h2>
		<div class="mb-0">
            <?php
            $notes = getRecentNotes(4);

            if (empty($notes)) {
                echo '<p class="empty-state">Notes coming soon...</p>';
            } else {
                echo '<ul class="list-unstyled">';
                foreach ($notes as $note) {
                    echo '<li class="note-item" id="' . htmlspecialchars($note['id']) . '">';
                    echo '<a href="' . htmlspecialchars($note['url']) . '">' . htmlspecialchars($note['title']) . '</a>';

                    // Display date
                    echo '<div class="note-date fs-6">' . htmlspecialchars($note['date']) . '</div>';

                    // Display excerpt if available
                    if (!empty($note['excerpt'])) {
                        echo '<p class="note-excerpt">' . htmlspecialchars($note['excerpt']) . '</p>';
                    }

                    echo '</li>';
                }
                echo '</ul>';
            }
            ?>
		</div>
	</div>

	<?php include '_partials/footer.php'; ?>
</div>		
</body>
</html>
