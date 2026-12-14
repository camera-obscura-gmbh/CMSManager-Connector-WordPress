import assert from 'node:assert/strict';
import { mkdir } from 'node:fs/promises';
import { pathToFileURL } from 'node:url';

const origin = 'http://127.0.0.1:8099';
const { chromium } = await import(pathToFileURL(process.env.PLAYWRIGHT_MODULE).href);
const browser = await chromium.launch();
try {
  const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
  await page.route('**/*', (route) => route.request().url().startsWith(origin + '/') ? route.continue() : route.abort());
  await page.goto(origin + '/wp-login.php');
  await page.locator('#user_login').fill('sandbox');
  await page.locator('#user_pass').fill(process.env.CMSMANAGER_BROWSER_PASSWORD);
  await page.locator('#wp-submit').click();
  await page.waitForURL('**/wp-admin/**');
  await page.goto(origin + '/wp-admin/plugins.php');

  const row = page.locator('tr[data-plugin="cmsmanager-connector/cmsmanager-connector.php"]');
  await row.waitFor();
  assert.match(await row.innerText(), /Sichere Anbindung dieser WordPress-Website an CMSManager/);
  const settings = row.locator('.row-actions').getByRole('link', { name: 'Einstellungen' });
  await settings.focus();
  const output = process.env.BROWSER_ARTIFACTS;
  await mkdir(output, { recursive: true });
  await page.screenshot({ path: output + '/pluginliste.png' });
  await settings.click();
  await page.waitForURL('**/options-general.php?page=cmsmanager-connector');
  assert.match(await page.locator('h1').innerText(), /CMSManager Connector/);

  await page.goto(origin + '/wp-admin/plugins.php');
  assert.equal(await row.locator('.plugin-version-author-uri .open-plugin-details-modal').count(), 1);
  const detailsLink = row.locator('.plugin-version-author-uri').getByRole('link', { name: 'Details zu CMSManager Connector anzeigen' });
  assert.equal(await detailsLink.innerText(), 'Details anzeigen');
  await detailsLink.click();
  const details = page.frameLocator('#TB_iframeContent');
  await details.getByRole('heading', { name: 'Lesende REST-API' }).waitFor();
  const content = await details.locator('#section-description').innerText();
  for (const label of ['Installierte Version 1.2.2', 'camera obscura', 'GPL-2.0-or-later', 'WordPress ab 7.1', 'PHP ab 8.3', 'CMSManager-API v1']) {
    assert.ok(content.includes(label), label);
  }
  const repo = 'https://github.com/camera-obscura-gmbh/CMSManager-Connector-WordPress';
  assert.equal(await details.getByRole('link', { name: 'GitHub-Repository' }).getAttribute('href'), repo);
  assert.equal(await details.getByRole('link', { name: 'Releases', exact: true }).getAttribute('href'), repo + '/releases');
  await page.screenshot({ path: output + '/plugindetails.png' });

  await details.getByRole('link', { name: 'Installation', exact: true }).click();
  await details.locator('#section-installation').getByText(/erzeuge ein Token/).waitFor();
  await details.locator('a[name="changelog"]').click();
  await details.getByRole('heading', { name: 'Versionshistorie' }).waitFor();
  await details.locator('#section-changelog').getByRole('heading', { name: '1.2.2', exact: true }).waitFor();
  assert.equal(await details.locator('#section-changelog h4').count(), 5);
  await page.screenshot({ path: output + '/changelog.png' });
  console.log('Plugin row, settings route, and native plugin information tabs passed.');
} finally {
  await browser.close();
}
