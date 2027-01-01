// @ts-check
// Browser end-to-end tests against `php -S` serving a fresh copy of tests/fixtures/site_sample.db.
// Mail goes to Mailpit (MAILPIT_API). Screenshots are saved to tests/e2e/artifacts/ for review.
const { test, expect } = require('@playwright/test');

const MAILPIT = process.env.MAILPIT_API || 'http://mailpit:8025';
const PW = 'correct horse battery';
const shot = (page, name) => page.screenshot({ path: `tests/e2e/artifacts/${name}.png`, fullPage: true });

async function mailTo(request, address) {
  for (let i = 0; i < 40; i++) {
    const r = await request.get(`${MAILPIT}/api/v1/search?query=${encodeURIComponent('to:' + address)}`);
    const j = await r.json();
    if (j.messages && j.messages.length) {
      const m = await (await request.get(`${MAILPIT}/api/v1/message/${j.messages[0].ID}`)).json();
      return m.Text;
    }
    await new Promise((res) => setTimeout(res, 250));
  }
  throw new Error('no mail for ' + address);
}

async function login(page, user = 'Test User', pw = PW, remember = true) {
  await page.goto('/login');
  await page.fill('input[name=username]', user);
  await page.fill('input[name=password]', pw);
  if (!remember) await page.uncheck('input[name=remember]');
  await page.click('form[action="/login"] button[type=submit]');
  await expect(page.locator('.user-link')).toHaveText(user);
}

test.beforeAll(async ({ request }) => {
  await request.delete(`${MAILPIT}/api/v1/messages`);
});

test('register with a non-academic address: warning, then approval link', async ({ page, request }) => {
  await page.goto('/register');
  await page.fill('input[name=username]', 'Webmail');
  await page.fill('input[name=email]', 'webmail.person@gmail.com');
  await page.fill('input[name=affiliation]', 'Example University');
  await page.fill('textarea[name=interests]', 'CMB');
  const passwords = async () => {
    await page.fill('input[name=password]', 'a long e2e password');
    await page.fill('input[name=password_confirm]', 'a long e2e password');
  };
  await passwords();
  await page.check('input[name=accept_terms]');
  await page.waitForTimeout(3200);
  const submit = page.locator('form[action="/register"] button[type=submit]');
  await submit.click(); // blocked by the browser: no surname
  expect(await page.locator('input[name=username]').evaluate((e) => e.validity.patternMismatch)).toBe(true);
  await page.fill('input[name=username]', 'Webmail Person');
  await submit.click();
  await expect(page.locator('main')).toContainText('does not look like an academic address');
  await shot(page, 'register-warning');
  await passwords();
  await page.check('input[name=confirm_email]');
  await submit.click();
  await expect(page.locator('main')).toContainText('administrator will review');
  const text = await mailTo(request, 'coffeepot@cosmocoffee.info');
  const link = text.match(/Activate: (\S+)/)[1];
  await page.goto(link.replace(/^https?:\/\/[^/]+/, ''));
  await shot(page, 'review-registration');
  await page.click('text=Activate this account');
  await expect(page.locator('main')).toContainText('has been activated');
});

test('register, activate by email, stay logged in across browser restarts', async ({ browser, request }) => {
  const ctx = await browser.newContext();
  const page = await ctx.newPage();
  await page.goto('/register');
  await page.fill('input[name=username]', 'E2E Person');
  await page.fill('input[name=email]', 'e2e.person@example.ac.uk');
  await page.fill('input[name=affiliation]', 'Example University');
  await page.fill('textarea[name=interests]', 'CMB');
  await page.fill('input[name=password]', 'a long e2e password');
  await page.fill('input[name=password_confirm]', 'a long e2e password');
  await page.check('input[name=accept_terms]');
  await page.waitForTimeout(3200); // minimum form fill time (bot trap)
  await page.click('form[action="/register"] button[type=submit]');
  await expect(page.locator('main')).toContainText('activation link');
  const text = await mailTo(request, 'e2e.person@example.ac.uk');
  const link = text.match(/https?:\/\/\S+\/activate\?u=\d+&k=[\w-]+/)[0];
  await page.goto(link.replace(/^https?:\/\/[^/]+/, ''));
  await page.click('text=Activate my account');
  await expect(page.locator('.user-link')).toHaveText('E2E Person');
  await shot(page, 'profile-after-activation');

  // Close the browser (keep cookies like a real browser restart would) and reopen.
  const state = await ctx.storageState();
  const cookie = state.cookies.find((c) => c.name === 'cc_login');
  expect(cookie).toBeTruthy();
  expect(cookie.httpOnly).toBe(true);
  expect(cookie.secure).toBe(true);
  expect(cookie.sameSite).toBe('Lax');
  expect(cookie.expires - Date.now() / 1000).toBeGreaterThan(399 * 86400);
  await ctx.close();
  const ctx2 = await browser.newContext({ storageState: state });
  const page2 = await ctx2.newPage();
  await page2.goto('/');
  await expect(page2.locator('.user-link')).toHaveText('E2E Person');
  // Logout is a POST button
  await page2.click('.user-menu summary');
  await page2.click('.user-menu button:has-text("Log out")');
  await expect(page2.locator('.flash')).toContainText('logged out');
  await expect(page2.locator('a[href="/login"]').first()).toBeVisible();
  await ctx2.close();
});

test('legacy phpBB remember-me cookies log the user in and are migrated', async ({ browser }) => {
  const ctx = await browser.newContext();
  await ctx.addCookies([
    { name: 'phpbb3_p5d3a_u', value: '900003', url: 'http://127.0.0.1:8090' },
    { name: 'phpbb3_p5d3a_k', value: 'legacykey0123456789', url: 'http://127.0.0.1:8090' },
    { name: 'phpbb3_p5d3a_sid', value: 'deadbeef', url: 'http://127.0.0.1:8090' },
  ]);
  const page = await ctx.newPage();
  await page.goto('/bookmarks');
  await expect(page.locator('.user-link')).toHaveText('Test User');
  const names = (await ctx.cookies()).map((c) => c.name);
  expect(names).toContain('cc_login');
  expect(names.filter((n) => n.startsWith('phpbb3_'))).toEqual([]);
  await ctx.close();
});

test('password reset via emailed link', async ({ page, request }) => {
  await page.goto('/forgot-password');
  await page.fill('input[name=username]', 'Test Combined');
  await page.click('form[action="/forgot-password"] button');
  await expect(page.locator('main')).toContainText('If an account matches');
  const text = await mailTo(request, 'test.combined@example.ac.uk');
  const link = text.match(/https?:\/\/\S+\/reset-password\?u=\d+&token=[\w-]+/)[0];
  await page.goto(link.replace(/^https?:\/\/[^/]+/, ''));
  await page.fill('input[name=password]', 'my new password');
  await page.fill('input[name=password_confirm]', 'my new password');
  await page.click('text=Set password and log in');
  await expect(page.locator('.user-link')).toHaveText('Test Combined');
});

test('arXiv listing with keywords, bookmark toggle, notes and tags', async ({ page }) => {
  await login(page);
  await page.goto('/arxiv/2026-08-05');
  await expect(page.locator('h1')).toContainText('Filtered abstracts for astro-ph, gr-qc');
  await expect(page.locator('mark.key').first()).toBeVisible();
  await page.waitForFunction(() => document.querySelector('mjx-container') !== null, null, { timeout: 20000 });
  await shot(page, 'arxiv-listing');
  const first = page.locator('article.paper').first();
  const tag = await first.getAttribute('id');
  const btn = first.locator('.bookmark-btn');
  await expect(btn).toHaveText('☆');
  await btn.click();
  await expect(btn).toHaveText('★');
  await expect(first.locator('.bm-more')).toBeVisible();
  await page.reload();
  await expect(page.locator(`article[id="${tag}"] .bookmark-btn`)).toHaveText('★');

  // "add to <club>" on another paper bookmarks and shares it in one step
  const second = page.locator('article.paper').nth(1);
  const tag2 = await second.getAttribute('id');
  await expect(second.locator('.bookmark-btn')).toHaveText('☆');
  await second.locator('.club-btn').first().click();
  await expect(second.locator('.club-btn').first()).toHaveText(/^✓ /);
  await expect(second.locator('.bookmark-btn')).toHaveText('★');
  await page.reload();
  await expect(page.locator(`article[id="${tag2}"] .club-btn`).first()).toHaveText(/^✓ /);
  await page.locator(`article[id="${tag2}"] .bookmark-btn`).click(); // unbookmark: club share goes too
  await expect(page.locator(`article[id="${tag2}"] .club-btn`).first()).toHaveText(/^add to /);
  await expect(page.locator(`article[id="${tag2}"] .bm-more`)).toBeHidden();

  // "+ note, tags, club" opens the bookmark list with this paper's editor open
  await page.locator(`article[id="${tag}"] .bm-more`).click();
  const bm = page.locator(`article.bookmark[id="${tag}"]`);
  await expect(bm.locator('.bm-edit')).toBeVisible();
  await expect(bm.locator('.bm-club')).toBeVisible();
  await page.goto('/bookmarks?sort=added');
  await expect(bm.locator('.bm-edit')).toBeHidden();
  await bm.locator('.bm-toggle').click();
  await bm.locator('input[name=note]').fill('Check figure 3');
  await bm.locator('input[name=new_tag]').fill('dust');
  await bm.locator('button:has-text("Save")').click();
  await expect(page.locator(`article[id="${tag}"] .bnote`)).toContainText('Check figure 3');
  await expect(page.locator(`article[id="${tag}"] .btag`)).toContainText('dust');
  await page.click('.tags-filter >> text=dust');
  await expect(page.locator('article.bookmark')).toHaveCount(1);
  await shot(page, 'bookmarks');
  // Unbookmark from the bookmark list
  await page.goto('/bookmarks?sort=added');
  page.once('dialog', (d) => d.accept());
  await page.locator(`article[id="${tag}"] .bm-remove`).click();
  await expect(page.locator(`article[id="${tag}"]`)).toHaveCount(0);
});

test('journal club manager marks a paper old', async ({ page }) => {
  await login(page);
  await page.goto('/club/900001');
  const papers = page.locator('article.bookmark');
  const n = await papers.count();
  expect(n).toBeGreaterThan(0);
  const tag = await papers.first().getAttribute('id');
  await papers.first().locator('button:has-text("Mark old")').click();
  await expect(page.locator('article.bookmark')).toHaveCount(n - 1);
  await page.click('.subnav >> text=Old papers');
  await expect(page.locator(`article[id="${tag}"]`)).toBeVisible();
  await shot(page, 'club');
});

test('new topic with live preview, maths, code and an image attachment; reply', async ({ page }) => {
  await login(page);
  await page.goto('/forum/11/new');
  await page.fill('input[name=subject]', 'E2E maths topic');
  const body = 'The formula $E = mc^2$ and $$\\int_0^1 x\\,dx$$\n[code]export PATH=$PATH:/opt/bin\nCC=$(CC)[/code]';
  await page.fill('#post-body', body);
  await expect(page.locator('#live-preview')).toBeVisible();
  await expect(page.locator('#live-preview pre code')).toContainText('$PATH');
  // attachment
  const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', 'base64');
  await page.setInputFiles('#attachment-file', { name: 'figure.png', mimeType: 'image/png', buffer: png });
  await expect(page.locator('#attachment-list li')).toHaveCount(1);
  await expect(page.locator('#post-body')).toHaveValue(/\[attachment=0\]figure\.png\[\/attachment\]/);
  // a second figure dropped onto the message box
  await page.locator('#post-body').evaluate((ta, b64) => {
    const bytes = Uint8Array.from(atob(b64), c => c.charCodeAt(0));
    const dt = new DataTransfer();
    dt.items.add(new File([bytes], 'dropped.png', { type: 'image/png' }));
    ta.setSelectionRange(ta.value.length, ta.value.length);
    ta.dispatchEvent(new DragEvent('drop', { dataTransfer: dt, bubbles: true, cancelable: true }));
  }, png.toString('base64'));
  await expect(page.locator('#attachment-list li')).toHaveCount(2);
  await expect(page.locator('#post-body')).toHaveValue(/\[attachment=1\]figure\.png\[\/attachment\][^]*\[attachment=0\]dropped\.png\[\/attachment\]/);
  await page.click('button[type=submit]:has-text("Submit")');
  await expect(page.locator('h1')).toContainText('E2E maths topic');
  await page.waitForFunction(() => document.querySelectorAll('.post-body mjx-container').length >= 2, null, { timeout: 20000 });
  await expect(page.locator('.post-body pre code')).toHaveText(/export PATH=\$PATH:\/opt\/bin/);
  expect(await page.locator('.post-body pre mjx-container').count()).toBe(0);
  await expect(page.locator('.post-body figure img')).toHaveCount(2);
  await shot(page, 'topic-with-maths');
  await page.click('a.button:has-text("Reply")');
  await page.fill('#post-body', 'A reply quoting [b]bold[/b] text');
  await page.click('button[type=submit]:has-text("Submit")');
  await expect(page.locator('article.post')).toHaveCount(2);
  await expect(page.locator('article.post').last().locator('b')).toHaveText('bold');
});

test('job topic with a "Show until" date', async ({ page }) => {
  await login(page);
  await page.goto('/forum/8/new');
  await page.fill('input[name=subject]', 'E2E postdoc');
  await page.fill('#post-body', 'Apply now');
  await page.click('button[type=submit]:has-text("Submit")'); // the browser insists on a date
  await expect(page).toHaveURL(/forum\/8\/new/);
  await expect(page.locator('input[name=show_until]:invalid')).toHaveCount(1);
  const date = new Date(Date.now() + 30 * 86400e3).toISOString().slice(0, 10);
  await page.fill('input[name=show_until]', date);
  await shot(page, 'job-form');
  await page.click('button[type=submit]:has-text("Preview")');
  await expect(page.locator('input[name=show_until]')).toHaveValue(date);
  // one preview only, and typing updates it
  await page.fill('#post-body', 'Apply [b]soon[/b]');
  await expect(page.locator('.preview-box b')).toHaveText('soon');
  await expect(page.locator('#live-preview')).toHaveCount(1);
  await expect(page.locator('.recent-posts')).toHaveCount(0);
  await shot(page, 'job-preview');
  await page.click('button[type=submit]:has-text("Submit")');
  await expect(page.locator('p.note')).toContainText('will be shown until');
  await page.goto('/forum/11/new');
  await expect(page.locator('input[name=show_until]')).toHaveCount(0);
});

test('mobile layout', async ({ browser }) => {
  const ctx = await browser.newContext({ viewport: { width: 375, height: 800 }, isMobile: true, hasTouch: true });
  const page = await ctx.newPage();
  await page.goto('/');
  await expect(page.locator('.nav-toggle')).toBeVisible();
  await expect(page.locator('#main-nav')).toBeHidden();
  await page.click('.nav-toggle');
  await expect(page.locator('#main-nav')).toBeVisible();
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow).toBeLessThanOrEqual(1);
  await shot(page, 'mobile-home');
  await page.goto('/arxiv');
  const overflow2 = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow2).toBeLessThanOrEqual(1);
  await shot(page, 'mobile-arxiv');
  await ctx.close();
});
