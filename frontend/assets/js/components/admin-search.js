(() => {
    const input = document.getElementById('adminGlobalSearch');
    const results = document.getElementById('adminSearchResults');
    if (!input || !results) return;
    const wrapper = input.closest('.admin-search-wrapper');
    if (!wrapper) return;
    const apiBase = window.location.pathname.includes('/frontend/')
        ? '../backend/api/admin_search_api.php'
        : 'backend/api/admin_search_api.php';
    let timer, version = 0;

    function close() {
        version++;
        clearTimeout(timer);
        results.classList.remove('open');
        results.replaceChildren();
    }

    function resultLink(item) {
        const link = document.createElement('a');
        const safeUrl = typeof item.url === 'string' && /^[a-zA-Z0-9_\-.]+([?#][^\s]*)?$/.test(item.url)
            ? item.url
            : null;
        if (safeUrl) {
            link.href = safeUrl;
        } else if (item.type === 'booking') {
            const resPage = (window.SFBC_HEADER_CONFIG && window.SFBC_HEADER_CONFIG.adminReservations) || 'reservations';
            link.href = resPage + '?search=' + encodeURIComponent('#' + item.id);
        } else {
            link.href = 'accommodations#room-' + encodeURIComponent(String(item.id));
        }
        const label = document.createElement('strong');
        label.textContent = (item.type === 'booking' ? '#' : 'Room ') + item.id + ' · ' + item.name;
        const detail = document.createElement('span');
        detail.textContent = [item.sub, item.status].filter(Boolean).join(' · ');
        link.append(label, detail);
        return link;
    }

    function search() {
        close();
        const query = input.value.trim();
        if (!query) return;
        const current = version;
        timer = setTimeout(async () => {
            try {
                const response = await fetch(apiBase + '?q=' + encodeURIComponent(query));
                const items = await response.json();
                if (current !== version) return;
                if (!response.ok || !Array.isArray(items)) throw new Error('Search unavailable');
                if (items.length) {
                    results.replaceChildren(...items.map(resultLink));
                } else {
                    const empty = document.createElement('div');
                    empty.className = 'admin-search-status';
                    empty.textContent = 'No matching bookings or rooms.';
                    results.replaceChildren(empty);
                }
                results.classList.add('open');
            } catch {
                if (current === version) {
                    const err = document.createElement('div');
                    err.className = 'admin-search-status';
                    err.textContent = 'Search is unavailable. Please try again.';
                    results.replaceChildren(err);
                    results.classList.add('open');
                }
            }
        }, 200);
    }

    input.addEventListener('input', search);
    input.addEventListener('focus', () => {
        if (input.value.trim() && !results.childNodes.length) search();
    });
    input.addEventListener('click', () => {
        if (input.value.trim() && !results.childNodes.length) search();
    });
    wrapper.addEventListener('keydown', event => {
        const links = Array.from(results.querySelectorAll('a'));
        if (event.key === 'Escape') {
            input.focus();
            close();
            return;
        }
        if (event.key === 'Enter' && document.activeElement === input && links.length) {
            event.preventDefault();
            links[0].click();
            return;
        }
        if (event.key === 'ArrowDown' && links.length) {
            event.preventDefault();
            const idx = links.indexOf(document.activeElement);
            links[idx < 0 ? 0 : (idx + 1) % links.length].focus();
            return;
        }
        if (event.key === 'ArrowUp' && links.length) {
            event.preventDefault();
            const idx = links.indexOf(document.activeElement);
            if (idx <= 0) input.focus();
            else links[idx - 1].focus();
        }
    });
    function dismiss(event) {
        if (!wrapper.contains(event.target)) close();
    }
    document.addEventListener('click', dismiss, true);
    document.addEventListener('focusin', dismiss);
    document.addEventListener('sbc:design', close);
})();
