// Exercise the existing composer script with a minimal DOM and no network.
const assert = require('node:assert/strict');
function field(value = '') {
    return { value, addEventListener(name, callback) { this[name] = callback; } };
}
const to = field('KC6QIU');
const route = field('W7FAA');
const pickup = field();
const submit = { textContent: 'Packet', dataset: { js8Label: 'Store for JS8 Pickup' } };
const form = {
    elements: { namedItem: name => ({ to_callsign: to, at_route: route, js8_pickup: pickup })[name] },
    querySelector: () => submit,
};
const lookup = { closest: () => form, querySelector: () => field() };
global.document = { querySelectorAll: () => [lookup] };
global.window = field();
require('../assets/cm-fido-packet-white-pages.js');
to.value = 'KC6QIU@js8';
to.input();
assert.ok(pickup.checked && route.disabled && lookup.hidden);
assert.equal(submit.textContent, 'Store for JS8 Pickup');
pickup.checked = false;
pickup.change();
assert.equal(to.value, 'KC6QIU');
assert.ok(!route.disabled && !lookup.hidden);
assert.equal(route.value, 'W7FAA');
assert.equal(submit.textContent, 'Packet');
pickup.checked = true;
pickup.change();
assert.equal(to.value, 'KC6QIU@JS8');
pickup.change();
assert.equal(to.value, 'KC6QIU@JS8');
to.value = 'XX9XXX';
to.input();
assert.ok(pickup.checked && route.disabled);
console.log('PASS: JS8 composer selectors and Packet route restoration');
