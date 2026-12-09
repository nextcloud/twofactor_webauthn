/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { createPinia, setActivePinia } from 'pinia'
import { useMainStore } from '../../store.js'
import { mockRequests, restoreRequests } from './axios.js'

describe('store', () => {
	let store

	beforeEach(() => {
		setActivePinia(createPinia())
		store = useMainStore()
		store.$patch({
			devices: [
				{ entityId: 1, name: 'a', active: true },
				{ entityId: 2, name: 'b', active: true },
			],
		})
	})

	afterEach(restoreRequests)

	it('deactivates a device', async () => {
		mockRequests(() => ({}))

		await store.changeActivationState({ entityId: 1, active: false })

		expect(store.devices[0].active).to.equal(false)
	})

	it('reactivates the device if the request fails', async () => {
		mockRequests(() => {
			throw new Error('Request failed')
		})

		let error
		try {
			await store.changeActivationState({ entityId: 1, active: false })
		} catch (e) {
			error = e
		}

		expect(error).to.be.an('error')
		expect(store.devices[0].active).to.equal(true)
	})

	it('removes a device', async () => {
		mockRequests(() => ({}))

		await store.removeDevice(1)

		expect(store.devices.map((device) => device.entityId)).to.deep.equal([2])
	})

	it('restores the device if removing it fails', async () => {
		mockRequests(() => {
			throw new Error('Request failed')
		})

		let error
		try {
			await store.removeDevice(1)
		} catch (e) {
			error = e
		}

		expect(error).to.be.an('error')
		expect(store.devices.map((device) => device.entityId)).to.deep.equal([1, 2])
	})
})
