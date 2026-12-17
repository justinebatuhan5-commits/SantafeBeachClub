<?php
/** Administrator navigation for guest reviews, contact inquiries, and AI concierge. */
$guest_communications_active = $guest_communications_active ?? ($active_page ?? 'reviews');
?>
<nav class="guest-communications-tabs" aria-label="Guest communications sections">
    <a href="admin_reviews"
       class="guest-communications-tab <?php echo $guest_communications_active === 'reviews' ? 'active' : ''; ?>"
       <?php echo $guest_communications_active === 'reviews' ? 'aria-current="page"' : ''; ?>>
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
        <span>Reviews</span>
    </a>
    <a href="admin_inquiries"
       class="guest-communications-tab <?php echo $guest_communications_active === 'inquiries' ? 'active' : ''; ?>"
       <?php echo $guest_communications_active === 'inquiries' ? 'aria-current="page"' : ''; ?>>
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
        <span>Inquiries</span>
    </a>
</nav>
