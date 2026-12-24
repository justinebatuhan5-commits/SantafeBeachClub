    <main>
        <section class="gallery-hero" aria-labelledby="gallery-title">
            <div class="gallery-shell">
                <h1 id="gallery-title">Photo gallery</h1>
                <p>
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
                    Santa Fe, Bantayan Island
                </p>
            </div>
        </section>

        <section class="gallery-shell gallery-showcase" aria-label="Resort photographs">
            <?php if ($photoTotal > 0): ?>
            <div class="gallery-intro">
                <h2 id="gallery-count-pill"><?= htmlspecialchars($countLabel, ENT_QUOTES, 'UTF-8') ?></h2>
                <button type="button" class="gallery-btn-primary" id="gallerySlideshowBtn" aria-haspopup="dialog">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg>
                    Open viewer
                </button>
            </div>
            <?php else: ?>
                <div class="gallery-empty">
                    <div class="gallery-empty-icon" aria-hidden="true">
                        <svg xmlns="http://www.w3.org/2000/svg" width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="12" cy="12" r="3.5"/><path d="M7 5l1.2-2h7.6L17 5"/></svg>
                    </div>
                    <h3>More photographs coming soon</h3>
                    <p>Explore our rooms while we update the gallery.</p>
                    <a class="gallery-btn-primary" href="rooms#room-choice">Browse rooms <span aria-hidden="true">&rarr;</span></a>
                </div>
            <?php endif; ?>
            <?php if ($photoTotal > 0): ?>
                <div class="photo-grid is-uniform" id="photoGrid">
                    <?php foreach ($photoItems as $idx => $p):
                        $imgSrc = get_image_url($p['file_name'], 'assets/logo.jpg', 'assets/gallery/');
                        $createdTs = !empty($p['created_at']) ? strtotime($p['created_at']) : false;
                        $dateLabel = $createdTs ? date('M j, Y', $createdTs) : 'Resort Collection';
                    ?>
                    <button type="button"
                            class="photo-card"
                            data-index="<?php echo (int) $idx; ?>"
                            data-date="<?php echo htmlspecialchars($dateLabel, ENT_QUOTES, 'UTF-8'); ?>"
                            aria-label="Enlarge photograph <?php echo (int) ($idx + 1); ?> of <?php echo (int) $photoTotal; ?> (<?php echo htmlspecialchars($dateLabel, ENT_QUOTES, 'UTF-8'); ?>)"
                            aria-haspopup="dialog">
                        <span class="photo-card-frame">
                            <img src="<?php echo htmlspecialchars($imgSrc, ENT_QUOTES, 'UTF-8'); ?>"
                                 alt="Santa Fe Beach Club photograph <?php echo (int) ($idx + 1); ?>"
                                 loading="<?php echo $idx < 5 ? 'eager' : 'lazy'; ?>"
                                 decoding="async">
                            <span class="photo-card-zoom" aria-hidden="true">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" y1="3" x2="14" y2="10"/><line x1="3" y1="21" x2="10" y2="14"/></svg>
                            </span>
                        </span>
                    </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="gallery-shell gallery-cta" aria-labelledby="gallery-cta-title">
            <div class="gallery-cta-copy">
                <h2 id="gallery-cta-title">Stay at Santa Fe Beach Club</h2>
                <p>Compare rooms and check availability for your dates.</p>
            </div>
            <div class="gallery-cta-actions">
                <a class="gallery-btn-secondary" href="location">View location</a>
                <a class="gallery-btn-primary" href="rooms#room-choice">View rooms <span aria-hidden="true">&rarr;</span></a>
            </div>
        </section>
    </main>
