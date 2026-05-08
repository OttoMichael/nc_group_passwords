<template>
	<NcDialog :name="t('nc_group_passwords', 'Add vault password')"
		size="normal"
		@closing="$emit('close')">
		<form class="ncgp-form" @submit.prevent="onSubmit">
			<NcTextField :label="t('nc_group_passwords', 'Label') + ' *'"
				v-model="form.label"
				required />
			<NcTextField :label="t('nc_group_passwords', 'Username')"
				v-model="form.username" />
			<NcPasswordField :label="t('nc_group_passwords', 'Password') + ' *'"
				v-model="form.password"
				required />
			<NcTextField :label="t('nc_group_passwords', 'URL')"
				v-model="form.url" />
			<NcTextArea :label="t('nc_group_passwords', 'Notes')"
				v-model="form.notes" />

			<div class="ncgp-folder-row">
				<label for="ncgp-folder-select">{{ t('nc_group_passwords', 'Folder') }}</label>
				<select id="ncgp-folder-select" v-model="form.folderId">
					<option value="">{{ t('nc_group_passwords', 'Root (no folder)') }}</option>
					<option v-for="f in folders" :key="f.id" :value="String(f.id)">
						{{ folderLabel(f) }}
					</option>
				</select>
			</div>
		</form>

		<template #actions>
			<NcButton type="tertiary" @click="$emit('close')">
				{{ t('nc_group_passwords', 'Cancel') }}
			</NcButton>
			<NcButton type="primary" :disabled="!canSubmit || submitting" @click="onSubmit">
				{{ submitting ? t('nc_group_passwords', 'Saving…') : t('nc_group_passwords', 'Save') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup>
import { computed, defineEmits, defineProps, reactive, ref } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcButton from '@nextcloud/vue/components/NcButton'
import { useVaultStore } from '../store.js'

const props = defineProps({
	groupId: { type: String, required: true },
	defaultFolderId: { type: String, default: null },
	folders: { type: Array, default: () => [] },
})
const emit = defineEmits(['close'])

const store = useVaultStore()
const submitting = ref(false)
const form = reactive({
	label: '',
	username: '',
	password: '',
	url: '',
	notes: '',
	folderId: props.defaultFolderId !== null ? String(props.defaultFolderId) : '',
})

const canSubmit = computed(() => form.label.trim() && form.password.trim())

const folderMap = computed(() => Object.fromEntries(props.folders.map(f => [f.id, f])))

function folderLabel(folder) {
	const path = []
	let current = folder
	while (current) {
		path.unshift(current.name)
		current = current.parentId ? folderMap.value[current.parentId] : null
	}
	return path.join(' / ')
}

async function onSubmit() {
	if (!canSubmit.value || submitting.value) {
		return
	}
	submitting.value = true
	try {
		const payload = { ...form }
		// Backend expects null for "no folder", not the literal empty string.
		if (!payload.folderId) {
			payload.folderId = null
		}
		await store.createPassword(props.groupId, payload)
		emit('close')
	} catch (e) {
		// Error already surfaced via store
	} finally {
		submitting.value = false
	}
}
</script>

<style scoped>
.ncgp-form {
	display: flex;
	flex-direction: column;
	gap: 0.75rem;
	padding: 0.5rem 0;
}

.ncgp-folder-row {
	display: flex;
	flex-direction: column;
	gap: 0.25rem;
}

.ncgp-folder-row select {
	padding: 0.4rem 0.5rem;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
	background: var(--color-main-background);
	color: var(--color-main-text);
}
</style>
