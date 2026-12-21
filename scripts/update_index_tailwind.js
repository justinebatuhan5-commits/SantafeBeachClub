const fs = require('fs');
const p = 'c:/xampp/htdocs/SantaBeachClub-BookingSystem/frontend/index.php';
let content = fs.readFileSync(p, 'utf8');

// Replace stays section
content = content.replace(
    '<section class="stays-section" id="stays">',
    '<section class="stays-section py-20 px-[5%] max-w-[1400px] mx-auto" id="stays">'
);
content = content.replace(
    '<div class="stays-header">',
    '<div class="stays-header text-center max-w-2xl mx-auto mb-14">'
);
content = content.replace(
    '<p class="section-kicker stays-kicker">Signature Stays</p>',
    '<p class="section-kicker stays-kicker text-bronze uppercase tracking-[2px] text-xs font-heading font-bold mb-2">Signature Stays</p>'
);
content = content.replace(
    '<h2 class="stays-heading">Choose Your Escape</h2>',
    '<h2 class="stays-heading font-serif text-3xl md:text-4xl text-resort-dark mb-4">Choose Your Escape</h2>'
);
content = content.replace(
    '<p class="stays-subtitle">From cozy standard rooms to private beach villas, every stay is crafted for comfort and unforgettable memories.</p>',
    '<p class="stays-subtitle font-body text-slate-600 text-base leading-relaxed">From cozy standard rooms to private beach villas, every stay is crafted for comfort and unforgettable memories.</p>'
);
content = content.replace(
    '<div class="stays-grid">',
    '<div class="stays-grid grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8">'
);
content = content.replaceAll(
    '<div class="stay-card">',
    '<div class="stay-card bg-white rounded-luxury shadow-card hover:shadow-hover transition-all duration-300 overflow-hidden flex flex-col border border-warm-gray/60 group">'
);
content = content.replaceAll(
    '<div class="stay-card-image-wrap">',
    '<div class="stay-card-image-wrap h-64 overflow-hidden relative">'
);
content = content.replaceAll(
    'class="stay-card-image"',
    'class="stay-card-image w-full h-full bg-cover bg-center transition-transform duration-500 group-hover:scale-105"'
);
content = content.replaceAll(
    '<div class="stay-card-body">',
    '<div class="stay-card-body p-6 flex flex-col flex-1">'
);
content = content.replaceAll(
    '<div class="stay-card-footer">',
    '<div class="stay-card-footer flex items-center justify-between pt-4 border-t border-warm-gray/60">'
);
content = content.replaceAll(
    'class="btn-stay-book"',
    'class="btn-primary !px-4 !py-2 !text-xs !rounded-lg inline-flex items-center"'
);

fs.writeFileSync(p, content, 'utf8');
console.log('Successfully updated index.php with Tailwind utilities');
