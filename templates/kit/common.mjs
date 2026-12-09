// Shared by shot.mjs and walk.mjs. The job comes from `muster shot` or `muster walk` in MUSTER_KIT_JOB.
import { createRequire } from 'node:module';
import fs from 'node:fs';
import path from 'node:path';

export const job = JSON.parse(process.env.MUSTER_KIT_JOB || '{}');
export const say = (row) => process.stdout.write(JSON.stringify(row) + '\n');

/** A headless browser this script starts and closes itself: a test tool's own, else the installed Chrome. */
export async function openBrowser() {
  const require = createRequire(path.join(job.kit, 'kit.js'));
  const { chromium } = require('playwright-core');
  const tries = [{ headless: true }, { headless: true, channel: 'chrome' }, { headless: true, channel: 'chromium' }];
  let last;
  for (const options of tries) {
    try {
      return await chromium.launch(options);
    } catch (error) {
      last = error;
    }
  }
  throw new Error('no headless browser could be started. Get one with: npx playwright install chromium\n' + String(last && last.message).split('\n')[0]);
}

/** Refuse anything that is not this machine, whatever the caller checked. */
export function mustBeLocal(address) {
  const host = new URL(address).hostname.toLowerCase();
  if (!['127.0.0.1', 'localhost', '[::1]', '::1'].includes(host) && !host.endsWith('.localhost')) {
    throw new Error(address + ' is not on this machine');
  }
}

/** Sign in to WordPress as the role's test user. The password is read here and never printed. */
export async function signIn(context) {
  const access = JSON.parse(fs.readFileSync(job.access, 'utf8'));
  const user = access.users && access.users[job.role];
  if (!user) {
    throw new Error('no test user for the role ' + job.role + ' in the access file');
  }
  const page = await context.newPage();
  await page.goto(job.address + '/wp-login.php', { waitUntil: 'load' });
  await page.fill('#user_login', user.user);
  await page.fill('#user_pass', user.password);
  if (job.wait > 0) {
    // A product may refuse a form sent sooner than a person could: wait as a person would.
    await page.waitForTimeout(job.wait * 1000);
  }
  await Promise.all([page.waitForLoadState('load'), page.click('#wp-submit')]);
  const cookies = await context.cookies();
  if (!cookies.some((c) => c.name.startsWith('wordpress_logged_in'))) {
    const why = await page.locator('#login_error, .notice-error, .message').first().innerText().catch(() => '');
    await page.close();
    throw new Error('the site refused the sign-in' + (why ? ': ' + why.trim().split('\n')[0] : '') + '. That is the product working; never switch a protection off to make a test pass. Try --wait <seconds>.');
  }
  await page.close();
}

/** Listen on a page for what a tester would want to know about. */
export function watch(page) {
  const seen = { console_errors: [], page_errors: [], failed_requests: [] };
  page.on('console', (m) => m.type() === 'error' && seen.console_errors.push(m.text().slice(0, 300)));
  page.on('pageerror', (e) => seen.page_errors.push(String(e.message).slice(0, 300)));
  page.on('response', (r) => r.status() >= 400 && seen.failed_requests.push(r.status() + ' ' + r.url().slice(0, 200)));
  return seen;
}

export async function settle(page) {
  await page.waitForLoadState('networkidle', { timeout: 5000 }).catch(() => {});
}

/** What state the site was in when the page was asked for: a redirect is said, not hidden. */
export function stateOf(asked, page) {
  const now = page.url();
  return now.split('#')[0] === asked.split('#')[0] ? undefined : 'the site sent the browser on to ' + now.replace(job.address, '');
}
