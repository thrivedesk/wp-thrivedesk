import { expect, test } from '@playwright/test';

import { portalUrl } from './helpers/env';
import { portalIsEntitled } from './helpers/wp';

/**
 * The portal search asks the help center for articles in the site's language.
 * The help center answers in its default language when no language is named, so
 * customers of a translated site were shown articles they could not read.
 */
test('finds the help center article written in the language of the site', async ({ page }) => {
	await page.goto(portalUrl());

	test.skip(!(await portalIsEntitled(page)), 'the account under test has no portal access');

	const siteLanguage = ((await page.locator('html').getAttribute('lang')) ?? '').split('-')[0];

	await page.route('**/api/articles?*', async (route) => {
		const asked = new URL(route.request().url()).searchParams.get('locale');
		const title = asked === siteLanguage ? 'Article in the site language' : 'Article in the default language';

		await route.fulfill({
			headers: { 'Access-Control-Allow-Origin': '*' },
			json: { data: [{ title, excerpt: '', category: '', links: { getLink: 'https://help.example.test/article' } }] },
		});
	});

	await page.locator('#openConversationModal').click();
	await page.locator('#td-search-input').pressSequentially('refund');

	await expect(page.locator('.td-search-list a')).toContainText('Article in the site language');
});
