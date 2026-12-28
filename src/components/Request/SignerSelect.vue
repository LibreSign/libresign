<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div id="account-or-email">
		<NcSelect
			ref="select"
			:key="participantRole"
			:model-value="selectedSigner"
			input-id="account-or-email-input"
			class="account-or-email__input"
			:loading="loading"
			:filterable="false"
			label="displayName"
			:get-option-key="getOptionKey"
			:input-label="searchLabel"
			:helper-text="haveError ? mandatoryErrorText : ''"
			:error="haveError"
			:aria-label-combobox="selectPlaceholder"
			:placeholder="selectPlaceholder"
			:options="options"
			@search="asyncFind"
			@update:modelValue="onSelectedSignerChange">
			<template #option="slotProps">
				<div class="account-or-email__option">
					<NcAvatar
						:display-name="getOptionLabel(slotProps)"
						:size="28"
						:is-no-user="true" />
					<div class="account-or-email__option__text">
						<div class="account-or-email__option__title">
							{{ getOptionLabel(slotProps) }}
						</div>
						<div
							v-if="getOptionSubname(slotProps)"
							class="account-or-email__option__subtitle">
							{{ getOptionSubname(slotProps) }}
						</div>
					</div>
					<NcIconSvgWrapper
						v-if="getOptionIcon(slotProps)"
						class="account-or-email__option__type"
						:svg="getOptionIcon(slotProps)"
						:size="18" />
				</div>
			</template>
			<template #no-options="{ search }">
				<!-- TRANSLATORS Placeholder message in signer search before a query has been typed. -->
				{{ search ? noResultText : t('libresign', 'No recommendations. Start typing.') }}
			</template>
		</NcSelect>
		<div v-if="canUseMyAccount && !selectedSigner" class="account-or-email__self">
			<NcButton
				variant="tertiary-no-background"
				size="small"
				@click="useMyAccount">
				<!-- TRANSLATORS Current account shortcut for the regular signer selection form. -->
				{{ t('libresign', 'Use my account') }}
			</NcButton>
		</div>
	</div>
</template>

<script setup lang="ts">
import type { IdentifyAccountRecord } from '../../types/index.ts'
import type { ParticipantRole } from '../../utils/participantRole.ts'

import svgAccount from '@mdi/svg/svg/account.svg?raw'
import svgEmail from '@mdi/svg/svg/email.svg?raw'
import svgSms from '@mdi/svg/svg/message-processing.svg?raw'
import svgWhatsapp from '@mdi/svg/svg/whatsapp.svg?raw'
import svgXmpp from '@mdi/svg/svg/xmpp.svg?raw'
import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import debounce from 'debounce'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import svgSignal from '../../../img/logo-signal-app.svg?raw'
import svgTelegram from '../../../img/logo-telegram-app.svg?raw'
import { PARTICIPANT_ROLE } from '../../utils/participantRole.ts'
defineOptions({
	name: 'SignerSelect',
})

const props = withDefaults(defineProps<{
	method?: string
	placeholder?: string
	participantRole?: ParticipantRole
	allowSelf?: boolean
}>(), {
	method: 'all',
	// TRANSLATORS Default placeholder for the signer-name input field.
	placeholder: t('libresign', 'Name'),
	participantRole: PARTICIPANT_ROLE.SIGNER,
	allowSelf: false,
})

const emit = defineEmits<{
	(event: 'update:signer', signer: IdentifyAccountRecord | null): void
}>()

const iconMap = {
	svgAccount,
	svgEmail,
	svgSignal,
	svgSms,
	svgTelegram,
	svgWhatsapp,
	svgXmpp,
}

type IconKey = keyof typeof iconMap
type IconName = NonNullable<IdentifyAccountRecord['iconName']>
type OptionSlotProps = {
	option: IdentifyAccountRecord
}
type OptionPayload = IdentifyAccountRecord | OptionSlotProps | undefined

const select = ref<{ $el?: HTMLElement } | null>(null)
const loading = ref(false)
const options = ref<IdentifyAccountRecord[]>([])
const selectedSigner = ref<IdentifyAccountRecord | null>(null)
const haveError = ref(false)
const activeRequestId = ref(0)

const isObserver = computed(() => props.participantRole === PARTICIPANT_ROLE.OBSERVER)
const searchLabel = computed(() => isObserver.value
	// TRANSLATORS Label for the observer search field in the add-participant modal.
	? t('libresign', 'Search observer')
	// TRANSLATORS Label for the signer search field in the add-participant modal.
	: t('libresign', 'Search signer'))
const selectPlaceholder = computed(() => isObserver.value ? searchLabel.value : props.placeholder)

const canUseMyAccount = computed(() => props.allowSelf
	&& props.method === 'account'
	&& !isObserver.value
	&& Boolean(getCurrentUser()?.uid))

function useMyAccount() {
	if (!canUseMyAccount.value || selectedSigner.value) {
		return
	}
	const user = getCurrentUser()
	if (!user?.uid) {
		return
	}
	onSelectedSignerChange({
		identify: user.uid,
		method: 'account',
		displayName: user.displayName || user.uid,
		// TRANSLATORS Short label identifying the currently logged-in account.
		subname: t('libresign', 'Your account'),
		isNoUser: false,
		shareType: 0,
		iconName: 'account',
	})
}

const mandatoryErrorText = computed(() => isObserver.value
	// TRANSLATORS Validation error when no observer was selected.
	? t('libresign', 'Observer is mandatory')
	// TRANSLATORS Validation error when no signer was selected.
	: t('libresign', 'Signer is mandatory'))

const noResultText = computed(() => {
	if (loading.value) {
		// TRANSLATORS Status displayed while searching for signers or observers.
		return t('libresign', 'Searching …')
	}

	return isObserver.value
		// TRANSLATORS Empty-state message when observer search returns no matches.
		? t('libresign', 'No observers.')
		// TRANSLATORS Empty-state message when signer search returns no matches.
		: t('libresign', 'No signers.')
})

function handleMethodChange() {
	options.value = []
	selectedSigner.value = null
	haveError.value = false
	loading.value = false
}

watch(() => props.method, () => {
	handleMethodChange()
})

function injectIcons(items: IdentifyAccountRecord[]): IdentifyAccountRecord[] {
	return items.map((item) => {
		const { iconName: currentIconName, ...itemWithoutIconName } = item
		const iconName = getIconName(currentIconName)
		return {
			...itemWithoutIconName,
			...(iconName ? { iconName } : {}),
		}
	})
}

function getOptionKey(option: IdentifyAccountRecord) {
	return option.identify
}

function onSelectedSignerChange(selected: IdentifyAccountRecord | null) {
	selectedSigner.value = selected
	haveError.value = selected === null
	emit('update:signer', selected)
}

function toIconKey(iconName?: string): IconKey | undefined {
	if (typeof iconName !== 'string' || iconName.length === 0) {
		return undefined
	}

	const iconKey = `svg${iconName.charAt(0).toUpperCase()}${iconName.slice(1)}` as IconKey
	return iconKey in iconMap ? iconKey : undefined
}

function getIconName(iconName?: string): IconName | undefined {
	return toIconKey(iconName) ? iconName as IconName : undefined
}

function isOptionSlotProps(slotProps: OptionPayload): slotProps is OptionSlotProps {
	return typeof slotProps === 'object' && slotProps !== null && 'option' in slotProps
}

function getOption(slotProps?: OptionPayload): IdentifyAccountRecord | undefined {
	if (isOptionSlotProps(slotProps)) {
		return slotProps.option
	}
	if (typeof slotProps === 'object' && slotProps !== null && 'identify' in slotProps) {
		return slotProps as IdentifyAccountRecord
	}
	return undefined
}

function getOptionLabel(slotProps?: OptionPayload) {
	const option = getOption(slotProps)
	return option?.displayName || option?.identify || option?.subname || ''
}

function getOptionSubname(slotProps?: OptionPayload) {
	const option = getOption(slotProps)
	if (!option?.subname || option.subname === option.displayName) {
		return ''
	}
	return option.subname
}

function getOptionIcon(slotProps?: OptionPayload) {
	const iconKey = toIconKey(getOption(slotProps)?.iconName)
	return iconKey ? iconMap[iconKey] : ''
}

async function _asyncFind(search: string) {
	search = search.trim()
	if (!search) {
		options.value = []
		loading.value = false
		return
	}

	const requestId = ++activeRequestId.value
	loading.value = true
	try {
		const response = await axios.get(generateOcsUrl('/apps/libresign/api/v1/identify-account/search'), {
			params: {
				search,
				method: props.method,
			},
		})
		if (requestId !== activeRequestId.value) {
			return
		}
		options.value = injectIcons(response.data.ocs.data as IdentifyAccountRecord[])
	} catch {
		if (requestId === activeRequestId.value) {
			haveError.value = true
		}
	} finally {
		if (requestId === activeRequestId.value) {
			loading.value = false
		}
	}
}

const asyncFind = debounce((search: string) => {
	void _asyncFind(search)
}, 500)

function focusInput() {
	if (selectedSigner.value) {
		return
	}
	nextTick(() => {
		const inputElement = select.value?.$el?.querySelector('input') as HTMLInputElement | null
		inputElement?.focus()
	})
}

onMounted(() => {
	focusInput()
})

defineExpose({
	loading,
	options,
	canUseMyAccount,
	useMyAccount,
	selectedSigner,
	haveError,
	activeRequestId,
	noResultText,
	searchLabel,
	selectPlaceholder,
	mandatoryErrorText,
	handleMethodChange,
	injectIcons,
	onSelectedSignerChange,
	getOptionKey,
	getOption,
	getOptionLabel,
	getOptionSubname,
	getOptionIcon,
	_asyncFind,
	asyncFind,
	focusInput,
})
</script>

<style lang="scss" scoped>
.account-or-email {
	display: flex;
	flex-direction: column;
	margin-bottom: 4px;
	label[for="sharing-search-input"] {
		margin-bottom: 2px;
	}
	&__self {
		display: flex;
		justify-content: flex-end;
	}
	&__input {
		width: 100%;
		margin: 10px 0;
	}
	input {
		grid-area: 1 / 1;
		width: 100%;
		position: relative;
	}
	&__option {
		display: flex;
		align-items: center;
		gap: 8px;
		width: 100%;

		&__text {
			display: flex;
			flex-direction: column;
			min-width: 0;
			flex: 1;
		}

		&__title,
		&__subtitle {
			overflow: hidden;
			text-overflow: ellipsis;
			white-space: nowrap;
		}

		&__subtitle {
			opacity: 0.7;
			font-size: 12px;
		}

		&__type {
			flex-shrink: 0;
			opacity: 0.8;
		}
	}
}
</style>
