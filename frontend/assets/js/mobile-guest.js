// Progressive enhancement: the original forms and room selectors own booking state.
(() => {
    const phone = matchMedia('screen and (max-width: 767px)');
    const template = document.getElementById('guest-mobile-template');

    function mount() {
        const events = new AbortController();
        const listen = (node, event, fn) => node.addEventListener(event, fn, {signal: events.signal});
        const additions = [];
        function add(parent, node, before = null) {
            parent.insertBefore(node, before);
            additions.push(node);
            return node;
        }
        function button(label, className) {
            const node = document.createElement('button');
            node.type = 'button';
            node.className = className;
            node.textContent = label;
            return node;
        }

        const fragment = template.content.cloneNode(true);
        const dock = fragment.querySelector('.stay-dock');
        add(document.body, dock);
        document.body.classList.add('guest-phone');

        const menu = add(document.body, fragment.querySelector('#stay-menu'));
        const more = dock.querySelector('[data-more]');
        // Selecting a room replaces the dock with the booking bar.
        const bookingBar = document.getElementById('mobile-book-bar');
        const triggers = [more];
        if (bookingBar) triggers.push(add(bookingBar, more.cloneNode(true)));
        for (const trigger of triggers) {
            listen(trigger, 'click', () => {
                menu.showModal();
                triggers.forEach(el => el.setAttribute('aria-expanded', 'true'));
            });
        }
        listen(menu, 'close', () => triggers.forEach(el => el.setAttribute('aria-expanded', 'false')));
        listen(menu, 'click', event => {
            if (event.target.closest('a')) menu.close();
            if (event.target !== menu) return;
            const rect = menu.getBoundingClientRect();
            if (event.clientY < rect.top || event.clientX < rect.left || event.clientX > rect.right) menu.close();
        });

        // Compact disclosures leave the native date inputs, validation and rates intact.
        function disclose(parent, panel, text, className) {
            const control = add(parent, button(text, className), panel);
            control.setAttribute('aria-expanded', 'false');
            control.onclick = () => control.setAttribute('aria-expanded', String(control.getAttribute('aria-expanded') !== 'true'));
        }
        const search = document.querySelector('.be-bar-form');
        if (search) {
            const date = field => field.valueAsDate?.toLocaleDateString('en-GB',
                {day: 'numeric', month: 'short', timeZone: 'UTC'}) || 'Select date';
            const {checkin, checkout, guests} = search.elements;
            disclose(search.parentNode, search,
                date(checkin) + ' – ' + date(checkout) + '   ·   ' + guests.value + (guests.value === '1' ? ' guest' : ' guests'),
                'stay-edit');
            const footer = document.querySelector('#room-modal .room-modal-footer');
            const choose = add(footer, button('Choose a room', 'stay-room-choice'));
            choose.hidden = true;
            function syncRoomChoice(event) {
                if (event.type === 'keydown' && event.key !== 'Enter' && event.key !== ' ') return;
                const trigger = event.target.closest('.rate-photo-clickable, .btn-view-room-info');
                if (!trigger) return;
                const select = trigger.closest('.rate-card').querySelector('.rate-room-select');
                choose.hidden = !select;
                choose.onclick = () => {
                    window.closeRoomModal();
                    select.scrollIntoView({block: 'center'});
                    select.focus({preventScroll: true});
                };
            }
            listen(document, 'click', syncRoomChoice);
            listen(document, 'keydown', syncRoomChoice);
        }

        return () => {
            if (menu.open) menu.close();
            events.abort();
            additions.forEach(node => node.remove());
            document.body.classList.remove('guest-phone');
        };
    }

    let unmount;
    function sync() {
        if (phone.matches) unmount = mount();
        else unmount?.();
    }
    phone.addEventListener('change', sync);
    sync();
})();
