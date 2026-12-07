<!--
  - SPDX-FileCopyrightText: 2022 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<script setup>
import moment from '@nextcloud/moment'
import { NcButton, NcFormBoxSwitch } from '@nextcloud/vue'
import { computed, useTemplateRef } from 'vue'
import TrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import logger from '../logger.js'
import { useMainStore } from '../store.js'

const props = defineProps({
	entityId: Number,
	/** Name shown on the row */
	name: String,
	active: Boolean,
	createdAt: {
		type: Number,
		default: undefined,
	},
})

defineEmits([
	/** The user clicked the delete button */
	'delete',
])

const mainStore = useMainStore()

const createdAtFormatted = computed(() => props.createdAt ? moment(props.createdAt * 1000).format('L') : undefined)

const deleteButton = useTemplateRef('deleteButton')
defineExpose({ focusDelete: () => deleteButton.value?.$el.focus() })

/**
 * Change the activation state
 *
 * @param {boolean} active new state
 */
async function changeActivation(active) {
	try {
		await mainStore.changeActivationState({
			entityId: props.entityId,
			active,
		})
	} catch (error) {
		logger.error('Could not change device state', { error })
	}
}
</script>

<template>
	<div class="device">
		<NcFormBoxSwitch
			class="device__switch"
			:modelValue="active"
			:label="name"
			:description="createdAtFormatted ? t('twofactor_webauthn', 'Added {date}', { date: createdAtFormatted }) : undefined"
			@update:modelValue="changeActivation" />
		<NcButton
			ref="deleteButton"
			class="device__delete"
			size="large"
			:aria-label="t('twofactor_webauthn', 'Delete {name}', { name })"
			@click="$emit('delete')">
			<template #icon>
				<TrashCanOutline :size="20" />
			</template>
		</NcButton>
	</div>
</template>

<style scoped>
.device {
	display: flex;
	gap: var(--default-grid-baseline);
}

.device__switch {
	flex: 1;
}

.device__delete {
	align-self: stretch;
}

/*
 * NcFormBox rounds its items by :first-child/:last-child, so inside this wrapper the
 * switch and the button would each look like the end of the group. Round only the
 * corners on the outside of the group. The doubled .device outranks NcFormBox's
 * equally !important rule. The add row always comes first, so only the last device
 * gets outer corners.
 */
.device.device > .device__switch.device__switch,
.device.device > .device__delete.device__delete {
	border-radius: var(--border-radius-small) !important;
}

.device.device:last-child > .device__switch.device__switch {
	border-end-start-radius: var(--border-radius-element) !important;
}

.device.device:last-child > .device__delete.device__delete {
	border-end-end-radius: var(--border-radius-element) !important;
}
</style>
