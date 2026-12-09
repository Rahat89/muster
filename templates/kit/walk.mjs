// muster walk: every screen under one admin menu, and every tab on each, headless. It submits nothing.
// One JSON line per state: file, title, console errors, uncaught script errors, failed requests, error notices.
// A clean walk shows that the screens load, and nothing more.
import path from 'node:path';
import { job, say, openBrowser, mustBeLocal, signIn, watch, settle } from './common.mjs';

const TABS = '[role="tab"], .nav-tab-wrapper a.nav-tab, button.nav-tab, .components-tab-panel__tabs-item';
const NOTICES = '.notice-error, .components-notice.is-error, div.error:not(.hidden)';

mustBeLocal(job.address);
const browser = await openBrowser();
let failed = false;
let count = 0;
try {
  const context = await browser.newContext({ viewport: { width: job.widths[0], height: 900 } });
  if (job.sign_in) {
    await signIn(context);
  }
  const page = await context.newPage();
  let seen = watch(page);
  const record = async (label, status) => {
    count += 1;
    const file = `shots/walk-${String(count).padStart(3, '0')}.png`;
    await page.screenshot({ path: path.join(job.run, file), fullPage: true }).catch(() => {});
    const notices = await page.locator(NOTICES).allInnerTexts().catch(() => []);
    const row = { name: label, file, width: job.widths[0], role: job.role, status, title: await page.title(), url: page.url(),
      console_errors: [...seen.console_errors], page_errors: [...seen.page_errors], failed_requests: [...seen.failed_requests],
      notices: notices.map((t) => t.trim().slice(0, 200)).filter(Boolean) };
    failed = failed || status >= 400 || row.page_errors.length > 0;
    say(row);
    seen.console_errors.length = seen.page_errors.length = seen.failed_requests.length = 0;
  };

  const first = await page.goto(job.menu, { waitUntil: 'load', timeout: 60000 });
  await settle(page);
  // Every link of the menu this page belongs to; the page itself when the menu has no submenu.
  const links = await page.locator('#adminmenu li.wp-has-current-submenu ul.wp-submenu a, #adminmenu li.current > a').evaluateAll((as) => [...new Set(as.map((a) => a.href))]);
  const screens = links.length ? links : [job.menu];
  for (const link of screens) {
    if (count >= job.max) {
      break;
    }
    const response = link === page.url() && count === 0 ? first : await page.goto(link, { waitUntil: 'load', timeout: 60000 }).catch(() => null);
    await settle(page);
    await record('screen', response ? response.status() : 0);
    // A click can redraw the list with fewer tabs: count again before each one.
    for (let i = 0; count < job.max; i += 1) {
      const tabs = page.locator(TABS);
      if (i >= (await tabs.count())) {
        break;
      }
      const tab = tabs.nth(i);
      if (!(await tab.isVisible().catch(() => false)) || (await tab.getAttribute('type')) === 'submit') {
        continue;
      }
      const label = ((await tab.innerText().catch(() => '')) || 'tab').trim().slice(0, 60);
      await tab.click({ timeout: 5000 }).catch(() => {});
      await settle(page);
      if (i > 0 || (await tab.getAttribute('aria-selected').catch(() => null)) !== 'true') {
        await record('tab: ' + label, 200);
      }
      if (page.url().split('#')[0].split('&tab=')[0] !== link.split('#')[0].split('&tab=')[0] && !page.url().startsWith(job.address)) {
        break;
      }
    }
  }
  await context.close();
} catch (error) {
  failed = true;
  say({ error: String(error.message) });
} finally {
  await browser.close();
}
process.exit(failed ? 1 : 0);
