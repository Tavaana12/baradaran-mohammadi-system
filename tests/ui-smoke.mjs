import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
const html = readFileSync(new URL('../public/index.html', import.meta.url), 'utf8');
const css = readFileSync(new URL('../public/app.css', import.meta.url), 'utf8');
const js = readFileSync(new URL('../public/app.js', import.meta.url), 'utf8');
assert.match(css, /\[hidden\]\s*\{[^}]*display\s*:\s*none\s*!important/i, 'hidden views must remain hidden');
for (const [page, label] of [['dashboard','داشبورد'],['sales','فروشات'],['products','ثبت اجناس'],['customers','ثبت مشتری']]) {
  assert.match(html, new RegExp('data-page="' + page + '"[^>]*>[\\s\\S]*?' + label), 'primary shortcut: ' + label);
}
assert.match(html, /id="menuToggle"/, 'secondary menu toggle exists');
assert.match(html, /id="secondaryMenu"/, 'secondary menu container exists');
assert.match(js, /menuToggle/, 'menu toggle is wired');
assert.match(js, /secondaryMenu/, 'menu closes after navigation');
console.log('UI smoke checks passed.');
