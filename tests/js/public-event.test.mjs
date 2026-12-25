import test from 'node:test';
import assert from 'node:assert/strict';
import { countdown, keyOf, selection, selector, receipt } from '../../resources/js/public-event.mjs';

const scope = { event_source: 'kbm', event_id: '12', event_version: 'a'.repeat(64) };
const event = { ...scope, title: 'KBM', methods: ['qr'], open: 1000, cutoff: 3000, close: 6000 };
const other = { ...event, event_source: 'activity', event_id: 'c2d45e79-e6d2-4c5c-9f15-d57b113d3ad8', methods: ['face'] };

test('no implicit selection on overlap; manual-only does not intercept legacy', () => {
    const both = [event, other];
    assert.equal(selector(selection(both, 1000), 'qr'), null);
    assert.deepEqual(selector(selection(both, 6000, keyOf(event)), 'qr'), scope);
    assert.equal(selector(selection(both, 1000, keyOf({ ...event, event_version: 'b'.repeat(64) })), 'qr'), null);
    assert.deepEqual(selector(selection([{ ...event, methods: [] }], 1000), 'qr'), {});
    assert.deepEqual(selector(selection(both, 6001), 'qr'), {});
});

test('single active event scopes exactly three fields and enforces method', () => {
    assert.deepEqual(selector(selection([event], 1000), 'qr'), scope);
    assert.equal(selector(selection([event], 1000), 'face'), null);
    assert.deepEqual(selector(selection([other], 1000), 'face'), { ...scope, event_source: 'activity', event_id: other.event_id });
    assert.equal(selector(selection([{ ...event, event_version: null }], 1000), 'qr'), null);
});

test('countdown honors server cutoff seconds and inclusive close', () => {
    assert.match(countdown(event, 0), /Dibuka dalam 00:00:01/);
    assert.match(countdown(event, 3999), /Tepat waktu/);
    assert.match(countdown(event, 4000), /Terlambat/);
    assert.match(countdown(event, 6000), /Aktif/);
    assert.equal(countdown(event, 6001), 'Ditutup');
});

test('receipt cannot echo raw response or unmasked fields', () => {
    assert.equal(receipt({ message: 'Secret', student: { nama: 'Secret', nis: '123', status: 'hadir' } }), 'hadir');
    assert.equal(receipt({ pamong: { nama: 'A***', jam: '08:00', username: 'secret' } }), 'A*** · 08:00 WIB');
});
