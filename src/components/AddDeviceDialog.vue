<!--
  - SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import { NcButton, NcLoadingIcon, NcNoteCard, NcTextField } from '@nextcloud/vue'
import { RegistrationSteps, useRegistration } from '../composables/useRegistration.js'

defineProps({
	httpWarning: Boolean,
})

const emit = defineEmits(['add'])

const { name, step, errorMessage, start, submit } = useRegistration(() => emit('add'))
</script>

<template>
	<div>
		<div v-if="step === RegistrationSteps.READY">
			<NcButton @click="start">
				{{ t('twofactor_webauthn', 'Add security key') }}
			</NcButton>
		</div>

		<div v-else-if="step === RegistrationSteps.REGISTRATION" class="status">
			<NcLoadingIcon />
			{{ t('twofactor_webauthn', 'Confirm with your passkey or security key') }}
		</div>

		<form
			v-else-if="step === RegistrationSteps.NAMING"
			class="status"
			@submit.prevent="submit">
			<NcTextField
				v-model="name"
				required
				:label="t('twofactor_webauthn', 'Name your security key')" />
			<NcButton
				type="submit"
				:disabled="!name.length">
				{{ t('twofactor_webauthn', 'Add') }}
			</NcButton>
		</form>

		<div v-else-if="step === RegistrationSteps.PERSIST" class="status">
			<NcLoadingIcon />
			{{ t('twofactor_webauthn', 'Adding your security key …') }}
		</div>

		<div v-else>
			Invalid registration step. This should not have happened.
		</div>

		<NcNoteCard v-if="errorMessage" type="error">
			{{ errorMessage }}
		</NcNoteCard>
	</div>
</template>

<style scoped>
.status {
	display: flex;
	align-items: center;
	gap: calc(2 * var(--default-grid-baseline));
	min-height: var(--default-clickable-area);
}
</style>
