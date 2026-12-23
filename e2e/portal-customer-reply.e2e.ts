import { expect, test } from '@playwright/test';

import { portalUrl } from './helpers/env';
import { confirmSwal, portalIsEntitled, swalTitle } from './helpers/wp';

/**
 * A reply ThriveDesk accepted has to be reported as sent. It answers 201, and
 * the plugin once took anything but a 200 for a failure, so customers were
 * asked to send again what had already arrived.
 */
test('tells the customer their reply was sent, and shows it on the ticket', async ({ page }) => {
	await page.goto(portalUrl());

	test.skip(!(await portalIsEntitled(page)), 'the account under test has no portal access');

	await page.locator('#conversation-table a.td-ticket-link').first().click();

	const reply = `Portal reply ${Date.now()}`;

	await page.frameLocator('#td_conversation_editor_ifr').locator('body').fill(reply);
	await page.locator('#td_conversation_reply_submit').click();

	await expect(swalTitle(page)).toHaveText('Reply sent');
	await confirmSwal(page);

	await expect(page.getByText(reply)).toBeVisible();
});
