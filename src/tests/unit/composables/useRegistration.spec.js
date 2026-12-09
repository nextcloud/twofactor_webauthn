/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createPinia, setActivePinia } from 'pinia'
import { RegistrationSteps, useRegistration } from '../../../composables/useRegistration.js'
import { useMainStore } from '../../../store.js'
import { mockRequests, restoreRequests } from '../axios.js'

const buffer = new Uint8Array([1, 2, 3]).buffer
const registrationOptions = {
	challenge: 'AQID',
	rp: { name: 'Nextcloud' },
	user: { id: 'AQID', name: 'admin', displayName: 'admin' },
	pubKeyCredParams: [],
}

describe('useRegistration', function() {
	// The tests that log errors take over 2s on CI
	this.timeout(10000)

	const jsdomAtob = globalThis.atob
	let createCredential
	let finishRegistration

	beforeEach(() => {
		setActivePinia(createPinia())

		// jsdom-global's atob rejects valid base64
		globalThis.atob = (base64) => Buffer.from(base64, 'base64').toString('latin1')

		globalThis.PublicKeyCredential = function() {}
		createCredential = async () => ({
			id: 'AQID',
			rawId: buffer,
			type: 'public-key',
			response: {
				clientDataJSON: buffer,
				attestationObject: buffer,
				getTransports: () => [],
			},
			getClientExtensionResults: () => ({}),
			authenticatorAttachment: null,
		})
		Object.defineProperty(navigator, 'credentials', {
			configurable: true,
			value: { create: () => createCredential() },
		})

		finishRegistration = () => ({ entityId: 1, name: 'key', active: true })
		mockRequests((config) => config.url.endsWith('/startregister') ? registrationOptions : finishRegistration(config))
	})

	afterEach(() => {
		restoreRequests()
		globalThis.atob = jsdomAtob
		delete globalThis.PublicKeyCredential
		delete navigator.credentials
	})

	it('asks for a name once the authenticator created the credential', async () => {
		const { step, start } = useRegistration()

		await start()

		expect(step.value).to.equal(RegistrationSteps.NAMING)
	})

	it('ignores start while a registration is running', async () => {
		let requests = 0
		mockRequests(() => {
			requests++
			return registrationOptions
		})
		const { start } = useRegistration()

		await Promise.all([start(), start()])

		expect(requests).to.equal(1)
	})

	it('goes back to the start without an error if the user aborts', async () => {
		createCredential = async () => {
			throw new DOMException('aborted', 'AbortError')
		}
		const { step, errorMessage, start } = useRegistration()

		await start()

		expect(step.value).to.equal(RegistrationSteps.READY)
		expect(errorMessage.value).to.equal(null)
	})

	it('ignores submit before the credential exists', async () => {
		let requests = 0
		mockRequests(() => {
			requests++
		})
		const { step, submit } = useRegistration()

		await submit()

		expect(step.value).to.equal(RegistrationSteps.READY)
		expect(requests).to.equal(0)
	})

	it('saves the named key and resets', async () => {
		let sentName
		finishRegistration = (config) => {
			sentName = JSON.parse(config.data).name
			return { entityId: 1, name: sentName, active: true }
		}
		let added = false
		const { name, step, start, submit } = useRegistration(() => {
			added = true
		})

		await start()
		name.value = 'key'
		await submit()

		expect(sentName).to.equal('key')
		expect(useMainStore().devices.map((device) => device.name)).to.deep.equal(['key'])
		expect(step.value).to.equal(RegistrationSteps.READY)
		expect(name.value).to.equal('')
		expect(added).to.equal(true)
	})

	it('keeps the credential for a retry if saving fails', async () => {
		let attempts = 0
		finishRegistration = (config) => {
			attempts++
			if (attempts === 1) {
				throw new Error('Request failed')
			}
			return { entityId: 1, name: 'key', active: true, data: JSON.parse(config.data).data }
		}
		const { name, step, errorMessage, start, submit } = useRegistration()

		await start()
		name.value = 'key'
		await submit()

		expect(step.value).to.equal(RegistrationSteps.NAMING)
		expect(name.value).to.equal('key')
		expect(errorMessage.value).to.equal('Server error while trying to complete security key registration')

		await submit()

		expect(step.value).to.equal(RegistrationSteps.READY)
		expect(useMainStore().devices).to.have.length(1)
	})
})
