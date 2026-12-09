/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { h } from 'vue'
import PersonalSettings from '../../../components/PersonalSettings.vue'
import Nextcloud from '../../../mixins/Nextcloud.js'
import { useMainStore } from '../../../store.js'

describe('PersonalSettings', () => {
	let pinia

	beforeEach(() => {
		pinia = createPinia()
		setActivePinia(pinia)
	})

	// Renders the `buttons` prop as real buttons. Like NcDialogButton, it closes only after the callback settled
	const NcDialogStub = {
		props: ['buttons', 'name'],
		emits: ['update:open'],
		setup(props, { emit }) {
			return () => h('div', { role: 'dialog', 'aria-label': props.name }, props.buttons.map((button) => h('button', {
				onClick: async () => {
					await button.callback?.()
					emit('update:open', false)
				},
			}, button.label)))
		},
	}

	const mountSettings = (props = {}) => mount(PersonalSettings, {
		attachTo: document.body,
		global: {
			plugins: [pinia],
			mixins: [Nextcloud],
			stubs: { NcDialog: NcDialogStub },
		},
		props,
	})

	it('shows the add button if no devices are configured', () => {
		const settings = mountSettings()

		const buttons = settings.findAll('button')
		expect(buttons).to.have.length(1)
		expect(buttons[0].text()).to.equal('Add passkey or security key')
	})

	it('shows a row per device', () => {
		useMainStore().$patch({
			devices: [
				{ entityId: 1, name: 'a', active: true },
				{ entityId: 2, name: 'b', active: true },
			],
		})

		const settings = mountSettings()

		const switches = settings.findAll('input[role="switch"]')
		expect(switches).to.have.length(2)
		expect(settings.find('button[aria-label="Delete {name}"]').exists()).to.equal(true)
		expect(settings.text()).to.not.contain('All security keys are deactivated.')
	})

	it('shows a hint if all devices are deactivated', () => {
		useMainStore().$patch({
			devices: [{ entityId: 1, name: 'a', active: false }],
		})

		const settings = mountSettings()

		expect(settings.text()).to.contain('All security keys are deactivated.')
	})

	it('shows a HTTP warning', () => {
		const settings = mountSettings({ httpWarning: true })

		expect(settings.text()).to.contain('You are accessing this site via an')
	})

	it('names devices without a name', () => {
		useMainStore().$patch({ devices: [{ entityId: 1, name: '', active: true }] })

		const settings = mountSettings()

		expect(settings.text()).to.have.string('Unnamed device')
	})

	it('asks for confirmation before deleting and keeps the device on cancel', async () => {
		const store = useMainStore()
		store.$patch({ devices: [{ entityId: 1, name: 'a', active: true }] })
		let removed = false
		store.removeDevice = async () => {
			removed = true
		}
		const settings = mountSettings()

		await settings.find('button[aria-label="Delete {name}"]').trigger('click')
		expect(settings.find('[role="dialog"]').attributes('aria-label')).to.equal('Delete {name}?')

		const cancelButton = settings.findAll('[role="dialog"] button').find((button) => button.text() === 'Cancel')
		await cancelButton.trigger('click')

		expect(removed).to.equal(false)
		expect(settings.find('[role="dialog"]').exists()).to.equal(false)
	})

	it('moves focus to the next row after deleting', async () => {
		const store = useMainStore()
		store.$patch({
			devices: [
				{ entityId: 1, name: 'a', active: true },
				{ entityId: 2, name: 'b', active: true },
			],
		})
		store.removeDevice = async (entityId) => {
			store.devices = store.devices.filter((device) => device.entityId !== entityId)
		}
		const settings = mountSettings()

		await settings.find('button[aria-label="Delete {name}"]').trigger('click')
		const deleteButton = settings.findAll('[role="dialog"] button').find((button) => button.text() === 'Delete')
		await deleteButton.trigger('click')
		await flushPromises()

		expect(settings.find('[role="dialog"]').exists()).to.equal(false)
		expect(document.activeElement).to.equal(settings.find('input[role="switch"]').element)
		settings.unmount()
	})
})
