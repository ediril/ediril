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
	$galleryPicks = $galleryGroups[$galleryFolder] ?? [];
	shuffle($galleryPicks);
	?>
	<?php if ($galleryFolder !== null): ?>
	<div class="p-4 mb-5">
		<h2 class="mb-3"><a href="/gallery/">GALLERY <i class="fa-solid fa-angle-right"></i></a></h2>
		<div class="gallery-strip">
			<?php foreach (array_slice($galleryPicks, 0, 4) as $file): ?>
			<a href="/gallery/<?php echo htmlspecialchars(gallery_page_path($galleryFolder, $file)); ?>">
				<img src="/gallery/<?php echo htmlspecialchars(gallery_image_path($galleryFolder, $file)); ?>" alt="<?php echo htmlspecialchars(pathinfo($file, PATHINFO_FILENAME)); ?>" loading="lazy">
			</a>
			<?php endforeach; ?>
		</div>
	</div>
	<?php endif; ?>

    <div class="p-4 mb-5">
        <div class="section-head mb-3">
            <h2 class="mb-0"><a href="/notes">NOTES <i class="fa-solid fa-angle-right"></i></a></h2>
            <a class="substack-button" href="<?php echo htmlspecialchars(SUBSTACK_URL); ?>">
                <svg class="icon-substack" viewBox="0 0 448 512" aria-hidden="true"><path fill="currentColor" d="M0 0h448v63H0zm0 115h448v63H0zm0 114h448v283L224 386 0 512z"/></svg>
                Subscribe
            </a>
        </div>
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

	<div class="p-4 mb-4">
        <h2 class="mb-3" id="projects"><a href="#projects" class="text-decoration-none text-reset">PROJECTS</a></h2>
		<div class="mb-0">
			<ul class="list-unstyled">
			<?php
			$recentProjects = getProjects();
			foreach ($recentProjects as $project) {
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
		</div>
	</div>

	<?php include '_partials/footer.php'; ?>
</div>		
</body>
</html>
