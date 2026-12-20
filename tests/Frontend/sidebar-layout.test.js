import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const css = readFileSync(new URL('../../public/assets/css/mybsphp.css', import.meta.url), 'utf8');

test('collapsed sidebar removes the auto-margin arrow from flex layout', () => {
    assert.match(css, /\.dashboard-page\.is-sidebar-collapsed \.admin-sidebar \.nav-group summary i,\s*\.dashboard-page\.is-sidebar-collapsed \.admin-sidebar \.nav-children\s*\{\s*display: none;/);
});

test('mobile drawer restores text and arrows after desktop collapse', () => {
    assert.match(css, /\.dashboard-page\.is-sidebar-collapsed \.admin-sidebar \.nav-group summary i\s*\{\s*display: inline;\s*max-width: none;\s*visibility: visible;\s*opacity: 1;\s*transform: none;/);
});

test('long navigation scrolls inside the sidebar even after a desktop collapse', () => {
    assert.match(css, /^\.admin-sidebar\s*\{[^}]*overflow-y:\s*auto;[^}]*overscroll-behavior-y:\s*contain;/m);
    assert.match(css, /\.admin-sidebar nav\s*\{[^}]*flex:\s*none;/);
    assert.doesNotMatch(css, /\.is-sidebar-collapsed \.admin-sidebar\s*\{[^}]*overflow(?:-y)?:\s*visible/);
});

test('open mobile drawer keeps the page behind it still', () => {
    assert.match(css, /\.dashboard-page:has\(\.admin-sidebar\.is-open\)\s*\{[^}]*overflow:\s*hidden;/);
    assert.match(css, /\.sidebar-overlay\.is-open\s*\{[^}]*touch-action:\s*none;/);
});
