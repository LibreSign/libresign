<!--
  - SPDX-FileCopyrightText: 2026 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="ste">
		<section class="ste__metadata-policy">
			<NcCheckboxRadioSwitch
				type="switch"
				:model-value="draftCollectMetadataEnabled"
				@update:modelValue="onCollectMetadataToggle">
				<div>
					<!-- TRANSLATORS Toggle label that enables storing signer technical metadata (IP and user agent) in signature text. -->
					<strong>{{ t('libresign', 'Collect signer metadata') }}</strong>
				</div>
			</NcCheckboxRadioSwitch>
		</section>

		<SignatureTextTemplateSection
			:id="id"
			:render-mode="config.renderMode"
			:template="config.template"
			:display-mode-options="displayModeOptions"
			:available-variables="availableVariables"
			:show-reset-render-mode-button="showResetRenderModeButton"
			:show-reset-template-button="showResetTemplateButton"
			@update:render-mode="setDisplayMode"
			@update:template="(value) => { config.template = value }"
			@reset-render-mode="resetRenderModeToDefault"
			@reset-template="resetTemplateToDefault" />

		<SignatureTextDimensionsSection
			:id="id"
			:render-mode="config.renderMode"
			:template-font-size="config.templateFontSize"
			:signature-font-size="config.signatureFontSize"
			:signature-width="config.signatureWidth"
			:signature-height="config.signatureHeight"
			:show-reset-template-font-size-button="showResetTemplateFontSizeButton"
			:show-reset-signature-font-size-button="showResetSignatureFontSizeButton"
			:show-reset-width-button="showResetWidthButton"
			:show-reset-height-button="showResetHeightButton"
			@update:template-font-size="(value) => { config.templateFontSize = value }"
			@update:signature-font-size="(value) => { config.signatureFontSize = value }"
			@update:signature-width="(value) => { config.signatureWidth = value }"
			@update:signature-height="(value) => { config.signatureHeight = value }"
			@reset-template-font-size="resetTemplateFontSizeToDefault"
			@reset-signature-font-size="resetSignatureFontSizeToDefault"
			@reset-width="resetWidthToDefault"
			@reset-height="resetHeightToDefault" />

		<SignatureTextBackgroundSection
			:background-type="config.backgroundType"
			:background-options="backgroundOptions"
			:show-loading="showLoading"
			:error-message="errorMessage"
			@select-background="setBackgroundType"
			@reset-background="resetBackgroundToDefault"
			@remove-background="() => setBackgroundType('deleted')"
			@file-selected="onBackgroundFileSelected" />

		<SignatureTextPreviewSection
			:id="id"
			:signature-width="config.signatureWidth"
			:signature-height="config.signatureHeight"
			:preview-zoom-input="previewZoomInput"
			:preview-frame-style="previewFrameStyle"
			:preview-scale="previewScale"
			:pdf-preview-file="pdfPreviewFile"
			:preview-loading="previewLoading"
			:preview-error="previewError"
			:preview-render-key="previewPdfRenderKey"
			:show-reset-defaults-button="showResetDefaultsButton"
			@reset-defaults="resetToDefaults"
			@change-zoom="changeZoom"
			@zoom-input="onZoomInput"
			@commit-zoom-input="commitZoomInput"
			@preview-ready="onPreviewReady" />
	</div>
</template>

<script setup lang="ts">
import { computed, nextTick, onUnmounted, reactive, ref, watch } from 'vue'

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'

import SignatureTextBackgroundSection from './SignatureTextBackgroundSection.vue'
import SignatureTextDimensionsSection from './SignatureTextDimensionsSection.vue'
import SignatureTextPreviewSection from './SignatureTextPreviewSection.vue'
import SignatureTextTemplateSection from './SignatureTextTemplateSection.vue'
import { ensurePdfWorker } from '../../../../../helpers/pdfWorker.ts'
import {
	getDefaultSignatureTextPolicyConfig,
	normalizeSignatureStampDraftValue,
	normalizeSignatureTextPolicyConfig,
	resolveCollectMetadataValue,
	serializeSignatureTextPolicyConfig,
	toRuntimeRenderMode,
} from './model.ts'

type BackgroundType = 'default' | 'custom' | 'deleted'
type DisplayMode = 'default' | 'graphic' | 'text' | 'description_only'

const props = defineProps({
	modelValue: {
		type: [Boolean, String, Number, Object, Array],
		default: '',
	},
	inheritedValue: {
		type: [Boolean, String, Number, Object, Array],
		default: null,
	},
	collectMetadataEnabled: {
		type: Boolean,
		default: false,
	},
})
const emit = defineEmits(['update:modelValue'])
const STAMP_PREVIEW_PATH = '/apps/libresign/api/v1/signature-stamp/preview-pdf'
const STAMP_PREVIEW_ZOOM_STORAGE_KEY = 'libresign.policy.signatureStamp.previewZoom'

ensurePdfWorker()

const backgroundOptions: Array<{ value: BackgroundType, label: string, description: string }> = [
	{
		value: 'default',
		// TRANSLATORS Option label selecting built-in default signature background image.
		label: t('libresign', 'Default'),
		// TRANSLATORS Option description for built-in LibreSign signature background.
		description: t('libresign', 'Use the default LibreSign background image.'),
	},
	{
		value: 'custom',
		// TRANSLATORS Option label selecting administrator-uploaded background image.
		label: t('libresign', 'Custom'),
		// TRANSLATORS Option description for custom background configured by administrators.
		description: t('libresign', 'Use a custom image uploaded by an administrator.'),
	},
	{
		value: 'deleted',
		// TRANSLATORS Option label meaning signatures should not include any background image.
		label: t('libresign', 'None'),
		// TRANSLATORS Option description for using no signature background.
		description: t('libresign', 'Do not apply any background image to signatures.'),
	},
]

const displayModeOptions: Array<{ value: DisplayMode, label: string, description: string }> = [
	{
		value: 'description_only',
		// TRANSLATORS Render mode label where only textual stamp description is shown.
		label: t('libresign', 'Description only'),
		// TRANSLATORS Render mode description: no signature graphic or signer name block is shown.
		description: t('libresign', 'Shows only the stamp description text at full width. No signature graphic or signer name.'),
	},
	{
		value: 'default',
		// TRANSLATORS Render mode label showing signature area and description together.
		label: t('libresign', 'Signature and description'),
		// TRANSLATORS Render mode description for split layout with visual signature and text description.
		description: t('libresign', 'Displays the visual signature area on the left together with stamp text on the right.'),
	},
	{
		value: 'text',
		// TRANSLATORS Render mode label showing signer name text plus description.
		label: t('libresign', 'Signer name and description'),
		// TRANSLATORS Render mode description where signer name appears prominently instead of a graphic signature.
		description: t('libresign', 'Shows the signer name as large text on the left half and description on the right.'),
	},
	{
		value: 'graphic',
		// TRANSLATORS Render mode label showing only the visual signature element.
		label: t('libresign', 'Signature only'),
		// TRANSLATORS Render mode description with signature graphic only and no additional text block.
		description: t('libresign', 'Displays only the visual signature without any description text.'),
	},
]

const availableVariables = [
	// TRANSLATORS Template variable description for document UUID value.
	{ value: '{{DocumentUUID}}', description: t('libresign', 'Unique identifier of the signed document') },
	// TRANSLATORS Template variable description for issuer Common Name used in signer certificate.
	{ value: '{{IssuerCommonName}}', description: t('libresign', 'Name of the certificate issuer used for the signature.') },
	// TRANSLATORS Template variable description for local signer signature date (without time).
	{ value: '{{LocalSignerSignatureDateOnly}}', description: t('libresign', 'Date when the signer created the signature request (without time, in their local time zone).') },
	// TRANSLATORS Template variable description for local signer signature date and time.
	{ value: '{{LocalSignerSignatureDateTime}}', description: t('libresign', 'Date and time when the signer created the signature request (in their local time zone).') },
	// TRANSLATORS Template variable description for signer's local time zone value.
	{ value: '{{LocalSignerTimezone}}', description: t('libresign', 'Time zone of signer when the signature request was created (in their local time zone).') },
	// TRANSLATORS Template variable description for server-side signature timestamp in ISO 8601 format.
	{ value: '{{ServerSignatureDate}}', description: t('libresign', 'Date and time when the signature was applied on the server (ISO 8601 format). Can be formatted using the Twig date filter.') },
	// TRANSLATORS Template variable description for signer certificate Common Name (CN).
	{ value: '{{SignerCommonName}}', description: t('libresign', 'Common Name (CN) used to identify the document signer.') },
	// TRANSLATORS Template variable description for optional signer email.
	{ value: '{{SignerEmail}}', description: t('libresign', 'The signer\'s email is optional and can be left blank.') },
	// TRANSLATORS Template variable description for signer identifier (email/phone/username depending on method).
	{ value: '{{SignerIdentifier}}', description: t('libresign', 'Unique information used to identify the signer (such as email, phone number, or username).') },
	// TRANSLATORS Template variable description for signer IP address metadata.
	{ value: '{{SignerIP}}', description: t('libresign', 'IP address of the person who signed the document.') },
	// TRANSLATORS Template variable description for signer browser/device user-agent metadata.
	{ value: '{{SignerUserAgent}}', description: t('libresign', 'Browser and device information of the person who signed the document.') },
]

const id = Math.random().toString(36).substring(7)
const initialDraftValue = normalizeSignatureStampDraftValue(
	props.modelValue,
	resolveCollectMetadataValue(props.collectMetadataEnabled, false),
)
const normalized = normalizeSignatureTextPolicyConfig(initialDraftValue.signatureStampValue)
const defaultConfig = getDefaultSignatureTextPolicyConfig()
const inheritedConfig = computed(() => props.inheritedValue === null
	|| props.inheritedValue === undefined
	? normalized
	: normalizeSignatureTextPolicyConfig(props.inheritedValue))

const showLoading = ref(false)
const errorMessage = ref('')
const previewZoom = ref(readStoredZoom())
const previewZoomInput = ref(String(previewZoom.value))

const pdfPreviewFile = ref<File | null>(null)
const previewLoading = ref(false)
const previewError = ref('')
const previewRenderKey = ref(0)
let previewTimer: ReturnType<typeof setTimeout> | null = null
let previewAbortController: AbortController | null = null
let previewLoadingTimeout: ReturnType<typeof setTimeout> | null = null

const config = reactive({
	template: normalized.template,
	templateFontSize: normalized.templateFontSize,
	signatureFontSize: normalized.signatureFontSize,
	signatureWidth: normalized.signatureWidth,
	signatureHeight: normalized.signatureHeight,
	backgroundType: normalized.backgroundType as BackgroundType,
	renderMode: normalized.renderMode as DisplayMode,
})

const draftCollectMetadataEnabled = ref(initialDraftValue.collectMetadataEnabled)
// TRANSLATORS Template line inserted when metadata collection is enabled; keeps literal {{SignerIP}} variable placeholder.
const signerIpTemplateLine = t('libresign', 'IP: {{SignerIP}}')
// TRANSLATORS Template line inserted when metadata collection is enabled; keeps literal {{SignerUserAgent}} variable placeholder.
const signerUserAgentTemplateLine = t('libresign', 'User agent: {{SignerUserAgent}}')

function syncTemplateWithCollectMetadata(template: string, enabled: boolean): string {
	const normalized = String(template ?? '').replace(/\r\n/g, '\n').replace(/\r/g, '\n')
	const lines = normalized.split('\n')

	if (!enabled) {
		const filtered = lines.filter((line) => !line.includes('{{SignerIP}}') && !line.includes('{{SignerUserAgent}}'))
		return filtered.join('\n')
	}

	const hasSignerIp = lines.some((line) => line.includes('{{SignerIP}}'))
	const hasSignerUserAgent = lines.some((line) => line.includes('{{SignerUserAgent}}'))

	if (!hasSignerIp) {
		lines.push(signerIpTemplateLine)
	}

	if (!hasSignerUserAgent) {
		lines.push(signerUserAgentTemplateLine)
	}

	return lines.join('\n')
}

function syncCanonicalDefaultTemplateVariant(template: string, enabled: boolean): string {
	const normalizedTemplate = String(template ?? '').replace(/\r\n/g, '\n').replace(/\r/g, '\n')
	const canonicalWithoutMetadata = defaultConfig.template
	const canonicalWithMetadata = syncTemplateWithCollectMetadata(defaultConfig.template, true)

	if (normalizedTemplate !== canonicalWithoutMetadata && normalizedTemplate !== canonicalWithMetadata) {
		return template
	}

	return enabled ? canonicalWithMetadata : canonicalWithoutMetadata
}

function applyCollectMetadataEnabled(nextValue: boolean): void {
	draftCollectMetadataEnabled.value = nextValue
	const syncedTemplate = syncTemplateWithCollectMetadata(config.template, nextValue)
	if (syncedTemplate !== config.template) {
		config.template = syncedTemplate
	}
}

function applyNormalizedConfig(
	nextConfig: ReturnType<typeof normalizeSignatureTextPolicyConfig>,
	metadataEnabled = draftCollectMetadataEnabled.value,
): void {
	config.template = syncCanonicalDefaultTemplateVariant(nextConfig.template, metadataEnabled)
	config.templateFontSize = nextConfig.templateFontSize
	config.signatureFontSize = nextConfig.signatureFontSize
	config.signatureWidth = nextConfig.signatureWidth
	config.signatureHeight = nextConfig.signatureHeight
	config.backgroundType = nextConfig.backgroundType as BackgroundType
	config.renderMode = nextConfig.renderMode as DisplayMode
}

config.template = syncCanonicalDefaultTemplateVariant(config.template, draftCollectMetadataEnabled.value)

const effectiveInheritedConfig = computed(() => {
	return {
		...inheritedConfig.value,
		template: syncCanonicalDefaultTemplateVariant(inheritedConfig.value.template, draftCollectMetadataEnabled.value),
	}
})

const previewScale = computed(() => Math.max(0.25, Math.min(5, previewZoom.value / 100)))

const previewFrameStyle = computed(() => {
	const safeWidth = Math.max(20, Number(config.signatureWidth) || defaultConfig.signatureWidth)
	const safeHeight = Math.max(10, Number(config.signatureHeight) || defaultConfig.signatureHeight)
	return {
		width: `${Math.round(safeWidth * previewScale.value)}px`,
		height: `${Math.round(safeHeight * previewScale.value)}px`,
	}
})

const previewPdfRenderKey = computed(() => `${previewRenderKey.value}-${previewZoom.value}`)
const showResetRenderModeButton = computed(() => config.renderMode !== effectiveInheritedConfig.value.renderMode)
const showResetTemplateButton = computed(() => config.template !== effectiveInheritedConfig.value.template)
const showResetTemplateFontSizeButton = computed(() => config.templateFontSize !== effectiveInheritedConfig.value.templateFontSize)
const showResetSignatureFontSizeButton = computed(() => config.signatureFontSize !== effectiveInheritedConfig.value.signatureFontSize)
const showResetWidthButton = computed(() => config.signatureWidth !== effectiveInheritedConfig.value.signatureWidth)
const showResetHeightButton = computed(() => config.signatureHeight !== effectiveInheritedConfig.value.signatureHeight)
const showResetDefaultsButton = computed(() => (
	serializeSignatureTextPolicyConfig(config) !== serializeSignatureTextPolicyConfig(effectiveInheritedConfig.value)
	|| previewZoom.value !== 100
))

const emitUpdate = () => {
	emit('update:modelValue', {
		signatureStampValue: serializeSignatureTextPolicyConfig(config),
		collectMetadataEnabled: draftCollectMetadataEnabled.value,
	})
}

watch(() => config.template, emitUpdate)
watch(() => config.templateFontSize, emitUpdate)
watch(() => config.signatureFontSize, emitUpdate)
watch(() => config.signatureWidth, emitUpdate)
watch(() => config.signatureHeight, emitUpdate)
watch(() => config.backgroundType, emitUpdate)
watch(() => config.renderMode, emitUpdate)

watch(() => props.modelValue, (nextValue: unknown) => {
	const normalizedDraftValue = normalizeSignatureStampDraftValue(
		nextValue,
		draftCollectMetadataEnabled.value,
	)
	const nextConfig = normalizeSignatureTextPolicyConfig(normalizedDraftValue.signatureStampValue)
	if (serializeSignatureTextPolicyConfig(config) === serializeSignatureTextPolicyConfig(nextConfig)) {
		draftCollectMetadataEnabled.value = normalizedDraftValue.collectMetadataEnabled
		return
	}
	draftCollectMetadataEnabled.value = normalizedDraftValue.collectMetadataEnabled
	applyNormalizedConfig(nextConfig, normalizedDraftValue.collectMetadataEnabled)
})

watch(() => props.collectMetadataEnabled, (nextValue: boolean) => {
	const normalizedValue = resolveCollectMetadataValue(nextValue, draftCollectMetadataEnabled.value)
	if (draftCollectMetadataEnabled.value === normalizedValue) {
		return
	}
	applyCollectMetadataEnabled(normalizedValue)
})

watch(draftCollectMetadataEnabled, emitUpdate)

function clearPreviewLoadingTimeout(): void {
	if (previewLoadingTimeout) {
		clearTimeout(previewLoadingTimeout)
		previewLoadingTimeout = null
	}
}

function schedulePreviewLoadingFallback(): void {
	clearPreviewLoadingTimeout()
	previewLoadingTimeout = setTimeout(() => {
		previewLoading.value = false
		previewLoadingTimeout = null
	}, 5000)
}

function onPreviewReady(): void {
	clearPreviewLoadingTimeout()
	previewLoading.value = false
	void forcePreviewRelayout()
}

async function fetchPreview(): Promise<void> {
	if (previewAbortController) {
		previewAbortController.abort()
		previewAbortController = null
	}
	clearPreviewLoadingTimeout()
	previewLoading.value = true
	previewError.value = ''
	const controller = new AbortController()
	previewAbortController = controller
	try {
		const response = await axios.post(
			generateOcsUrl(STAMP_PREVIEW_PATH),
			{
				template: config.template,
				templateFontSize: config.templateFontSize,
				signatureFontSize: config.signatureFontSize,
				signatureWidth: config.signatureWidth,
				signatureHeight: config.signatureHeight,
				renderMode: toRuntimeRenderMode(config.renderMode),
				backgroundType: config.backgroundType,
			},
			{ responseType: 'blob', signal: controller.signal },
		)
		pdfPreviewFile.value = new File([response.data as Blob], 'stamp-preview.pdf', { type: 'application/pdf' })
		previewRenderKey.value += 1
		schedulePreviewLoadingFallback()
		await forcePreviewRelayout()
	} catch (e: unknown) {
		const name = e && typeof e === 'object' && 'name' in e ? (e as { name: string }).name : ''
		if (name === 'CanceledError' || name === 'AbortError') {
			return
		}
		clearPreviewLoadingTimeout()
		pdfPreviewFile.value = null
		// TRANSLATORS Error shown when live signature stamp preview PDF cannot be generated.
		previewError.value = t('libresign', 'Unable to load preview. Please check the template and try again.')
		previewLoading.value = false
	} finally {
		if (previewAbortController === controller) {
			previewAbortController = null
		}
	}
}

async function forcePreviewRelayout(): Promise<void> {
	if (typeof window === 'undefined') {
		return
	}
	await nextTick()
	window.requestAnimationFrame(() => {
		window.dispatchEvent(new Event('resize'))
	})
}

function schedulePreview(): void {
	if (previewTimer) {
		clearTimeout(previewTimer)
	}
	previewTimer = setTimeout(() => {
		fetchPreview()
	}, 250)
}

watch(
	[
		() => config.template,
		() => config.templateFontSize,
		() => config.signatureFontSize,
		() => config.signatureWidth,
		() => config.signatureHeight,
		() => config.renderMode,
		() => config.backgroundType,
	],
	schedulePreview,
	{ immediate: true },
)

onUnmounted(() => {
	if (previewTimer) {
		clearTimeout(previewTimer)
	}
	clearPreviewLoadingTimeout()
	if (previewAbortController) {
		previewAbortController.abort()
	}
})

function clampZoom(value: number): number {
	if (!Number.isFinite(value)) {
		return 100
	}
	return Math.max(25, Math.min(400, Math.round(value)))
}

function readStoredZoom(): number {
	if (typeof window === 'undefined') {
		return 100
	}
	const storedValue = window.localStorage.getItem(STAMP_PREVIEW_ZOOM_STORAGE_KEY)
	if (storedValue === null) {
		return 100
	}
	return clampZoom(Number(storedValue))
}

function persistZoom(value: number): void {
	if (typeof window === 'undefined') {
		return
	}
	window.localStorage.setItem(STAMP_PREVIEW_ZOOM_STORAGE_KEY, String(value))
}

function onZoomInput(event: Event): void {
	const target = event.target
	previewZoomInput.value = target instanceof HTMLInputElement ? target.value : previewZoomInput.value
}

function commitZoomInput(): void {
	previewZoom.value = clampZoom(Number(previewZoomInput.value))
}

function changeZoom(delta: number): void {
	previewZoom.value = clampZoom(previewZoom.value + delta)
}

watch(previewZoom, (value) => {
	const clamped = clampZoom(value)
	if (clamped !== value) {
		previewZoom.value = clamped
		return
	}
	previewZoomInput.value = String(clamped)
	persistZoom(clamped)
	void forcePreviewRelayout()
})

function setDisplayMode(value: DisplayMode): void {
	config.renderMode = value
}

function setBackgroundType(value: BackgroundType): void {
	errorMessage.value = ''
	config.backgroundType = value
}

function onCollectMetadataToggle(value: boolean | unknown): void {
	applyCollectMetadataEnabled(resolveCollectMetadataValue(value, draftCollectMetadataEnabled.value))
}

function resetToDefaults(): void {
	applyNormalizedConfig(effectiveInheritedConfig.value, draftCollectMetadataEnabled.value)
	previewZoom.value = 100
	errorMessage.value = ''
}

function resetTemplateToDefault(): void {
	config.template = effectiveInheritedConfig.value.template
}

function resetRenderModeToDefault(): void {
	config.renderMode = effectiveInheritedConfig.value.renderMode as DisplayMode
}

function resetTemplateFontSizeToDefault(): void {
	config.templateFontSize = effectiveInheritedConfig.value.templateFontSize
}

function resetSignatureFontSizeToDefault(): void {
	config.signatureFontSize = effectiveInheritedConfig.value.signatureFontSize
}

function resetWidthToDefault(): void {
	config.signatureWidth = effectiveInheritedConfig.value.signatureWidth
}

function resetHeightToDefault(): void {
	config.signatureHeight = effectiveInheritedConfig.value.signatureHeight
}

function resetBackgroundToDefault(): void {
	config.backgroundType = effectiveInheritedConfig.value.backgroundType as BackgroundType
	errorMessage.value = ''
}

async function onBackgroundFileSelected(file: File): Promise<void> {
	const formData = new FormData()
	formData.append('image', file)

	showLoading.value = true
	errorMessage.value = ''
	try {
		await axios.post(generateOcsUrl('/apps/libresign/api/v1/admin/signature-background'), formData)
		setBackgroundType('custom')
	} catch (error: unknown) {
		const response = error && typeof error === 'object' && 'response' in error
			? (error as { response?: { data?: { ocs?: { data?: { message?: string } } } } }).response
			: undefined
		errorMessage.value = response?.data?.ocs?.data?.message || t('libresign', 'Upload failed')
	} finally {
		showLoading.value = false
	}
}
</script>

<style scoped>
.ste {
	display: flex;
	flex-direction: column;
	gap: 0.9rem;
}
</style>
