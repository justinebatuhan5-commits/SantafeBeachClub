const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function element() {
    const classes = new Set();
    return {
        style: {}, dataset: {}, children: [],
        classList: { add: name => classes.add(name), remove: name => classes.delete(name), contains: name => classes.has(name) },
        appendChild(child) { this.children.push(child); },
        set innerHTML(value) { this.html = value; this.children = []; },
        get innerHTML() { return this.html ?? this.textContent; }
    };
}
const types = ['standard_room', 'beach_villa'];
const selects = types.map(type => ({
    value: '', selectedIndex: 0, options: [{dataset: {}}],
    dataset: { type, label: type, price: '1000', extraPrice: '700', baseBookUrl: 'book?room_type=' + type }
}));
const nodes = {};
for (const id of ['bs-clear-link', 'bs-placeholder', 'bs-selected-rooms', 'bs-total', 'btn-book-now',
    'mobile-book-bar','mobile-bar-count','mobile-bar-total', ...types.flatMap(t => ['extra-panel-'+t,'extra-rows-'+t])]) {
    nodes[id] = element();
}
const document = {
    body: element(), documentElement: element(), createElement: element,
    getElementById: id => nodes[id], querySelector: () => null,
    querySelectorAll: selector => selector === '.rate-room-select' ? selects : [],
    addEventListener() {}
};
const window = { location: {}, SFBC_ROOMS_CONFIG: {
    extraPersonLimits: Object.fromEntries(types.map(t => [t, {adults: 2, children: 2}]))
}};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../frontend/assets/js/pages/rooms.js'), 'utf8'), { document, window });

function select(index, number) {
    const sel = selects[index];
    sel.value = String(number);
    sel.options[0].dataset.roomNumber = String(number);
    window.roomSelectChanged(sel);
    assert.equal(nodes['mobile-bar-count'].textContent, '1 room selected');
    assert.equal(nodes['bs-selected-rooms'].children.length, 1);
    assert.match(nodes['bs-selected-rooms'].children[0].innerHTML, new RegExp('Room ' + number));
}
function extras(type, adults, children) {
    if (!nodes['extra-panel-'+type].classList.contains('rate-extra-panel--open')) {
        window.toggleExtraPersons({...element(), getAttribute: () => type, closest: () => null});
    }
    const controls = nodes['extra-rows-'+type].children[0].children;
    controls[1].children[0].onchange.call({ value: adults });
    controls[2].children[0].onchange.call({ value: children });
}
function checkout(type, room, adults, children) {
    window.proceedToBook();
    assert.deepEqual(Object.fromEntries(new URL(window.location.href, 'http://localhost').searchParams),
        {room_type: type, room_id: String(room), extra_adults: String(adults), extra_children: String(children)});
}
select(0,101);
extras(types[0],2,1);
checkout(types[0],101,2,1);
select(1,202);
assert.equal(selects[0].value, '');
checkout(types[1],202,0,0);
extras(types[1],1,2);
checkout(types[1],202,1,2);
select(1,203);
checkout(types[1],203,0,0);
select(0,101);
checkout(types[0],101,0,0);
console.log('PASS one room, exact checkout extras, and replacement within and across room types');
