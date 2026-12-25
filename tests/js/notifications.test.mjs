// Phase 6E.3B Part D: the notification policy (resources/js/notifications.js), on a fake clock.
// Run: node tests/js/notifications.test.mjs   (no packages; exits 1 on the first failure)
// Browser behaviour (layout, themes, reduced motion, keyboard) is checked in a real browser: doc 29.

import assert from 'node:assert/strict';
import { createNotices, durationFor, DURATION, MAX_VISIBLE, NARROW_QUERY, visibleLimit, toastComponent } from '../../resources/js/notifications.js';

function fakeClock() {
    let now = 0;
    let seq = 0;
    const timers = new Map();
    return {
        now: () => now,
        setTimeout: (fn, ms) => { const id = ++seq; timers.set(id, { fn, at: now + ms }); return id; },
        clearTimeout: (id) => { timers.delete(id); },
        advance(ms) {
            const end = now + ms;
            for (;;) {
                const due = [...timers.entries()].filter(([, t]) => t.at <= end).sort((a, b) => a[1].at - b[1].at)[0];
                if (!due) break;
                timers.delete(due[0]);
                now = due[1].at;
                due[1].fn();
            }
            now = end;
        },
    };
}

const visible = (o) => o.n.filter((x) => x.visible).map((x) => x.title);
let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('ok  ' + name);
}
function setup(opts = {}) {
    const clock = fakeClock();
    const o = { n: [] };
    const s = createNotices(o, 'n', { clock, leaveMs: 0, ...opts });
    return { clock, o, s };
}

test('policy: success 4 s, information 6 s, warning 10 s, error until dismissed', () => {
    assert.deepEqual({ ...DURATION }, { success: 4000, info: 6000, warning: 10000, error: null });
    assert.equal(durationFor('unknown'), 6000, 'an unknown type is information');
    assert.equal(MAX_VISIBLE, 3);
});

test('each type closes at its own time; an error stays', () => {
    for (const [type, ms] of [['success', 4000], ['info', 6000], ['warning', 10000]]) {
        const { clock, o, s } = setup();
        s.add(type, 'T');
        clock.advance(ms - 1);
        assert.deepEqual(visible(o), ['T'], `${type} still shown at ${ms - 1} ms`);
        clock.advance(1);
        assert.deepEqual(visible(o), [], `${type} closed at ${ms} ms`);
    }
    const { clock, o, s } = setup();
    const id = s.add('error', 'E');
    clock.advance(24 * 3600 * 1000);
    assert.deepEqual(visible(o), ['E'], 'an error is still there a day later');
    s.dismiss(id);
    assert.deepEqual(visible(o), []);
});

test('hover and keyboard focus pause the time left; it resumes from where it stopped', () => {
    const { clock, o, s } = setup();
    const id = s.add('success', 'S');
    clock.advance(3000);
    s.hold(id, 'hover', true);
    clock.advance(60000);
    assert.deepEqual(visible(o), ['S'], 'held by the pointer');
    s.hold(id, 'focus', true);
    s.hold(id, 'hover', false);
    clock.advance(60000);
    assert.deepEqual(visible(o), ['S'], 'still held by keyboard focus');
    s.hold(id, 'focus', false);
    assert.equal(o.n[0].paused, false);
    clock.advance(999);
    assert.deepEqual(visible(o), ['S'], '1 s was left');
    clock.advance(1);
    assert.deepEqual(visible(o), []);
});

test('an identical notification is not shown twice; a repeat restarts the one on screen', () => {
    const { clock, o, s } = setup();
    const a = s.add('warning', 'Same', 'body');
    clock.advance(9000);
    const b = s.add('warning', 'Same', 'body');
    assert.equal(a, b);
    assert.equal(o.n.length, 1);
    assert.equal(o.n[0].restarts, 1, 'the progress bar restarts');
    clock.advance(9999);
    assert.deepEqual(visible(o), ['Same'], 'restarted: a full 10 s again');
    clock.advance(1);
    assert.deepEqual(visible(o), []);
    s.add('warning', 'Same', 'other body');
    s.add('info', 'Same', 'other body');
    assert.equal(o.n.filter((x) => x.visible).length, 2, 'a different text or type is a different notification');
    const e1 = s.add('error', 'Not saved');
    assert.equal(s.add('error', 'Not saved'), e1, 'a repeated error is not stacked');
});

test('at most three on screen; later ones wait in order and their time starts when shown', () => {
    const { clock, o, s } = setup();
    s.add('error', 'E1');
    s.add('error', 'E2');
    s.add('info', 'I1');
    s.add('success', 'S1');
    s.add('warning', 'W1');
    assert.deepEqual(visible(o), ['E1', 'E2', 'I1']);
    assert.deepEqual(o.nWaiting.map((x) => x.title), ['S1', 'W1']);
    clock.advance(5999);
    assert.deepEqual(o.nWaiting.map((x) => x.title), ['S1', 'W1'], 'waiting ones do not time out unseen');
    clock.advance(1);   // I1 closes, S1 comes in with its full 4 s
    assert.deepEqual(visible(o), ['E1', 'E2', 'S1']);
    clock.advance(3999);
    assert.deepEqual(visible(o), ['E1', 'E2', 'S1']);
    clock.advance(1);
    assert.deepEqual(visible(o), ['E1', 'E2', 'W1']);
    assert.deepEqual(o.nWaiting, []);
});

test('narrow screens show one at a time; widening the screen brings the waiting ones in', () => {
    assert.equal(NARROW_QUERY, '(max-width: 1023px)');
    assert.equal(visibleLimit(), MAX_VISIBLE, 'no window (wide by default)');
    let narrow = true;
    const { clock, o, s } = setup({ max: () => (narrow ? 1 : MAX_VISIBLE) });
    s.add('error', 'A');
    s.add('error', 'B');
    s.add('error', 'C');
    assert.deepEqual(visible(o), ['A']);
    assert.deepEqual(o.nWaiting.map((x) => x.title), ['B', 'C']);
    narrow = false;
    s.refresh();
    assert.deepEqual(visible(o), ['A', 'B', 'C']);
    clock.advance(60000);
    assert.deepEqual(visible(o), ['A', 'B', 'C'], 'errors still stay');
});

test('closing all closes the ones on screen and drops the waiting ones', () => {
    const { o, s } = setup();
    ['A', 'B', 'C', 'D'].forEach((t) => s.add('error', t));
    s.dismissAll();
    assert.deepEqual(visible(o), []);
    assert.deepEqual(o.nWaiting, []);
});

test('dismissing never retries or re-adds anything', () => {
    const { clock, o, s } = setup();
    const id = s.add('error', 'Not saved: connection lost. Tap again to retry.');
    s.dismiss(id);
    s.dismiss(id);
    clock.advance(60000);
    assert.deepEqual(o.n, []);
});

test('the leave transition removes the toast after it, and at once when motion is reduced', () => {
    const { clock, o, s } = setup({ leaveMs: 250 });
    const id = s.add('error', 'E');
    s.dismiss(id);
    assert.equal(o.n.length, 1, 'kept for the leave transition');
    assert.equal(o.n[0].visible, false);
    clock.advance(250);
    assert.equal(o.n.length, 0);
});

test('global toasts: a long message gets a title naming the type; errors are alerts, the rest status', () => {
    const clock = fakeClock();
    const c = toastComponent({ clock, leaveMs: 0 });
    c.init();
    c.show('error', 'x'.repeat(80));
    c.show('success', 'Saved.');
    assert.deepEqual(c.toasts.map((t) => [t.title, t.body && t.body.length]), [['Error', 80], ['Saved.', null]]);
    assert.equal(c.role(c.toasts[0]), 'alert');
    assert.equal(c.role(c.toasts[1]), 'status');
    c.show('bogus', 'Hello');
    assert.equal(c.toasts[2].type, 'info');
    assert.equal(c.toasts[2].ms, 6000);
});

console.log(`\n${passed} passed`);
