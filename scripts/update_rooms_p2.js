const fs = require('fs');
const p = 'c:/xampp/htdocs/SantaBeachClub-BookingSystem/frontend/rooms.php';
let content = fs.readFileSync(p, 'utf8');

// Calendar wrapper enhancements
content = content.replace(
    '<div class="rooms-cal-wrapper">',
    '<div class="rooms-cal-wrapper max-w-[1400px] mx-auto px-4 my-6">'
);
content = content.replace(
    '<div class="rooms-cal-card">',
    '<div class="rooms-cal-card bg-white rounded-luxury shadow-card border border-warm-gray/70 p-5 md:p-6">'
);
content = content.replace(
    '<div class="rooms-cal-header">',
    '<div class="rooms-cal-header flex flex-col md:flex-row md:items-center justify-between gap-4 pb-4 border-b border-warm-gray/40">'
);
content = content.replace(
    'class="rooms-cal-toggle"',
    'class="rooms-cal-toggle btn-secondary !px-4 !py-2 !text-xs !inline-flex items-center gap-2 cursor-pointer self-start md:self-auto"'
);

// Layout Container
content = content.replace(
    '<div class="rooms-layout" id="room-choice">',
    '<div class="rooms-layout max-w-[1400px] mx-auto px-4 py-8 grid grid-cols-1 lg:grid-cols-[1fr_360px] gap-8" id="room-choice">'
);

fs.writeFileSync(p, content, 'utf8');
console.log('Successfully applied Tailwind modernizations to rooms.php layout');
