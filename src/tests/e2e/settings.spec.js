/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '@playwright/test'
import { randomBytes } from 'crypto'
import { login } from './login.js'
import { disableTwofactorAuth, enforceTwofactorAuth } from './occ.js'
import { createVirtualAuthenticator } from './virtualAuthenticator.js'

const randomHex = () => randomBytes(16).toString('hex')

test.beforeAll(async () => {
	await enforceTwofactorAuth(false)
})

test.beforeEach(async ({ page }) => {
	await createVirtualAuthenticator(page)
	await disableTwofactorAuth(['admin'])
	await login(page)
})

test('add device and login', async ({ page }) => {
	const keyName = randomHex()

	await page.goto('./index.php/settings/user/security')
	await page.locator('#twofactor-webauthn-settings').getByRole('button', { name: 'Add passkey or security key' }).click()
	await page.getByLabel('Device name').fill(keyName)
	await page.getByRole('button', { name: 'Add', exact: true }).click()

	// Device should be added to the list
	await expect(page.locator('#two-factor-auth')).toContainText(keyName)

	// Nextcloud 28 and above: await page.getByLabel('Settings menu').click()
	await page.locator('[aria-controls="header-menu-user-menu"]').click()
	await page.getByRole('link', { name: 'Log out' }).click()
	await page.locator('#user').fill('admin')
	await page.locator('#password').fill('admin')
	await page.locator('#password').press('Enter')

	// Wait for login to finish
	await page.waitForURL('**/apps/**')
})

test('add device and remove it again', async ({ page }) => {
	const keyName = randomHex()

	await page.goto('./index.php/settings/user/security')
	await page.getByLabel('Settings menu').click()
	await page.getByRole('link', { name: 'Personal settings' }).click()
	await page.getByLabel('Personal').getByRole('link', { name: 'Security' }).click()

	// Add a new device
	await page.locator('#twofactor-webauthn-settings').getByRole('button', { name: 'Add passkey or security key' }).click()
	await page.getByLabel('Device name').fill(keyName)
	await page.getByRole('button', { name: 'Add', exact: true }).click()

	// Device should be added to the list
	await expect(page.locator('#two-factor-auth')).toContainText(keyName)

	// Remove the device
	await page.getByRole('button', { name: `Delete ${keyName}` }).click()
	await page.getByRole('dialog', { name: `Delete ${keyName}?` }).getByRole('button', { name: 'Delete' }).click()

	// Device should be removed from the list
	await expect(page.locator('#two-factor-auth')).not.toContainText(keyName)
})

test('add device and disable it', async ({ page }) => {
	const keyName = randomHex()

	await page.goto('./index.php/settings/user/security')
	await page.getByLabel('Settings menu').click()
	await page.getByRole('link', { name: 'Personal settings' }).click()
	await page.getByLabel('Personal').getByRole('link', { name: 'Security' }).click()

	// Add a new device
	await page.locator('#twofactor-webauthn-settings').getByRole('button', { name: 'Add passkey or security key' }).click()
	await page.getByLabel('Device name').fill(keyName)
	await page.getByRole('button', { name: 'Add', exact: true }).click()

	// Device should be added to the list
	await expect(page.locator('#two-factor-auth')).toContainText(keyName)

	// Device should be active by default
	const toggle = page.getByRole('switch', { name: keyName })
	await expect(toggle).toBeChecked()

	// Deactivate device
	await toggle.click({ force: true })
	await expect(toggle).not.toBeChecked()

	// Activate device again
	await toggle.click({ force: true })
	await expect(toggle).toBeChecked()
})

test('show hint when all devices are disabled', async ({ page }) => {
	const keyName = randomHex()

	await page.goto('./index.php/settings/user/security')
	await page.getByLabel('Settings menu').click()
	await page.getByRole('link', { name: 'Personal settings' }).click()
	await page.getByLabel('Personal').getByRole('link', { name: 'Security' }).click()

	// Add a new device
	await page.locator('#twofactor-webauthn-settings').getByRole('button', { name: 'Add passkey or security key' }).click()
	await page.getByLabel('Device name').fill(keyName)
	await page.getByRole('button', { name: 'Add', exact: true }).click()

	// Device should be added to the list
	await expect(page.locator('#two-factor-auth')).toContainText(keyName)

	// Hint should not be visible as a new device was just added
	await expect(page.locator('#twofactor-webauthn-settings')).not.toContainText('All security keys are deactivated.')

	// Disable all devices
	const toggles = await page.locator('#twofactor-webauthn-settings').getByRole('switch').all()
	expect(toggles.length).toBeGreaterThan(0)
	for (const toggle of toggles) {
		if (await toggle.isChecked()) {
			await toggle.click({ force: true })
			await expect(toggle).not.toBeChecked()
		}
	}

	// Hint should be visible
	await expect(page.locator('#twofactor-webauthn-settings')).toContainText('All security keys are deactivated.')
})
