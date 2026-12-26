const { test, expect } = require('@playwright/test');
const { randomUUID } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const username = process.env.ADMIN_USER || 'Admin';
const password = fs.readFileSync(path.resolve(__dirname, '../secrets/admin-password'), 'utf8').trim();
async function currentUser(page) {
  try {
    return await page.evaluate(async () => {
      const result = await fetch((window.mw?.config.get('wgScriptPath') || '') + '/api.php?action=query&meta=userinfo&format=json', {cache:'no-store'});
      const data = await result.json();
      return data.query?.userinfo?.anon === undefined ? data.query?.userinfo?.name : null;
    });
  } catch { return null; }
}
async function login(page) {
  await page.goto('https://test.localhost/wiki/Special:UserLogin', {waitUntil:'domcontentloaded'});
  await page.locator('[name=wpName]').fill(username);
  await page.locator('[name=wpPassword]').fill(password);
  await page.locator('[name=wploginattempt]').click();
  await expect.poll(() => currentUser(page), {timeout:30000}).toBe(username);
}
test('browser login propagates between local wikis and global logout ends it', async ({ page }) => {
  const outbound = new Set();
  page.on('request', request => {
    const host = new URL(request.url()).hostname;
    if (host && host !== 'localhost' && !host.endsWith('.localhost')) outbound.add(host);
  });
  await login(page);
  for (const wiki of ['meta', 'login', 'test']) {
    await page.goto(`https://${wiki}.localhost/wiki/Main_Page`, {waitUntil:'domcontentloaded'});
    // Allow MediaWiki's background SSO request to establish this host's cookie.
    await expect.poll(() => currentUser(page), { timeout: 15000 }).toBe(username);
  }
  const uiWiki = `${process.env.DOCKER_FIXTURE_PREFIX || 'docker'}uismoke`;
  const creationQuery = new URLSearchParams({wpsitename:'Docker browser fixture', wpdbname:uiWiki, wpsubdomainauto:'0'});
  await page.goto(`https://meta.localhost/wiki/Special:CreateNewWiki/wiki?${creationQuery}`, {waitUntil:'domcontentloaded'});
  const subdomain = page.locator('[name=wpdbname]');
  await expect(subdomain).toBeVisible();
  // Clearing a manual subdomain must survive the next suggestion response.
  await subdomain.fill('');
  await expect(page.locator('[name=wpsubdomainauto]')).toHaveValue('0');
  const renamed = 'Docker browser fixture renamed';
  await Promise.all([
    page.waitForResponse(response => {
      const url = new URL(response.url());
      return url.searchParams.get('action') === 'skywikisubdomain' && url.searchParams.get('name') === renamed;
    }),
    page.locator('[name=wpsitename]').fill(renamed),
  ]);
  await expect(subdomain).toHaveValue('');
  const uiApi = `https://${uiWiki}.localhost/api.php?action=query&meta=siteinfo&format=json`;
  const existing = await page.request.get(uiApi);
  if (existing.status() !== 200) {
    await subdomain.fill(uiWiki);
    await page.locator('[name=wpsitename]').fill('Docker browser fixture');
    await page.locator('form').filter({has:page.locator('[name=wpdbname]')}).locator('button[type=submit], input[type=submit]').click();
    // The API can become ready before the progress page redirects the browser.
    await page.waitForURL(url => url.hostname === `${uiWiki}.localhost` && url.pathname === '/wiki/Main_Page',
      {waitUntil:'domcontentloaded', timeout:60000});
  }
  await expect.poll(async () => {
    const response = await page.request.get(uiApi);
    return response.status() === 200 && Boolean((await response.json()).query?.general);
  }, {timeout:60000}).toBe(true);
  const cookies = (await page.context().cookies()).filter(cookie => /Session$/.test(cookie.name));
  expect(cookies.length).toBeGreaterThan(0);
  for (const cookie of cookies) { expect(cookie.secure).toBe(true); expect(cookie.httpOnly).toBe(true); }
  expect([...outbound]).toEqual([]);
  await page.goto('https://test.localhost/wiki/Special:UserLogout', {waitUntil:'domcontentloaded'});
  await page.getByRole('button', {name:'Log out', exact:true}).click();
  await page.goto('https://meta.localhost/wiki/Main_Page');
  await expect.poll(() => currentUser(page), { timeout: 30000 }).toBeNull();
});

test('editing, Lua, uploads, and thumbnails work in the container', async ({ page }) => {
  await login(page);
  await page.goto('https://test.localhost/wiki/Main_Page', {waitUntil:'domcontentloaded'});
  const token = await page.evaluate(async () => (await (await fetch('/api.php?action=query&meta=tokens&format=json')).json()).query.tokens.csrftoken);
  const edit = await page.request.post('https://test.localhost/api.php', {form:{action:'edit',title:'Module:DockerSmoke',text:'return { main = function() return "docker-lua-ok" end }',token,format:'json'}});
  const editResult = await edit.json();
  expect(editResult.edit?.result, JSON.stringify(editResult)).toBe('Success');
  const parsed = await page.request.get('https://test.localhost/api.php', {params:{action:'parse',text:'{{#invoke:DockerSmoke|main}}',contentmodel:'wikitext',format:'json'}});
  expect((await parsed.json()).parse?.text?.['*']).toContain('docker-lua-ok');
  const filename = `DockerSmoke-${Date.now()}.png`;
  const image = fs.readFileSync(path.resolve(__dirname, '../../Moe-Counter/assets/favicon.png'));
  const upload = await page.request.post('https://test.localhost/api.php', {multipart:{action:'upload',filename,ignorewarnings:'1',token,format:'json',file:{name:'DockerSmoke.png',mimeType:'image/png',buffer:image}}});
  const uploadResult = await upload.json();
  expect(uploadResult.upload?.result, JSON.stringify(uploadResult)).toBe('Success');
  const info = await page.request.get('https://test.localhost/api.php', {params:{action:'query',titles:'File:' + filename,prop:'imageinfo',iiprop:'url',iiurlwidth:'16',format:'json'}});
  const data = await info.json();
  const file = Object.values(data.query.pages)[0].imageinfo[0];
  const thumbnail = await page.request.get(file.thumburl || file.url);
  expect(thumbnail.status()).toBe(200);
  expect(thumbnail.headers()['content-type']).toMatch(/^image\//);
});

test('Special:Import saves the XML revision, import summary and upload log', async ({ page }) => {
  await login(page);
  const title = 'Wp/en/Import test ' + randomUUID();
  const text = 'Imported content for ' + title;
  const xml = `<mediawiki xmlns="http://www.mediawiki.org/xml/export-0.10/" version="0.10" xml:lang="en">
    <siteinfo><sitename>Fixture</sitename><base>https://test.localhost/wiki/Main_Page</base>
    <case>first-letter</case><namespaces><namespace key="0" case="first-letter"/></namespaces></siteinfo>
    <page><title>${title}</title><ns>0</ns><id>1</id><revision><id>1</id>
    <timestamp>2020-01-01T00:00:00Z</timestamp><contributor><username>Import tester</username><id>1</id></contributor>
    <model>wikitext</model><format>text/x-wiki</format><text xml:space="preserve">${text}</text>
    </revision></page></mediawiki>`;
  await page.goto('https://test.localhost/wiki/Special:Import', {waitUntil:'domcontentloaded'});
  const form = page.locator('#mw-import-upload-form');
  await form.locator('input[type=file]').setInputFiles({
    name: 'fixture.xml', mimeType: 'application/xml', buffer: Buffer.from(xml),
  });
  await form.locator('[name=usernamePrefix]').fill('cwtest');
  const submitted = page.waitForResponse(r => r.request().isNavigationRequest() && r.request().method() === 'POST');
  await form.locator('button[type=submit], input[type=submit]').first().click();
  expect((await submitted).status()).toBe(200);
  const result = await page.request.get('https://test.localhost/api.php', {
    params: {
      action: 'query', titles: title, prop: 'revisions', rvslots: 'main', rvprop: 'content', rvlimit: 3,
      list: 'logevents', letitle: title, letype: 'import', leprop: 'type|user', format: 'json', formatversion: 2,
    },
  });
  const { query } = await result.json();
  expect(query.pages[0].revisions.map(r => r.slots.main.content)).toEqual([text, text]);
  expect(query.logevents).toEqual([expect.objectContaining({action: 'upload', user: username})]);
});

test('ManageWiki keeps all wiki rows and limits private configuration', async ({ request }) => {
  const privateWiki = `${process.env.DOCKER_FIXTURE_PREFIX || 'docker'}privatewiki`;
  const names = ['metawiki', 'testwiki', privateWiki];
  const response = await request.get('https://meta.localhost/api.php', {
    params: {
      action: 'query', list: 'wikiconfig', wcfwikis: names.join('|'),
      wcfprop: 'permissions|extensions|settings|sitename', format: 'json', formatversion: 2,
    },
  });
  expect(response.status()).toBe(200);
  const rows = (await response.json()).query.wikiconfig;
  expect(rows.map(row => row.name)).toEqual(names);
  for (const row of rows.slice(0, 2)) {
    expect(Object.keys(row.permissions).length).toBeGreaterThan(0);
  }
  expect(rows[2].private).toBe(true);
  for (const field of ['permissions', 'extensions', 'settings']) {
    expect(Object.hasOwn(rows[2], field)).toBe(false);
  }
});

test('new public and private wikis finish provisioning and private files stay protected', async ({ page }) => {
  const prefix = process.env.DOCKER_FIXTURE_PREFIX || 'docker';
  await expect.poll(async () => {
    const response = await page.request.get(`https://${prefix}smoke.localhost/api.php?action=query&meta=siteinfo&format=json`);
    if (response.status() !== 200) return false;
    return Boolean((await response.json()).query?.general);
  }, {timeout:60000}).toBe(true);
  const privateApi = await page.request.get(`https://${prefix}private.localhost/api.php?action=query&meta=siteinfo&format=json`);
  expect((await privateApi.json()).error?.code).toBe('readapidenied');
  const privateHost = `https://${prefix}private.localhost`;
  for (const path of ['/', '/wiki/Main_Page', '/wiki/Main_Page?action=history', '/index.php?title=Main_Page']) {
    const response = await page.request.get(privateHost + path);
    expect(response.status(), path).toBe(403);
    expect(response.headers()['cache-control']).toMatch(/private|no-store/);
    expect(await response.text()).toContain('class="skywiki-private-login"');
  }
  await page.goto(privateHost + '/', {waitUntil:'domcontentloaded'});
  await page.locator('.skywiki-private-login').click();
  await expect(page.locator('[name=wpName]')).toBeVisible();
  for (const url of [
    `https://${prefix}private.localhost/img_auth.php/docker-access-test.txt`,
    `https://${prefix}private.localhost/images/${prefix}privatewiki/docker-access-test.txt`,
    `https://${prefix}smoke.localhost/images/${prefix}privatewiki/docker-access-test.txt`,
  ]) {
    const response = await page.request.get(url);
    expect(await response.text()).not.toContain('Private development fixture');
    expect(response.status()).toBeGreaterThanOrEqual(400);
  }
});
