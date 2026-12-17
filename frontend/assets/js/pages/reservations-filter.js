(function () {
    const searchInput = document.getElementById('reservationSearch');
    const statusSelect = document.querySelector('[data-auto-submit-status]');

    function normalizeFilter(raw) {
        const val = (raw || '').trim().toLowerCase();
        const refMatch = val.match(/^ref-0*(\d+)$/);
        return refMatch ? '#' + refMatch[1] : val;
    }

    function filterTable() {
        const filter = normalizeFilter(searchInput ? searchInput.value : '');
        const rows = document.querySelectorAll('#resTable tbody tr');

        rows.forEach((row) => {
            const text = row.innerText.toLowerCase();
            row.style.display = !filter || text.includes(filter) ? '' : 'none';
        });
    }

    window.filterTable = filterTable;

    if (searchInput) {
        searchInput.addEventListener('input', filterTable);
        searchInput.addEventListener('keyup', filterTable);

        const initialQuery = new URLSearchParams(window.location.search).get('search');
        if (initialQuery) {
            searchInput.value = initialQuery;
            filterTable();
        }
    }

    if (statusSelect && statusSelect.form) {
        statusSelect.addEventListener('change', () => {
            statusSelect.form.submit();
        });
    }
})();
