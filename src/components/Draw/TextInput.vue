<!--
  - SPDX-FileCopyrightText: 2024 LibreCode coop and LibreCode contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="container-draw">
		<div ref="canvasWrapper" class="canvas-wrapper">
			<canvas
				ref="canvas"
				class="canvas" />
		</div>
		<NcTextField
			id="text"
			ref="input"
			v-model="value"
			:label="t('libresign', 'Enter your Full Name or Initials to create Signature')" />
		<p v-if="fitFailed" role="status">
			{{ t('libresign', 'The text is too long to fit in the signature area.') }}
		</p>
		<p v-if="exportFailed" role="alert">
			{{ t('libresign', 'Could not create the signature image.') }}
		</p>
		<div class="action-buttons">
			<NcButton :disabled="!canSave" variant="primary" @click="confirmSignature">
				{{ t('libresign', 'Save') }}
			</NcButton>
			<NcButton @click="close">
				{{ t('libresign', 'Cancel') }}
			</NcButton>
		</div>
		<NcDialog
			v-if="modal"
			:name="t('libresign', 'Confirm your signature')"
			@closing="handleModal(false)">
			<PreviewSignature :src="imageData" />
			<template #actions>
				<NcButton variant="primary" @click="saveSignature">
					{{ t('libresign', 'Save') }}
				</NcButton>
				<NcButton @click="cancelConfirm">
					{{ t('libresign', 'Cancel') }}
				</NcButton>
			</template>
		</NcDialog>
	</div>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { computed, nextTick, onMounted, ref, watch } from 'vue'

import '@fontsource/dancing-script'

import { getCapabilities } from '@nextcloud/capabilities'

import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import PreviewSignature from '../PreviewSignature/PreviewSignature.vue'
import { resolveTextSignatureLayout } from '../../helpers/textSignatureFontSize.ts'
import type { LibresignCapabilities } from '../../types/index.ts'

defineOptions({
	name: 'TextInput',
})

const emit = defineEmits<{
	(event: 'save', imageData: string): void
	(event: 'close'): void
}>()

const capabilities = getCapabilities() as LibresignCapabilities
const signElementsConfig = capabilities.libresign?.config['sign-elements']
const canvasWidth = Number(signElementsConfig?.['signature-width'])
const canvasHeight = Number(signElementsConfig?.['signature-height'])
const value = ref('')
const modal = ref(false)
const imageData = ref('')
const scale = ref(1)
const canvasWrapper = ref<HTMLElement | null>(null)
const canvas = ref<HTMLCanvasElement | null>(null)
const input = ref<{ focus: () => void } | null>(null)

const normalizedValue = computed(() => value.value.trim())
const isValid = computed(() => normalizedValue.value.length > 0)

const renderedText = ref('')
const fitFailed = ref(false)
const exportFailed = ref(false)
// Bound both pixel count and search cost, independent of the viewport.
const MAX_CANVAS_EDGE = 2048
const canSave = computed(() => isValid.value && renderedText.value === normalizedValue.value)
let renderVersion = 0

async function renderSignature(text: string) {
	const version = ++renderVersion
	renderedText.value = ''
	fitFailed.value = false
	exportFailed.value = false
	const currentCanvas = canvas.value
	const context = currentCanvas?.getContext('2d')
	if (!currentCanvas || !context) {
		return
	}
	context.clearRect(0, 0, currentCanvas.width, currentCanvas.height)
	if (!text) {
		return
	}

	// Loading with the actual text also requests any required Unicode subsets.
	let fontFamily = 'sans-serif'
	try {
		const faces = await document.fonts?.load("16px 'Dancing Script'", text)
		if (faces?.length) {
			fontFamily = "'Dancing Script', sans-serif"
		}
	} catch {
		// Render and measure with the same explicit fallback if loading fails.
	}
	if (version !== renderVersion || canvas.value !== currentCanvas || normalizedValue.value !== text) {
		return
	}

	context.textAlign = 'left'
	context.textBaseline = 'alphabetic'
	const layout = resolveTextSignatureLayout({
		text,
		canvasWidth: currentCanvas.width,
		canvasHeight: currentCanvas.height,
		measureText: (line, size) => {
			context.font = `${size}px ${fontFamily}`
			return context.measureText(line)
		},
	})
	if (!layout) {
		fitFailed.value = true
		return
	}

	context.fillStyle = 'black'
	context.font = `${layout.fontSize}px ${fontFamily}`
	for (const line of layout.lines) {
		context.fillText(line.text, line.x, line.y)
	}
	renderedText.value = text
}

watch(normalizedValue, renderSignature)

function applyCanvasSize() {
	if (!canvasWrapper.value || !canvas.value) {
		return
	}
	if (!Number.isFinite(canvasWidth) || !Number.isFinite(canvasHeight) || canvasWidth <= 0 || canvasHeight <= 0) {
		canvas.value.width = 0
		canvas.value.height = 0
		return
	}
	const maxScale = MAX_CANVAS_EDGE / Math.max(canvasWidth, canvasHeight)
	const backingScale = Math.min(1, maxScale)
	const backingWidth = Math.round(canvasWidth * backingScale)
	const backingHeight = Math.round(canvasHeight * backingScale)
	const padding = 12
	const wrapperWidth = canvasWrapper.value.offsetWidth || 0
	const maxScaleWidth = wrapperWidth ? Math.max(0, wrapperWidth - padding) / canvasWidth : 1

	const minDisplayWidth = 420
	const minDisplayHeight = 220
	const minScaleWidth = minDisplayWidth / canvasWidth
	const minScaleHeight = minDisplayHeight / canvasHeight
	const minScale = Math.max(1, minScaleWidth, minScaleHeight)

	scale.value = Math.min(maxScaleWidth, minScale, maxScale)

	const finalWidth = Math.round(canvasWidth * scale.value)
	const finalHeight = Math.round(canvasHeight * scale.value)

	// Keep the backing image independent from the display scale.
	if (canvas.value.width !== backingWidth) {
		canvas.value.width = backingWidth
	}
	if (canvas.value.height !== backingHeight) {
		canvas.value.height = backingHeight
	}
	canvas.value.style.width = `${finalWidth}px`
	canvas.value.style.height = `${finalHeight}px`
}

function saveSignature() {
	if (!imageData.value) {
		return
	}
	handleModal(false)
	emit('save', imageData.value)
}

function setFocus() {
	nextTick(() => {
		input.value?.focus()
	})
}

function close() {
	emit('close')
}

function clearCanvas() {
	const context = canvas.value?.getContext('2d')
	if (!context || !canvas.value) {
		return
	}
	renderVersion++
	renderedText.value = ''
	context.clearRect(0, 0, canvas.value.width, canvas.value.height)
	imageData.value = ''
}

function handleModal(status: boolean) {
	modal.value = status
}

function cancelConfirm() {
	handleModal(false)
	imageData.value = ''
}

function stringToImage() {
	imageData.value = ''
	exportFailed.value = false
	if (!canvas.value || !canSave.value) {
		return
	}
	const prefix = 'data:image/png;base64,'
	try {
		const data = canvas.value.toDataURL('image/png')
		if (data.startsWith(prefix) && data.length > prefix.length) {
			imageData.value = 'data:application/octet-stream;base64,' + data.slice(prefix.length)
			return
		}
	} catch {
		// Serialization may fail even when the canvas was successfully drawn.
	}
	exportFailed.value = true
}

function confirmSignature() {
	if (!canSave.value || !canvas.value) {
		return
	}
	stringToImage()
	if (imageData.value) {
		handleModal(true)
	}
}

onMounted(() => {
	nextTick(() => {
		applyCanvasSize()
		void renderSignature(normalizedValue.value)
	})
	setFocus()
})

defineExpose({
	canvas,
	canvasWidth,
	canvasHeight,
	value,
	modal,
	imageData,
	scale,
	isValid,
	canSave,
	applyCanvasSize,
	saveSignature,
	setFocus,
	close,
	clearCanvas,
	handleModal,
	cancelConfirm,
	stringToImage,
	confirmSignature,
	normalizedValue,
})
</script>

<style lang="scss" scoped>

.container-draw {
	display: flex;
	flex-direction: column;
	justify-content: space-between;
	width: 100%;
	height: 100%;
	gap: 12px;
	padding: 8px 0;
	.action-buttons{
		justify-content: end;
		display: flex;
		box-sizing: border-box;
		grid-gap: 10px;
		margin-top: 4px;
	}
}

.canvas-wrapper{
	display: flex;
	position: relative;
	overflow: auto;
	width: 100%;
	height: 100%;
	justify-content: center;
	align-items: center;
	.canvas{
		max-width: none;
		max-height: none;
		position: block;
		background-color: #cecece;
		border-radius: 10px;
	}
}
label {
	word-wrap: break-word;
}

:deep(.input-field) {
	margin-top: 4px;
}

img{
	padding: 20px;

	@media screen and (max-width: 650px){
		width: 100%;
	}
}
</style>
