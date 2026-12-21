document.addEventListener('DOMContentLoaded', () => {
    const root = document.documentElement;
    const sidebar = document.getElementById('appSidebar');
    const header = document.querySelector('header.page-header');
    const choice = document.getElementById('workspaceDesign');
    if (!sidebar || !header) return;
    const key = 'sfbc.workspace.design';
    const bar = document.createElement('nav');
    bar.className = 'sf-bar';
    bar.setAttribute('aria-label', 'Workspace');
    const isAdminPortal = (header.getAttribute('data-role') || '').toLowerCase() === 'admin';
    const homeHref = isAdminPortal ? 'admin_dashboard' : 'dashboard';
    bar.innerHTML = `
        <a class="sf-brand" href="${homeHref}" title="Santa Fe Beach Club — Go to Dashboard">
            <span class="sf-brand-mark"><img src="assets/logo.jpg" alt="Santa Fe Beach Club"></span>
            <span class="sf-brand-copy">
                <span class="sf-brand-name">Santa Fe</span>
                <span class="sf-brand-sub">Beach Club</span>
            </span>
        </a>
        <div class="sf-links"></div>
        <details class="sf-more">
            <summary aria-label="More pages">More</summary>
            <div class="sf-directory"></div>
        </details>`;
    const links = bar.querySelector('.sf-links');
    const more = bar.querySelector('.sf-more');
    const directory = more.querySelector('.sf-directory');
    const search = sidebar.querySelector('.sidebar-search-input');
    const pages = sidebar.querySelector('.sidebar-scroll-body');
    more.addEventListener('toggle', () => {
        if (!more.open && search && search.value) {
            search.value = '';
            search.dispatchEvent(new Event('input'));
        }
    });
    directory.addEventListener('click', event => {
        if (event.target.closest('a')) more.open = false;
    });
    // Shortcuts follow the server-rendered role menu. More keeps the complete searchable tree.
    for (const section of sidebar.querySelectorAll('.sidebar-scroll-body section')) {
        const title = section.querySelector('p')?.textContent;
        if (!['Front Desk', 'Daily Priority', 'Finance'].includes(title)) continue;
        const group = document.createElement('details');
        const summary = document.createElement('summary');
        summary.textContent = title;
        const list = document.createElement('div');
        group.append(summary, list);
        for (const source of section.querySelectorAll('a')) {
            const link = document.createElement('a');
            link.textContent = (source.querySelector('.workspace-link-label') || source).textContent.trim();
            if (source.hasAttribute('onclick')) {
                link.href = '#';
                link.onclick = event => {
                    event.preventDefault();
                    group.open = false;
                    source.click();
                };
            } else link.href = source.href;
            if (source.matches('.active')) link.setAttribute('aria-current', 'page');
            if (source.title === 'Dashboard') links.append(link);
            else list.append(link);
        }
        links.append(group);
    }
    function closeMenus(event) {
        for (const group of bar.querySelectorAll('details[open]')) {
            if (event.key === 'Escape' || !group.contains(event.target)) {
                group.open = false;
                if (event.key === 'Escape') group.querySelector('summary').focus();
            }
        }
    }
    document.addEventListener('click', closeMenus, true);
    document.addEventListener('focusin', closeMenus);
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') closeMenus(event);
        if (event.key === '/' && root.dataset.design === 'modern' && search && !event.target.closest('input,textarea,select,[contenteditable]')) {
            event.preventDefault();
            more.open = true;
            search.focus();
            search.select();
        }
    }, true);

    // Move live controls, retaining their handlers, current input and original positions.
    const originals = new Map();
    function move(node, parent) {
        if (!node || !parent || originals.has(node)) return;
        const marker = document.createComment('classic');
        node.before(marker);
        originals.set(node, marker);
        parent.append(node);
    }
    const desk = document.getElementById('dashboardSearch');
    const searchField = desk || document.getElementById('adminGlobalSearch');
    const dashboard = desk || header.closest('.executive-dashboard');
    header.parentElement.classList.add(dashboard ? 'sf-dashboard' : 'sf-management');
    const availability = document.querySelector('.dashboard-grid .card:last-child');
    const totals = document.createElement('div');
    totals.className = 'sf-totals';
    function apply(mode) {
        const nextMode = mode === 'classic' ? 'classic' : 'modern';
        root.dataset.design = nextMode;
        if (choice && choice.value !== nextMode) {
            choice.value = nextMode;
        }
        if (nextMode === 'modern') {
            header.before(bar);
            move(sidebar.querySelector('.sidebar-search-wrap'), directory);
            move(pages, directory);
            move(searchField?.parentElement, bar);
            move(header.querySelector('#headerResortClock'), bar);
            move(sidebar.querySelector('.dark-mode-btn'), bar);
            move(header.querySelector('#headerVoiceBtn'), bar);
            move(header.querySelector('.header-notif-menu'), bar);
            move(header.querySelector('.header-user-menu'), bar);
            move(document.getElementById('pwa-install-prompt'), document.querySelector('.executive-dashboard.sf-dashboard .admin-body'));
            if (desk && availability) {
                availability.querySelector('.card-header').after(totals);
                document.querySelectorAll('.metrics-row .metric-card:nth-child(n+5)').forEach(card => move(card, totals));
            }
        } else {
            more.open = false;
            originals.forEach((marker, node) => marker.replaceWith(node));
            originals.clear();
            totals.remove();
            bar.remove();
        }
        document.dispatchEvent(new Event('sbc:design'));
    }

    const currentDesign = root.dataset.design === 'classic' ? 'classic' : 'modern';
    window.sfbcSetWorkspaceDesign = function (value) {
        const nextMode = value === 'classic' ? 'classic' : 'modern';
        try { localStorage.setItem(key, nextMode); } catch { /* Keep the current page usable. */ }
        apply(nextMode);
        return nextMode;
    };

    if (choice) {
        choice.value = currentDesign;
        choice.addEventListener('change', () => {
            window.sfbcSetWorkspaceDesign(choice.value);
            choice.focus();
        });
    }
    apply(currentDesign);
});
