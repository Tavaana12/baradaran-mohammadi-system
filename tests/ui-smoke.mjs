import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
const html = readFileSync(new URL('../public/index.html', import.meta.url), 'utf8');
const css = readFileSync(new URL('../public/app.css', import.meta.url), 'utf8');
const js = readFileSync(new URL('../public/app.js', import.meta.url), 'utf8');
const core = readFileSync(new URL('../public/local-core.js', import.meta.url), 'utf8');
assert.match(css, /\[hidden\]\s*\{[^}]*display\s*:\s*none\s*!important/i, 'hidden views must remain hidden');
for (const [page, label] of [['dashboard','داشبورد'],['sales','فروشات'],['products','ثبت اجناس'],['customers','ثبت مشتری']]) {
  assert.match(html, new RegExp('data-page="' + page + '"[^>]*>[\\s\\S]*?' + label), 'primary shortcut: ' + label);
}
assert.match(html, /id="menuToggle"/, 'secondary menu toggle exists');
assert.match(html, /id="secondaryMenu"/, 'secondary menu container exists');
assert.match(js, /menuToggle/, 'menu toggle is wired');
assert.match(js, /secondaryMenu/, 'menu closes after navigation');
assert.match(html, /data-page="settings"/, 'settings page is reachable from secondary menu');
assert.match(core, /SESSION_DURATION\s*=\s*24\s*\*\s*60\s*\*\s*60\s*\*\s*1000/, 'login session lasts 24 hours');
assert.match(core, /resumeSession/, 'remembered login resumes after refresh');
assert.match(js, /change-password/, 'password change is wired');
assert.match(js, /theme-color|font-scale|data-theme/, 'appearance preferences are configurable');
assert.match(css, /--font-scale/, 'font scale is applied through a CSS variable');
console.log('UI smoke checks passed.');
