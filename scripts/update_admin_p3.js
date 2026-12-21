const fs = require('fs');
const p = 'c:/xampp/htdocs/SantaBeachClub-BookingSystem/frontend/admin_dashboard.php';
let content = fs.readFileSync(p, 'utf8');

// Ensure tailwind link is added to admin_dashboard.php head
if (!content.includes('tailwind.css')) {
    content = content.replace(
        '<link rel="stylesheet" href="assets/css/admin.css',
        '<link rel="stylesheet" href="assets/css/tailwind.css?v=' + Date.now() + '">\n    <link rel="stylesheet" href="assets/css/admin.css'
    );
}

fs.writeFileSync(p, content, 'utf8');
console.log('Successfully added Tailwind CSS to admin_dashboard.php');
