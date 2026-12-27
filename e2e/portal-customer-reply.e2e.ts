import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

import { portalUrl } from './helpers/env';
import { confirmSwal, portalIsEntitled, swalTitle } from './helpers/wp';

/**
 * A reply ThriveDesk accepted has to be reported as sent. It answers 201, and
 * the plugin once took anything but a 200 for a failure, so customers were
 * asked to send again what had already arrived.
 *
 * ThriveDesk stores every reply it receives, so a double click must not send
 * two, and a server error has to be shown rather than leave the button spinning.
 */
async function writeReply(page: Page, reply: string): Promise<void> {
	await page.goto(portalUrl());

	test.skip(!(await portalIsEntitled(page)), 'the account under test has no portal access');

	await page.locator('#conversation-table a.td-ticket-link').first().click();
	await page.frameLocator('#td_conversation_editor_ifr').locator('body').fill(reply);
}

test('tells the customer their reply was sent, and shows it on the ticket', async ({ page }) => {
	const reply = `Portal reply ${Date.now()}`;

	await writeReply(page, reply);
	await page.locator('#td_conversation_reply_submit').click();

	await expect(swalTitle(page)).toHaveText('Reply sent');
	await confirmSwal(page);

	await expect(page.getByText(reply)).toBeVisible();
});

test('sends one reply when the button is clicked twice', async ({ page }) => {
	let sent = 0;

	await writeReply(page, 'Clicked twice');
	await page.route('**/admin-ajax.php', async (route) => {
		sent += 1;
		await route.fulfill({ json: { status: 'success', message: '' } });
	});
	await page.locator('#td_conversation_reply_submit').dblclick();

	await expect(swalTitle(page)).toHaveText('Reply sent');
	expect(sent).toBe(1);
});

test('says so when the server fails, and lets the customer try again', async ({ page }) => {
	await writeReply(page, 'Server is down');
	await page.route('**/admin-ajax.php', (route) => route.fulfill({ status: 502 }));
	await page.locator('#td_conversation_reply_submit').click();

	await expect(swalTitle(page)).toHaveText('Oops...');
	await expect(page.getByText('Your reply could not be sent. Please try again.')).toBeVisible();
	await expect(page.locator('#td-reply-spinner')).toBeHidden();
	await expect(page.locator('#td_conversation_reply_submit')).toBeEnabled();
});

test('shows the reason when ThriveDesk refuses the reply', async ({ page }) => {
	await writeReply(page, 'Refused');
	await page.route('**/admin-ajax.php', (route) => route.fulfill({ json: { status: 'error', message: 'This ticket is closed.' } }));
	await page.locator('#td_conversation_reply_submit').click();

	await expect(page.getByText('This ticket is closed.')).toBeVisible();
	await expect(page.locator('#td-reply-spinner')).toBeHidden();
	await expect(page.locator('#td_conversation_reply_submit')).toBeEnabled();
});
