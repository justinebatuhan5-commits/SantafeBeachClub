<!-- Staff access screens follow the same browser preferences as the workspace. -->
<script>
(() => {
    const root = document.documentElement;
    root.dataset.design = 'modern';
    try {
        if (localStorage.getItem('sfbc.workspace.design') === 'classic') root.dataset.design = 'classic';
        if (root.dataset.design === 'modern' && localStorage.getItem('sbc_dark_mode') === 'true') {
            root.dataset.theme = 'dark';
        }
    } catch { /* Use the light design if storage is unavailable. */ }
})();
</script>
<link rel="stylesheet" href="assets/css/pages/staff-access.css?v=<?= filemtime(__DIR__.'/../assets/css/pages/staff-access.css') ?>">
