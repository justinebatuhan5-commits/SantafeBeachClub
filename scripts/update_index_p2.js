const fs = require('fs');
const p = 'c:/xampp/htdocs/SantaBeachClub-BookingSystem/frontend/index.php';
let content = fs.readFileSync(p, 'utf8');

// View All Rooms row
content = content.replace(
    '<div class="stays-cta-row">',
    '<div class="stays-cta-row text-center mt-12">'
);
content = content.replace(
    '<a href="rooms" class="btn-see-all-rooms">View All Room Details &rarr;</a>',
    '<a href="rooms" class="btn-secondary !inline-flex items-center gap-2">View All Room Details &rarr;</a>'
);

// Experience Section
content = content.replace(
    '<section class="experience-section" aria-labelledby="resort-story-title">',
    '<section class="experience-section py-20 px-[5%] bg-cream border-y border-warm-gray" aria-labelledby="resort-story-title">'
);
content = content.replace(
    '<div class="experience-inner">',
    '<div class="experience-inner max-w-[1400px] mx-auto grid grid-cols-1 lg:grid-cols-2 gap-12 items-center">'
);
content = content.replace(
    '<span class="experience-kicker">Discover Santa Fe</span>',
    '<span class="experience-kicker text-bronze uppercase tracking-[2px] text-xs font-heading font-bold mb-2 block">Discover Santa Fe</span>'
);
content = content.replace(
    '<h2 class="experience-heading" id="resort-story-title">A relaxed island stay near the shore.</h2>',
    '<h2 class="experience-heading font-serif text-3xl md:text-5xl text-resort-dark mb-6 leading-tight" id="resort-story-title">A relaxed island stay near the shore.</h2>'
);
content = content.replace(
    '<p class="experience-lead">Santa Fe Beach Club brings together comfortable rooms, warm front-desk service, and an easy coastal setting in Pantalan, Santa Fe. Settle in, slow down, and keep the best of Bantayan Island within reach.</p>',
    '<p class="experience-lead font-body text-slate-600 text-base md:text-lg leading-relaxed mb-8">Santa Fe Beach Club brings together comfortable rooms, warm front-desk service, and an easy coastal setting in Pantalan, Santa Fe. Settle in, slow down, and keep the best of Bantayan Island within reach.</p>'
);
content = content.replace(
    '<div class="experience-actions">',
    '<div class="experience-actions flex flex-wrap gap-4 items-center">'
);
content = content.replace(
    '<a href="location" class="experience-primary-link">View Location <span aria-hidden="true">&rarr;</span></a>',
    '<a href="location" class="btn-primary !inline-flex items-center gap-2">View Location <span aria-hidden="true">&rarr;</span></a>'
);
content = content.replace(
    '<a href="contact" class="experience-secondary-link">Contact Reception</a>',
    '<a href="contact" class="btn-secondary !inline-flex items-center">Contact Reception</a>'
);
content = content.replace(
    '<div class="experience-image-wrap">',
    '<div class="experience-image-wrap relative rounded-luxury overflow-hidden shadow-card border border-warm-gray">'
);
content = content.replace(
    '<img class="experience-image" src="assets/hero-slide-4-hd.png" alt="Coastal scenery near Santa Fe Beach Club" loading="lazy">',
    '<img class="experience-image w-full h-[420px] object-cover" src="assets/hero-slide-4-hd.png" alt="Coastal scenery near Santa Fe Beach Club" loading="lazy">'
);
content = content.replace(
    '<div class="experience-badge"><span class="experience-badge-value">Santa Fe</span><span class="experience-badge-label">Bantayan Island</span></div>',
    '<div class="experience-badge absolute bottom-6 left-6 bg-white/95 backdrop-blur-md px-4 py-2.5 rounded-xl shadow-md border border-warm-gray flex flex-col"><span class="experience-badge-value font-heading font-bold text-resort-dark text-sm">Santa Fe</span><span class="experience-badge-label text-[11px] text-bronze uppercase tracking-wider font-semibold">Bantayan Island</span></div>'
);

// Testimonials / Reviews Section
content = content.replace(
    '<section class="testimonials-section" id="guest-reviews">',
    '<section class="testimonials-section py-20 px-[5%] max-w-[1400px] mx-auto" id="guest-reviews">'
);
content = content.replace(
    '<div class="testimonials-heading-row">',
    '<div class="testimonials-heading-row flex flex-col md:flex-row md:items-end justify-between gap-6 mb-12">'
);
content = content.replace(
    '<p class="section-kicker testimonials-kicker">Guest Reviews</p>',
    '<p class="section-kicker testimonials-kicker text-bronze uppercase tracking-[2px] text-xs font-heading font-bold mb-2">Guest Reviews</p>'
);
content = content.replace(
    '<h2 class="testimonials-heading">What Our Guests Say</h2>',
    '<h2 class="testimonials-heading font-serif text-3xl md:text-4xl text-resort-dark">What Our Guests Say</h2>'
);
content = content.replace(
    '<button type="button" class="btn btn-primary btn-review" onclick="openReviewModal()">',
    '<button type="button" class="btn-primary !inline-flex items-center gap-2 cursor-pointer" onclick="openReviewModal()">'
);
content = content.replace(
    '<div class="testimonials-grid">',
    '<div class="testimonials-grid grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">'
);
content = content.replaceAll(
    '<div class="testimonial-card">',
    '<div class="testimonial-card bg-white rounded-luxury p-6 shadow-card border border-warm-gray/60 flex flex-col justify-between hover:shadow-hover transition-shadow duration-300">'
);
content = content.replaceAll(
    'class="testimonial-stars"',
    'class="testimonial-stars text-amber-500 tracking-wider text-base mb-3"'
);
content = content.replaceAll(
    'class="testimonial-text"',
    'class="testimonial-text font-body text-slate-700 italic text-sm leading-relaxed mb-6 flex-1"'
);
content = content.replaceAll(
    '<div class="testimonial-author">',
    '<div class="testimonial-author flex items-center gap-3 pt-4 border-t border-warm-gray/40">'
);
content = content.replaceAll(
    'class="testimonial-avatar"',
    'class="testimonial-avatar w-10 h-10 rounded-full bg-bronze/10 text-bronze font-heading font-bold flex items-center justify-center text-sm border border-bronze/20"'
);

fs.writeFileSync(p, content, 'utf8');
console.log('Successfully completed index.php modernization');
