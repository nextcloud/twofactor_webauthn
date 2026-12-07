/**
 * SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { confirmPassword } from '@nextcloud/password-confirmation'
import { defineStore } from 'pinia'
import * as RegistrationService from './services/RegistrationService.js'

export const useMainStore = defineStore('main', {
	state: () => ({
		devices: [],
	}),
	actions: {
		addDevice(device) {
			this.devices.push(device)
			this.devices.sort((d1, d2) => d1.name.localeCompare(d2.name))
		},

		async removeDevice(entityId) {
			const device = this.devices.find((device) => device.entityId === entityId)

			this.devices = this.devices.filter((device) => device.entityId !== entityId)

			try {
				await RegistrationService.removeRegistration(entityId)
			} catch (err) {
				// Rollback
				this.addDevice(device)

				throw err
			}
		},

		async changeActivationState({ entityId, active }) {
			const device = this.devices.find((device) => device.entityId === entityId)
			// Optimistic, so a cancelled password confirmation also flips the switch back
			device.active = active

			try {
				await confirmPassword()
				await RegistrationService.changeActivationState(entityId, active)
			} catch (err) {
				// Rollback
				device.active = !active

				throw err
			}
		},
	},
})
