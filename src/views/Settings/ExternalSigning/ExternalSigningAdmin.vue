<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section
		v-if="visible || discoveryError"
		class="external-signing-admin"
		:class="{ 'external-signing-admin--compact': layout === 'compact', 'external-signing-admin--embedded': embedded }"
		:aria-labelledby="embedded ? undefined : 'external-signing-admin-title'"
		:aria-label="embedded ? t('libresign', 'Digital signature services') : undefined"
		data-cy="external-signing-admin">
		<div v-if="discoveryError">
			<p role="alert">
				{{ t('libresign', 'Signing service settings are not available right now.') }}
			</p>
			<NcButton variant="secondary" :disabled="discovering" @click="discover">
				{{ t('libresign', 'Retry') }}
			</NcButton>
		</div>
		<div v-if="visible" class="external-signing-admin__entry">
			<div v-if="!embedded" class="external-signing-admin__details">
				<h3 id="external-signing-admin-title">
					{{ t('libresign', 'Digital signature services') }}
				</h3>
				<p>{{ t('libresign', 'Choose which digital signature services are available in this instance.') }}</p>
				<p
					v-if="!adapter"
					id="external-signing-admin-unavailable"
					class="external-signing-admin__status"
					role="status">
					{{ t('libresign', 'Signing service settings are not available right now.') }}
				</p>
			</div>
			<div class="external-signing-admin__footer">
				<NcButton
					variant="secondary"
					:disabled="!adapter"
					:aria-describedby="!adapter ? 'external-signing-admin-unavailable' : undefined"
					@click="dialogOpen = true">
					{{ t('libresign', 'Manage signing services') }}
				</NcButton>
			</div>
		</div>
		<NcDialog
			v-if="adapter && dialogOpen"
			v-model:open="dialogOpen"
			:no-close="busy"
			:name="t('libresign', 'Digital signature services')"
			size="normal"
			@closing="closeDialog">
			<div class="external-signing-admin__dialog">
				<p v-if="loading" role="status">
					{{ t('libresign', 'Loading signing services…') }}
				</p>
				<div v-else-if="loadError">
					<p v-if="changeSavedBeforeReloadFailed" role="status">
						{{ savedButNotRefreshedMessage }}
					</p>
					<p role="alert">
						{{ loadErrorMessage }}
					</p>
					<NcButton variant="secondary" @click="retryLoad">
						{{ t('libresign', 'Retry') }}
					</NcButton>
				</div>
				<template v-else>
					<p v-if="!instances.length" role="status">
						{{ t('libresign', 'No signing services have been added yet.') }}
					</p>
					<ul class="external-signing-admin__instances">
						<li v-for="instance in instances" :key="instance.id">
							<div>
								<strong>{{ instance.name }}</strong>
								<p>{{ driverById(instance.driverId)?.name ?? instance.driverId }} · {{ getInstanceStatusLabel(instance) }} · {{ getDriverStatusLabel(instance) }}</p>
							</div>
							<div class="external-signing-admin__actions">
								<NcActions :aria-label="getActionsLabel(instance)">
									<NcActionButton :close-after-click="true" :disabled="busy || formOpen || !isDriverInstalled(instance)" @click="edit(instance)">
										<template #icon>
											<NcIconSvgWrapper :path="mdiPencil" :size="20" />
										</template>
										{{ t('libresign', 'Edit') }}
									</NcActionButton>
									<NcActionButton :close-after-click="true" :disabled="busy || formOpen || !isDriverInstalled(instance) || (!instance.enabled && !isDriverAvailable(instance))" @click="toggle(instance)">
										<template #icon>
											<NcIconSvgWrapper :path="instance.enabled ? mdiPowerOff : mdiPower" :size="20" />
										</template>
										{{ getToggleLabel(instance) }}
									</NcActionButton>
									<NcActionButton :close-after-click="true" :disabled="busy || formOpen" @click="requestRemoval(instance)">
										<template #icon>
											<NcIconSvgWrapper :path="mdiDelete" :size="20" />
										</template>
										{{ t('libresign', 'Remove') }}
									</NcActionButton>
								</NcActions>
							</div>
						</li>
					</ul>
					<div
						v-if="pendingRemoval"
						class="external-signing-admin__confirm"
						role="group"
						aria-labelledby="external-signing-remove-title">
						<p id="external-signing-remove-title">
							<!-- TRANSLATORS Confirmation prompt naming the exact external signing integration about to be removed. -->
							<strong>{{ t('libresign', 'Remove {name}?', { name: pendingRemoval.name }) }}</strong>
						</p>
						<p>{{ t('libresign', 'You cannot undo this action. Signatures already sent to this service are kept. Signers who have not signed yet will have to start again.') }}</p>
						<div class="external-signing-admin__confirm-actions">
							<NcButton variant="secondary" :disabled="busy" @click="pendingRemoval = null">
								{{ t('libresign', 'Keep service') }}
							</NcButton>
							<NcButton variant="error" :disabled="busy" @click="confirmRemoval">
								{{ t('libresign', 'Remove service') }}
							</NcButton>
						</div>
					</div>
					<p v-if="operationSuccess" role="status">
						{{ operationSuccess }}
					</p>
					<NcButton
						v-if="drivers.length && !creating && !selectedDriver"
						variant="primary"
						:disabled="busy"
						@click="beginCreate">
						{{ t('libresign', 'Add signing service') }}
					</NcButton>
					<template v-if="selectedDriver">
						<ExternalSigningIntegrationForm
							:key="selectedInstance ? `${selectedInstance.id}-${formGeneration}` : `new-${selectedDriver.id}`"
							:driver="selectedDriver"
							:existing="selectedInstance"
							:save="saveDraft"
							:locked="busy"
							@saved="onSaved"
							@uncertain="onUncertainSave"
							@conflict="onSaveConflict"
							@unavailable="onSaveUnavailable"
							@cancel="resetForm" />
					</template>
					<template v-else-if="creating">
						<label for="external-signing-driver">{{ t('libresign', 'Signing service type') }}</label>
						<select id="external-signing-driver" v-model="selectedDriverId">
							<option value="">
								{{ t('libresign', 'Choose a signing service') }}
							</option>
							<option
								v-for="driver in drivers"
								:key="driver.id"
								:value="driver.id">
								{{ getDriverOptionLabel(driver) }}
							</option>
						</select>
						<NcButton variant="secondary" :disabled="busy" @click="resetForm">
							{{ t('libresign', 'Cancel') }}
						</NcButton>
					</template>
				</template>
				<p v-if="operationError" role="alert">
					{{ operationError }}
				</p>
				<a href="https://docs.libresign.coop/main/admin_manual/" target="_blank" rel="noopener noreferrer">
					{{ t('libresign', 'Administration documentation') }}
				</a>
			</div>
		</NcDialog>
	</section>
</template>

<script setup lang="ts">
import type { ExternalSigningAdminAdapter, ExternalSigningDraft, ExternalSigningDriver, ExternalSigningInstance } from '../../../services/externalSigningAdmin.ts'

import { mdiDelete, mdiPencil, mdiPower, mdiPowerOff } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import ExternalSigningIntegrationForm from './ExternalSigningIntegrationForm.vue'
import { ExternalSigningAdminError, isExternalSigningMutationOutcomeUnknown } from '../../../services/externalSigningAdminOcs.ts'
import { administrationErrorMessage } from './administrationErrorMessage.ts'
import { useExternalSigningDiscovery } from './useExternalSigningDiscovery.ts'

const props = defineProps<{ adapter?: ExternalSigningAdminAdapter, catalogLoader?: () => Promise<ExternalSigningDriver[]>, layout?: 'cards' | 'compact', embedded?: boolean }>()
const { drivers, visible, discoveryError, discovering, discover } = useExternalSigningDiscovery(props.catalogLoader)
const dialogOpen = ref(false)
const instances = ref<ExternalSigningInstance[]>([])
const loading = ref(false)
const loadError = ref(false)
const loadErrorMessage = ref('')
const changeSavedBeforeReloadFailed = ref(false)
// TRANSLATORS The mutation succeeded but the refreshed list could not be retrieved; the reason is shown below.
const savedButNotRefreshedMessage = t('libresign', 'The change was saved, but the service list could not be refreshed.')
const busy = ref(false)
const operationError = ref('')
const operationSuccess = ref('')
const selectedDriverId = ref('')
const selectedInstance = ref<ExternalSigningInstance | undefined>()
const creating = ref(false)
const pendingRemoval = ref<ExternalSigningInstance | null>(null)
let loadGeneration = 0
let editGeneration = 0
let latestVersionNoticePending = false
const formGeneration = ref(0)
const selectedDriver = computed(() => driverById(selectedDriverId.value))
const formOpen = computed(() => Boolean(selectedDriver.value) || creating.value)

function getDriverOptionLabel(driver: ExternalSigningDriver): string {
	if (driver.available) {
		return driver.name
	}
	// TRANSLATORS Option for a signing service type that cannot be used right now. {name} is the service type name.
	return t('libresign', '{name} (unavailable)', { name: driver.name })
}
function driverById(id: string) {
	return drivers.value.find((driver) => driver.id === id)
}
function isDriverInstalled(instance: ExternalSigningInstance): boolean {
	return Boolean(driverById(instance.driverId))
}
function isDriverAvailable(instance: ExternalSigningInstance): boolean {
	return instance.driverAvailable ?? driverById(instance.driverId)?.available ?? false
}
function getDriverStatusLabel(instance: ExternalSigningInstance): string {
	if (!isDriverInstalled(instance)) {
		// TRANSLATORS The signing driver of this service was uninstalled; the server can only delete the service.
		return t('libresign', 'Connector no longer installed. The service can only be removed.')
	}
	if (isDriverAvailable(instance)) {
		// TRANSLATORS The installed signing driver can be used for signing.
		return t('libresign', 'Connector installed')
	}
	// TRANSLATORS The installed signing driver is not operational.
	return t('libresign', 'Connector unavailable')
}
function getInstanceStatusLabel(instance: ExternalSigningInstance): string {
	if (instance.enabled) {
		// TRANSLATORS Status of an administratively enabled signing integration.
		return t('libresign', 'Enabled')
	}
	// TRANSLATORS Status of an administratively disabled signing integration.
	return t('libresign', 'Disabled')
}
function getActionsLabel(instance: ExternalSigningInstance): string {
	// TRANSLATORS Label for the actions menu of a configured external signing integration.
	return t('libresign', 'Actions for {name}', { name: instance.name })
}
function getToggleLabel(instance: ExternalSigningInstance): string {
	if (instance.enabled) {
		// TRANSLATORS Action label that disables an external signing integration.
		return t('libresign', 'Disable')
	}
	// TRANSLATORS Action label that enables an external signing integration.
	return t('libresign', 'Enable')
}
function resetForm() {
	selectedInstance.value = undefined
	selectedDriverId.value = ''
	creating.value = false
	latestVersionNoticePending = false
}
function beginCreate() {
	resetForm()
	pendingRemoval.value = null
	operationError.value = ''
	operationSuccess.value = ''
	creating.value = true
	if (drivers.value.length === 1) {
		selectedDriverId.value = drivers.value[0].id
	}
}
function closeDialog() {
	if (!busy.value) {
		dialogOpen.value = false
		loadGeneration++
		editGeneration++
		pendingRemoval.value = null
		operationError.value = ''
		operationSuccess.value = ''
		resetForm()
	}
}
function openForm(detail: ExternalSigningInstance, generation: number) {
	selectedInstance.value = detail
	formGeneration.value = generation
	selectedDriverId.value = detail.driverId
	creating.value = false
}
async function edit(instance: ExternalSigningInstance) {
	if (!props.adapter || busy.value) {
		return
	}
	const current = ++editGeneration
	busy.value = true
	pendingRemoval.value = null
	operationError.value = ''
	operationSuccess.value = ''
	try {
		const detail = props.adapter.get ? await props.adapter.get(instance) : instance
		if (current === editGeneration && dialogOpen.value) {
			openForm(detail, current)
		}
	} catch (error) {
		if (current === editGeneration && dialogOpen.value) {
			operationError.value = administrationErrorMessage(error)
			if (isStaleListError(error)) {
				await load()
			}
		}
	} finally {
		if (current === editGeneration) {
			busy.value = false
		}
	}
}
async function load(): Promise<boolean> {
	if (!props.adapter) {
		return false
	}
	const current = ++loadGeneration
	loading.value = true
	loadError.value = false
	loadErrorMessage.value = ''
	changeSavedBeforeReloadFailed.value = false
	try {
		const result = await props.adapter.list()
		if (current !== loadGeneration || !dialogOpen.value) {
			return false
		}
		instances.value = result
		return true
	} catch (error) {
		if (current === loadGeneration && dialogOpen.value) {
			loadError.value = true
			loadErrorMessage.value = administrationErrorMessage(error)
		}
		return false
	} finally {
		if (current === loadGeneration) {
			loading.value = false
		}
	}
}
async function retryLoad() {
	const reloaded = await load()
	if (reloaded && latestVersionNoticePending) {
		showLatestVersionNotice()
	}
}
function showLatestVersionNotice() {
	latestVersionNoticePending = false
	// TRANSLATORS Another administrator changed the signing service while it was being edited; the form now shows their version.
	operationError.value = t('libresign', 'Another administrator changed this service. The latest version was loaded. Review it and save again.')
}
function handleReloadResult(reloaded: boolean, savedMessage: string) {
	if (reloaded) {
		operationSuccess.value = savedMessage
	} else if (dialogOpen.value) {
		changeSavedBeforeReloadFailed.value = true
	}
}
function isStaleListError(error: unknown): boolean {
	return error instanceof ExternalSigningAdminError && (error.status === 404 || error.status === 409)
}
async function saveDraft(draft: ExternalSigningDraft): Promise<ExternalSigningInstance> {
	busy.value = true
	try {
		return await props.adapter!.save(draft)
	} finally {
		busy.value = false
	}
}
async function onSaveUnavailable() {
	resetForm()
	operationError.value = administrationErrorMessage(new ExternalSigningAdminError(404))
	busy.value = true
	await load()
	busy.value = false
}
async function onSaveConflict() {
	const conflicted = selectedInstance.value
	const conflictMessage = administrationErrorMessage(new ExternalSigningAdminError(409))
	if (!conflicted || !props.adapter?.get) {
		operationError.value = conflictMessage
		return
	}
	busy.value = true
	let latest: ExternalSigningInstance
	try {
		latest = await props.adapter.get(conflicted)
	} catch (error) {
		operationError.value = administrationErrorMessage(error)
		if (isStaleListError(error)) {
			resetForm()
			await load()
		}
		return
	} finally {
		busy.value = false
	}
	if (!dialogOpen.value || selectedInstance.value !== conflicted) {
		return
	}
	if (latest.revision === conflicted.revision) {
		operationError.value = conflictMessage
		return
	}
	busy.value = true
	const reloaded = await load()
	busy.value = false
	if (!dialogOpen.value || selectedInstance.value !== conflicted) {
		return
	}
	openForm(latest, ++editGeneration)
	if (reloaded) {
		showLatestVersionNotice()
	} else {
		latestVersionNoticePending = true
	}
}
async function onSaved() {
	operationError.value = ''
	resetForm()
	const reloaded = await load()
	// TRANSLATORS Status after an external signing integration was saved on the server.
	handleReloadResult(reloaded, t('libresign', 'Signing service saved.'))
}
async function reconcileUncertainMutation() {
	resetForm()
	pendingRemoval.value = null
	operationSuccess.value = ''
	// TRANSLATORS A signing service mutation may have succeeded although its response could not be verified.
	operationError.value = t('libresign', 'The change could not be confirmed. Check the service list before trying again.')
	await load()
}
async function onUncertainSave() {
	busy.value = true
	try {
		await reconcileUncertainMutation()
	} finally {
		busy.value = false
	}
}
async function mutate(action: () => Promise<unknown>) {
	if (busy.value) {
		return
	}
	busy.value = true
	pendingRemoval.value = null
	operationError.value = ''
	operationSuccess.value = ''
	try {
		await action()
		const reloaded = await load()
		// TRANSLATORS Status after an external signing integration's administrative state changed.
		handleReloadResult(reloaded, t('libresign', 'Signing service updated.'))
	} catch (error) {
		if (isExternalSigningMutationOutcomeUnknown(error)) {
			await reconcileUncertainMutation()
		} else {
			operationError.value = administrationErrorMessage(error)
			if (isStaleListError(error)) {
				await load()
			}
		}
	} finally {
		busy.value = false
	}
}
function toggle(instance: ExternalSigningInstance) {
	void mutate(() => props.adapter!.setEnabled(instance, !instance.enabled))
}
function requestRemoval(instance: ExternalSigningInstance) {
	if (busy.value) {
		return
	}
	pendingRemoval.value = instance
	operationError.value = ''
	operationSuccess.value = ''
}
function confirmRemoval() {
	const target = pendingRemoval.value
	if (!target) {
		return
	}
	void mutate(() => props.adapter!.remove(target))
}
watch(dialogOpen, (isOpen) => {
	if (isOpen) {
		void load()
	}
})

void discover()
</script>

<style scoped lang="scss">
.external-signing-admin {
	min-width: 0;
	min-height: 240px;
	padding: 1.25rem;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
	text-align: start;

	&--embedded {
		min-height: 0;
		padding: 0;
		border: 0;
		border-radius: 0;
		background: transparent;

		.external-signing-admin__footer {
			margin-top: 0;
		}
	}

	&--compact {
		min-height: 0;
		padding: 0.9rem 1rem;
		border-radius: var(--border-radius-large);
		background: var(--color-main-background);

		.external-signing-admin__entry {
			flex-direction: row;
			align-items: center;
		}

		.external-signing-admin__footer {
			flex-shrink: 0;
			margin-top: 0;
		}
	}

	&__entry {
		display: flex;
		flex-direction: column;
		justify-content: space-between;
		gap: 1rem;
		height: 100%;
	}

	&__details {
		min-width: 0;
		display: flex;
		flex-direction: column;
		gap: 0.65rem;

		h3,
		p {
			margin: 0;
		}
	}

	&__details h3 {
		font-size: 1.5rem;
		font-weight: 700;
		line-height: 1.35;
	}

	&__details p {
		color: var(--color-text-maxcontrast);
		line-height: 1.4;
		overflow-wrap: anywhere;
	}

	&__status {
		font-size: 0.9rem;
	}

	&__footer {
		margin-top: auto;
		display: flex;
		justify-content: flex-start;
	}

	&__dialog {
		box-sizing: border-box;
		width: 100%;
		min-width: 0;
		padding: 16px;
		display: grid;
		grid-template-columns: minmax(0, 1fr);
		gap: 12px;
		max-width: 100%;

		select {
			box-sizing: border-box;
			width: 100%;
			min-width: 0;
			max-width: 100%;
		}
	}

	&__instances {
		display: grid;
		gap: 8px;
		list-style: none;
		padding: 0;
		margin: 0;

		li {
			display: flex;
			justify-content: space-between;
			align-items: center;
			gap: 16px;
			padding: 16px;
			border: 1px solid var(--color-border);
			border-radius: var(--border-radius-large);

			> div:first-child {
				min-width: 0;
				overflow-wrap: anywhere;
			}

			p {
				color: var(--color-text-maxcontrast);
			}
		}
	}

	&__actions {
		display: flex;
		align-items: center;
		flex-shrink: 0;
	}

	&__confirm {
		padding: 12px;
		border: 1px solid var(--color-warning);
		border-radius: var(--border-radius-large);

		p {
			margin: 0 0 8px;
		}
	}

	&__confirm-actions {
		display: flex;
		flex-wrap: wrap;
		gap: 8px;
	}
}

@media (max-width: 960px) {
	.external-signing-admin--compact .external-signing-admin__entry {
		flex-direction: column;
		align-items: stretch;
	}
}

@media (max-width: 640px) {
	.external-signing-admin {
		padding: 1rem;

		&__instances li {
			align-items: stretch;
			flex-direction: column;
		}

		&__actions {
			align-self: flex-end;
		}
	}
}
</style>
