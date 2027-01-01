<!--
  - SPDX-FileCopyrightText: 2021 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="wrapper">
		<header>
			<div class="logo" />
		</header>
		<div class="create-account">
			<h2 class="create-account__headline">
				{{ t('libresign', 'Create account') }}
			</h2>
			<NcNoteCard type="info">
				{{ t('libresign', 'You need to create an account with the same email address you received the invitation from.') }}
			</NcNoteCard>
			<NcNoteCard v-if="errorMessage" type="error">
				{{ errorMessage }}
			</NcNoteCard>
			<fieldset class="create-account__fieldset">
				<NcTextField
					v-model="email"
					:label="t('libresign', 'Email')"
					autocapitalize="none"
					:spellchecking="false"
					autocomplete="off"
					:disabled="loading"
					:helper-text="emailError"
					:error="showErrorEmail"
					required>
					<NcIconSvgWrapper :path="mdiEmail" :size="20" />
				</NcTextField>
				<NcPasswordField
					v-model="password"
					:label="t('libresign', 'Password')"
					:spellchecking="false"
					autocapitalize="none"
					autocomplete="off"
					:disabled="loading"
					:helper-text="passwordError"
					:error="passwordError.length > 0"
					required />
				<NcPasswordField
					v-model="passwordConfirm"
					:label="t('libresign', 'Confirm password')"
					:spellchecking="false"
					autocapitalize="none"
					autocomplete="off"
					:disabled="loading"
					:helper-text="confirmPasswordError"
					:error="confirmPasswordError.length > 0"
					required />
				<NcButton
					:wide="true"
					:disabled="loading"
					@click="requestCode">
					<template #icon>
						<NcIconSvgWrapper :path="mdiEmail" :size="20" />
					</template>
					<!-- TRANSLATORS Button sends a one-time code to the email address that received the signature request. -->
					{{ t('libresign', 'Send verification code') }}
				</NcButton>
				<NcNoteCard v-if="codeMessage" type="success">
					{{ codeMessage }}
				</NcNoteCard>
				<NcTextField
					v-if="codeRequested"
					v-model="code"
					:label="codeFieldLabel"
					autocomplete="one-time-code"
					:spellchecking="false"
					:disabled="loading"
					required>
					<NcIconSvgWrapper :path="mdiFormTextboxPassword" :size="20" />
				</NcTextField>
				<NcButton
					:wide="true"
					variant="primary"
					:disabled="!canSave"
					@click="createAccount">
					<template #icon>
						<NcLoadingIcon v-if="loading" :size="20" />
						<NcIconSvgWrapper v-else :path="mdiChevronRight" :size="20" />
					</template>
					{{ t('libresign', 'Next') }}
				</NcButton>
			</fieldset>
		</div>
	</div>
</template>

<script setup lang="ts">
import {
	mdiChevronRight,
	mdiEmail,
	mdiFormTextboxPassword,
} from '@mdi/js'
import axios from '@nextcloud/axios'
import { showWarning } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { computed, getCurrentInstance, onBeforeMount, reactive, ref, toRefs } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextField from '@nextcloud/vue/components/NcTextField'

type RouteState = {
	params: {
		uuid?: string
	}
}

type RouterState = {
	resolve: (location: { name: string }) => { href: string }
}

defineOptions({
	name: 'CreateAccount',
})

const instance = getCurrentInstance()
const route = computed<RouteState>(() => (instance?.proxy?.$route as RouteState | undefined) ?? { params: {} })
const router = computed<RouterState | undefined>(() => instance?.proxy?.$router as RouterState | undefined)

const state = reactive({
	loading: false,
	email: '',
	password: '',
	passwordConfirm: '',
	code: '',
	codeRequested: false,
	codeMessage: '',
	message: loadState<string>('libresign', 'message', ''),
	errorMessage: '',
	enabledFeatures: [] as unknown[],
})

const {
	loading,
	email,
	password,
	passwordConfirm,
	code,
	codeRequested,
	codeMessage,
	errorMessage,
} = toRefs(state)

// TRANSLATORS Label of the input field for a numeric one-time verification code.
const codeFieldLabel = t('libresign', 'Enter your code')

const emailTouched = ref(false)
const passwordTouched = ref(false)
const passwordConfirmTouched = ref(false)

const isRequired = (value: string) => value.length > 0
const isEmailValid = (value: string) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)
const hasMinLength = (value: string, length: number) => value.length >= length

function createValidationField(source: typeof email, touched: typeof emailTouched, validators: Record<string, () => boolean>) {
	const requiredValidator = validators.required ?? (() => true)
	const emailValidator = validators.email ?? (() => true)
	const minLengthValidator = validators.minLength ?? (() => true)

	return {
		get $model() {
			return source.value
		},
		set $model(value: string) {
			source.value = value
		},
		async $touch() {
			touched.value = true
		},
		get $error() {
			return touched.value && [requiredValidator, emailValidator, minLengthValidator].some((validator) => !validator())
		},
		get required() {
			return {
				get $invalid() {
					return !requiredValidator()
				},
			}
		},
		get email() {
			return {
				get $invalid() {
					return !emailValidator()
				},
			}
		},
		get minLength() {
			return {
				get $invalid() {
					return !minLengthValidator()
				},
			}
		},
	}
}

const v$ = {
	email: createValidationField(email, emailTouched, {
		required: () => isRequired(email.value),
		email: () => isEmailValid(email.value),
	}),
	password: createValidationField(password, passwordTouched, {
		required: () => isRequired(password.value),
		minLength: () => hasMinLength(password.value, 4),
	}),
	passwordConfirm: createValidationField(passwordConfirm, passwordConfirmTouched, {
		required: () => isRequired(passwordConfirm.value),
		minLength: () => hasMinLength(passwordConfirm.value, 4),
	}),
}

const emailError = computed(() => {
	if (email.value) {
		if (v$.email.$error) {
			return t('libresign', 'This is not a valid email')
		}
	}
	return ''
})

const showErrorEmail = computed(() => emailError.value.length > 2)

const passwordError = computed(() => {
	if (state.password && state.passwordConfirm && state.password.length <= 4) {
		return t('libresign', 'Your password must be greater than 4 digits')
	}
	return ''
})

const confirmPasswordError = computed(() => {
	if (state.password && state.passwordConfirm && state.password !== state.passwordConfirm) {
		return t('libresign', 'Passwords does not match')
	}
	return ''
})

const canSave = computed(() => {
	return state.password.length > 0
		&& state.passwordConfirm.length > 0
		&& passwordError.value.length === 0
		&& confirmPasswordError.value.length === 0
		&& state.email.length > 0
		&& !showErrorEmail.value
		&& state.code.length > 0
		&& !state.loading
})

onBeforeMount(() => {
	if (state.message) {
		showWarning(state.message)
	}
})

function getMessage(error: unknown): string {
	const failure = error as { response?: { data?: { ocs?: { data?: { message?: string } } } } }
	return failure.response?.data?.ocs?.data?.message ?? ''
}

async function requestCode() {
	state.loading = true
	state.errorMessage = ''
	state.codeMessage = ''
	try {
		const { data } = await axios.post(generateOcsUrl('/apps/libresign/api/v1/account/create/{uuid}/code', {
			uuid: route.value.params.uuid ?? '',
		}))
		state.codeMessage = data.ocs.data.message
		state.codeRequested = true
	} catch (error: unknown) {
		// TRANSLATORS Error if the verification code cannot be sent to the email or phone contact.
		state.errorMessage = getMessage(error) || t('libresign', 'Unable to send verification code.')
	}
	state.loading = false
}

async function createAccount() {
	state.loading = true
	try {
		await axios.post(generateOcsUrl('/apps/libresign/api/v1/account/create/{uuid}', {
			uuid: route.value.params.uuid ?? '',
		}), {
			email: state.email,
			password: state.password,
			code: state.code.trim(),
		})
		if (!router.value) {
			return
		}
		const url = router.value.resolve({ name: 'SignPDF' })
		window.location.href = url.href
	} catch (error: unknown) {
		state.errorMessage = getMessage(error)
	}
	state.loading = false
}

defineExpose({
	v$,
	email,
	password,
	passwordConfirm,
	loading,
	code,
	codeRequested,
	errorMessage,
	emailError,
	showErrorEmail,
	passwordError,
	confirmPasswordError,
	canSave,
	requestCode,
	createAccount,
})
</script>

<style lang="scss">
body {
	display: flex;
	flex-direction: column;
	justify-content: center;
	align-items: center;
	.sign-external-page {
		width: unset !important;
		max-width: 700px !important;
		.app-content {
			background-color: unset !important;
			overflow: unset !important;
		}
	}
}
</style>

<style lang="scss" scoped>
.wrapper {
	max-width: 700px;
	margin-block: 10vh auto;

	header {
		text-align: center;
		.logo {
			height: 120px;
			background-image: var(--image-logo, url('../../img/logo-white.svg'));
			background-repeat: no-repeat;
			background-position: center;
			background-size: contain;
			position: relative;
			margin-bottom: 10px;
			width: 175px;
			display: inline-flex;
		}
	}
	.create-account & {
		--color-text-maxcontrast: var(--color-text-maxcontrast-background-blur, var(--color-main-text));
		color: var(--color-main-text);
		background-color: var(--color-main-background-blur);
		padding: 16px;
		border-radius: var(--border-radius-rounded);
		box-shadow: 0 0 10px var(--color-box-shadow);
		display: inline-block;
		backdrop-filter: var(--filter-background-blur);
		width: 320px;
		box-sizing: border-box;
	}
	.create-account {
		h2 {
			font-size: 20px;
			font-weight: bold;
		}
		&__headline{
			text-align: center;
			overflow-wrap: anywhere;
		}
		&__fieldset{
			width: 100%;
			display: flex;
			flex-direction: column;
			gap: .5rem;
		}
		.button-vue{
			margin-top: 0.5rem;
		}
	}
}
</style>
