<!--
  - SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { confirmPassword } from '@nextcloud/password-confirmation'
import { NcDialog, NcFormBox, NcFormBoxButton, NcLoadingIcon, NcNoteCard, NcTextField } from '@nextcloud/vue'
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import Device from './Device.vue'
import { RegistrationSteps, useRegistration } from '../composables/useRegistration.js'
import logger from '../logger.js'
import { useMainStore } from '../store.js'

defineProps({
	httpWarning: Boolean,
})

const mainStore = useMainStore()
const { name, step, errorMessage, start, submit } = useRegistration(focusAddButton)
const root = useTemplateRef('root')
const addButton = useTemplateRef('addButton')
const nameField = useTemplateRef('nameField')
const namingForm = useTemplateRef('namingForm')

const notSupported = typeof (PublicKeyCredential) === 'undefined'
const allDeactivated = computed(() => mainStore.devices.length > 0 && mainStore.devices.every((device) => !device.active))
const busy = computed(() => step.value === RegistrationSteps.REGISTRATION || step.value === RegistrationSteps.PERSIST)
const namingError = computed(() => step.value === RegistrationSteps.NAMING ? errorMessage.value : null)

// The field is disabled while saving, so focus has to be put back after a failed save too
watch(step, async (value) => {
	if (value === RegistrationSteps.NAMING) {
		await nextTick()
		nameField.value.focus()
	}
})

/**
 * Move focus to the add row
 */
async function focusAddButton() {
	await nextTick()
	addButton.value.$el.querySelector('button').focus()
}

const deviceRows = {}
/**
 * @param {number} entityId the device the row shows
 * @param {object|null} row the mounted row, or null once unmounted
 */
function setDeviceRow(entityId, row) {
	deviceRows[entityId] = row
}

/**
 * @param {object} device the device to name
 */
function deviceName(device) {
	return device.name || t('twofactor_webauthn', 'Unnamed device')
}

const confirmingDelete = ref(null)
let deletedIndex = null
const deleteButtons = [
	{ label: t('twofactor_webauthn', 'Cancel') },
	{ label: t('twofactor_webauthn', 'Delete'), variant: 'error', callback: () => onDelete(confirmingDelete.value.entityId) },
]

/**
 * Close the confirmation and move focus once the dialog has unmounted, as its
 * focus trap would otherwise send focus back to the removed trash button
 */
async function closeConfirmation() {
	const { entityId } = confirmingDelete.value
	const index = deletedIndex
	confirmingDelete.value = null
	deletedIndex = null
	await nextTick()

	if (index === null) {
		deviceRows[entityId]?.focusDelete()
		return
	}
	const nextSwitch = root.value.querySelectorAll('input[role="switch"]')[index]
	if (nextSwitch) {
		nextSwitch.focus()
	} else {
		focusAddButton()
	}
}

/**
 * Delete a device
 *
 * @param {number} entityId the device to delete
 */
async function onDelete(entityId) {
	const index = mainStore.devices.findIndex((device) => device.entityId === entityId)
	try {
		await confirmPassword()
		await mainStore.removeDevice(entityId)
	} catch (error) {
		logger.error('Could not delete device', { error })
		return
	}
	deletedIndex = index
}

/**
 * Escape saves too, as the authenticator already holds the credential
 *
 * @param {KeyboardEvent} event the keydown event
 */
function onNameEscape(event) {
	if (!event.isComposing) {
		submit()
	}
}
</script>

<template>
	<div ref="root" class="settings">
		<NcFormBox>
			<NcFormBoxButton
				ref="addButton"
				:label="t('twofactor_webauthn', 'Add passkey or security key')"
				:description="step === RegistrationSteps.REGISTRATION ? t('twofactor_webauthn', 'Confirm with your passkey or security key') : undefined"
				@click="start">
				<template #icon>
					<NcLoadingIcon v-if="busy" />
					<Plus v-else :size="20" />
				</template>
			</NcFormBoxButton>

			<form
				v-if="step >= RegistrationSteps.NAMING"
				ref="namingForm"
				@submit.prevent="submit">
				<NcTextField
					ref="nameField"
					v-model="name"
					:label="t('twofactor_webauthn', 'Device name')"
					:disabled="step === RegistrationSteps.PERSIST"
					:error="!!namingError"
					:helperText="namingError ?? ''"
					showTrailingButton
					trailingButtonIcon="arrowEnd"
					:trailingButtonLabel="t('twofactor_webauthn', 'Add')"
					@keydown.esc="onNameEscape"
					@trailingButtonClick="namingForm.requestSubmit()" />
			</form>

			<Device
				v-for="device in mainStore.devices"
				:key="device.entityId"
				:ref="(row) => setDeviceRow(device.entityId, row)"
				:entityId="device.entityId"
				:name="deviceName(device)"
				:active="device.active"
				:createdAt="device.createdAt"
				@delete="confirmingDelete = device" />
		</NcFormBox>

		<!-- Outside the form box, whose context would give the dialog buttons the row radius -->
		<NcDialog
			v-if="confirmingDelete"
			open
			:name="t('twofactor_webauthn', 'Delete {name}?', { name: deviceName(confirmingDelete) })"
			:message="t('twofactor_webauthn', 'You will no longer be able to use it as a second factor.')"
			:buttons="deleteButtons"
			@update:open="closeConfirmation" />

		<NcNoteCard v-if="errorMessage && !namingError" type="error">
			{{ errorMessage }}
		</NcNoteCard>
		<NcNoteCard v-if="allDeactivated" type="info">
			{{ t('twofactor_webauthn', 'All security keys are deactivated.') }}
		</NcNoteCard>
		<NcNoteCard v-if="notSupported" type="warning">
			{{ t('twofactor_webauthn', 'Your browser does not support WebAuthn.') }}
		</NcNoteCard>
		<NcNoteCard v-if="httpWarning" type="warning">
			{{ t('twofactor_webauthn', 'You are accessing this site via an insecure connection. Browsers might therefore refuse the WebAuthn authentication.') }}
		</NcNoteCard>
	</div>
</template>

<style scoped>
.settings {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
}
</style>
