// muster shot: open pages of a run's test site, headless, and save a screenshot of each.
// One JSON line per screenshot: name, file, width, role, status, title, console errors.
import path from 'node:path';
import { job, say, openBrowser, mustBeLocal, signIn, watch, settle, stateOf } from './common.mjs';

mustBeLocal(job.address);
const browser = await openBrowser();
let failed = false;
try {
  for (const width of job.widths) {
    const context = await browser.newContext({ viewport: { width, height: 900 } });
    if (job.sign_in) {
      await signIn(context);
    }
    for (const target of job.pages) {
      const page = await context.newPage();
      const seen = watch(page);
      const file = `shots/${target.name}-${width}.png`;
      try {
        const response = await page.goto(target.url, { waitUntil: 'load', timeout: 60000 });
        await settle(page);
        await page.screenshot({ path: path.join(job.run, file), fullPage: true });
        const status = response ? response.status() : 0;
        failed = failed || status >= 400;
        say({ name: target.name, file, width, role: job.role, status, title: await page.title(), url: target.url, state: stateOf(target.url, page), ...seen });
      } catch (error) {
        failed = true;
        say({ name: target.name, width, role: job.role, url: target.url, error: String(error.message).split('\n')[0], ...seen });
      }
      await page.close();
    }
    await context.close();
  }
} catch (error) {
  failed = true;
  say({ error: String(error.message) });
} finally {
  await browser.close();
}
process.exit(failed ? 1 : 0);
