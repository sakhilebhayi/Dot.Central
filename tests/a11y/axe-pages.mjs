// EA-5 (A-01): an automated accessibility check of Dot.Central's real pages, signed in as the seeded pilot administrator, in both
// colour schemes and at phone and desktop width. Run by the `accessibility` job in .github/workflows/ci.yml against `php artisan
// serve` (APP_ENV=local, DOTSSO_ENABLED=false so the local password form exists) on a scratch SQLite database with the pilot seeder.
// Fails on any serious or critical WCAG 2.2 A/AA violation, a page that scrolls sideways, a page without exactly one h1 and a
// title shared with another page. An automated scan is not proof of full accessibility; it stops regressions.
//   BASE=http://127.0.0.1:8000 node tests/a11y/axe-pages.mjs
import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';

const base = process.env.BASE ?? 'http://127.0.0.1:8000';
const email = process.env.EMAIL ?? 'pilot-admin@example.com';
const password = process.env.PASSWORD ?? 'password';
const variants = [
    { name: 'desktop-night', viewport: { width: 1280, height: 900 }, colorScheme: 'dark', theme: 'dark' },
    { name: 'desktop-day', viewport: { width: 1280, height: 900 }, colorScheme: 'light', theme: 'light' },
    { name: 'phone-night', viewport: { width: 390, height: 844 }, colorScheme: 'dark', theme: 'dark' },
    { name: 'phone-day', viewport: { width: 390, height: 844 }, colorScheme: 'light', theme: 'light' },
];

const browser = await chromium.launch();
let failures = 0;
const titles = new Map();

async function check(page, variant, path) {
    const response = await page.goto(`${base}${path}`, { waitUntil: 'networkidle' });
    if (!response || response.status() >= 400) {
        console.log(`FAIL ${variant.name} ${path}: HTTP ${response?.status()}`);
        failures++;
        return;
    }
    await page.waitForTimeout(2000); // entrance animations: a scan mid-fade reads half-transparent text
    const facts = await page.evaluate(() => ({
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        h1: document.querySelectorAll('h1').length,
        title: document.title,
    }));
    if (facts.overflow > 1) {
        console.log(`FAIL ${variant.name} ${path}: page scrolls sideways by ${facts.overflow}px`);
        failures++;
    }
    if (facts.h1 !== 1) {
        console.log(`FAIL ${variant.name} ${path}: needs exactly one h1 (found ${facts.h1}; title "${facts.title}")`);
        failures++;
    }
    const key = path.replace(/\d+/g, 'N');
    if (titles.has(facts.title) && titles.get(facts.title) !== key) {
        console.log(`FAIL ${variant.name} ${path}: title "${facts.title}" is shared with ${titles.get(facts.title)}`);
        failures++;
    }
    titles.set(facts.title, key);
    const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    const blocking = result.violations.filter((v) => ['serious', 'critical'].includes(v.impact));
    if (blocking.length > 0) {
        failures += blocking.length;
        for (const v of blocking) {
            console.log(`FAIL ${variant.name} ${path}: ${v.id} (${v.impact}) x${v.nodes.length}: ${v.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(' | ')}`);
        }
    } else {
        console.log(`ok   ${variant.name} ${path}`);
    }
}

for (const variant of variants) {
    const context = await browser.newContext({ viewport: variant.viewport, colorScheme: variant.colorScheme });
    const page = await context.newPage();
    await page.addInitScript((theme) => { try { localStorage.setItem('dot-central-theme', theme); } catch {} }, variant.theme);

    // The public pages first (no h1 or main landmark was found on these once).
    for (const path of ['/privacy-policy', '/terms-of-service', '/cookies']) {
        await check(page, variant, path);
    }

    await page.goto(`${base}/login`);
    await page.fill('input[name=email]', email);
    await page.fill('input[name=password]', password);
    await Promise.all([page.waitForURL((url) => !url.pathname.startsWith('/login')), page.click('button[type=submit]')]);

    // The pilot administrator belongs to the "Pilot Control Room" (the seeder's second room); a shift is started by the page that
    // needs one, so only pages that exist without a shift are scanned here.
    const room = 2;
    const paths = ['/dashboard', '/control-rooms', `/control-rooms/${room}`, `/control-rooms/${room}/fleet`, `/control-rooms/${room}/equipment`,
        `/control-rooms/${room}/shifts`, `/control-rooms/${room}/connection`, '/alerts', '/exceptions', '/approvals', '/notifications', '/reports',
        '/quality', '/health', '/audit', '/agents', '/search?q=loader', '/user/profile'];
    for (const path of paths) {
        await check(page, variant, path);
    }
    await context.close();
}

await browser.close();
console.log(failures === 0 ? 'axe: no serious or critical violations' : `axe: ${failures} failure(s)`);
process.exit(failures === 0 ? 0 : 1);
