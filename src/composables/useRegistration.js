/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { confirmPassword } from '@nextcloud/password-confirmation'
import { startRegistration } from '@simplewebauthn/browser'
import { ref } from 'vue'
import logger from '../logger.js'
import * as RegistrationService from '../services/RegistrationService.js'
import { useMainStore } from '../store.js'

export const RegistrationSteps = Object.freeze({
	READY: 1,
	REGISTRATION: 2,
	NAMING: 3,
	PERSIST: 4,
})

/**
 * State and steps of adding a new security key
 *
 * @param {Function} onAdded called after the key was saved
 */
export function useRegistration(onAdded = () => {}) {
	const mainStore = useMainStore()

	const name = ref('')
	const registrationResponse = ref(null)
	const step = ref(RegistrationSteps.READY)
	const errorMessage = ref(null)

	/**
	 * Start the WebAuthn registration ceremony
	 */
	async function start() {
		if (step.value !== RegistrationSteps.READY) {
			return
		}

		errorMessage.value = null
		logger.info('Starting to add a new twofactor webauthn device')
		step.value = RegistrationSteps.REGISTRATION

		try {
			await confirmPassword()
			const registrationData = await RegistrationService.startRegistration()
			registrationResponse.value = await startRegistration({
				optionsJSON: registrationData,
			})
			step.value = RegistrationSteps.NAMING
		} catch (error) {
			if (error?.name && error?.message) {
				logger.error(error.name + ': ' + error.message, {
					error,
				})

				// Do not show an error when the user aborts registration
				if (error.name !== 'AbortError') {
					errorMessage.value = error.message
				}
			}

			step.value = RegistrationSteps.READY
		}
	}

	/**
	 * Persist the named security key
	 */
	async function submit() {
		if (step.value !== RegistrationSteps.NAMING) {
			return
		}
		step.value = RegistrationSteps.PERSIST
		errorMessage.value = null

		try {
			await confirmPassword()
			await saveRegistrationData()
			logger.debug('registration data saved')
			reset()
			onAdded()
		} catch (error) {
			logger.error(error, { error })
			errorMessage.value = error.message
			// Keep the credential so the user can retry without another authenticator prompt
			step.value = RegistrationSteps.NAMING
		}
	}

	/**
	 * Send the registration response to the server and add the device to the store
	 */
	async function saveRegistrationData() {
		try {
			const device = await RegistrationService.finishRegistration(
				name.value,
				JSON.stringify(registrationResponse.value),
			)
			mainStore.addDevice(device)
			logger.debug('new device added to store', { device })
		} catch (error) {
			logger.error('Error persisting webauthn registration', { error })
			throw new Error(t('twofactor_webauthn', 'Server error while trying to complete security key registration'), { cause: error })
		}
	}

	/**
	 * Reset to the initial state
	 */
	function reset() {
		name.value = ''
		registrationResponse.value = null
		step.value = RegistrationSteps.READY
	}

	return { name, step, errorMessage, start, submit }
}
