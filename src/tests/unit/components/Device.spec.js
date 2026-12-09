/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import Device from '../../../components/Device.vue'
import Nextcloud from '../../../mixins/Nextcloud.js'

describe('Device', () => {
	let pinia

	beforeEach(() => {
		pinia = createPinia()
		setActivePinia(pinia)
	})

	const mountDevice = (props) => mount(Device, {
		global: {
			plugins: [pinia],
			mixins: [Nextcloud],
		},
		props,
	})

	it('shows the creation date only if known', () => {
		expect(mountDevice({ entityId: 1, name: 'a', createdAt: 1700000000 }).text()).to.have.string('Added {date}')
		expect(mountDevice({ entityId: 1, name: 'a' }).text()).to.not.have.string('Added')
	})

	it('reflects the active state in the switch', () => {
		expect(mountDevice({ entityId: 1, name: 'a', active: true }).find('input[role="switch"]').element.checked).to.equal(true)
		expect(mountDevice({ entityId: 1, name: 'a', active: false }).find('input[role="switch"]').element.checked).to.equal(false)
	})

	it('has a labelled delete button', () => {
		const device = mountDevice({ entityId: 1, name: 'a' })

		expect(device.find('button[aria-label="Delete {name}"]').exists()).to.equal(true)
	})

	it('reports a click on the delete button', async () => {
		const device = mountDevice({ entityId: 1, name: 'a' })

		await device.find('button[aria-label="Delete {name}"]').trigger('click')

		expect(device.emitted('delete')).to.have.length(1)
	})
})
