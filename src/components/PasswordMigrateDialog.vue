<template>
	<NcDialog :name="t('nc_group_passwords', 'Migrate password from user')"
		size="normal"
		@closing="$emit('close')">
		<form class="ncgp-form" @submit.prevent="onLoad">
			<NcTextField :label="t('nc_group_passwords', 'Owner user-ID *')"
				v-model="userId"
				:helper-text="t('nc_group_passwords', 'NC user whose SSE-encrypted password should be moved into the vault.')"
				required />
			<NcButton :disabled="!userId.trim() || loading" @click="onLoad">
				{{ loading ? t('nc_group_passwords', 'Loading…') : t('nc_group_passwords', 'List passwords') }}
			</NcButton>
		</form>

		<div v-if="passwords.length" class="ncgp-pw-list">
			<h4>{{ t('nc_group_passwords', 'SSE-encrypted passwords from {user}', { user: userId }) }}</h4>
			<table class="ncgp-passwords-table">
				<thead>
					<tr>
						<th><input type="checkbox" :checked="allSelected" @change="toggleAll" /></th>
						<th>{{ t('nc_group_passwords', 'Label') }}</th>
						<th>{{ t('nc_group_passwords', 'Source folder') }}</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="row in passwords" :key="row.uuid">
						<td><input type="checkbox" :value="row.uuid" v-model="selected" /></td>
						<td>{{ row.label }}</td>
						<td><code>{{ row.folder.slice(0, 8) }}…</code></td>
					</tr>
				</tbody>
			</table>

			<div class="ncgp-folder-row">
				<label for="ncgp-mig-folder">{{ t('nc_group_passwords', 'Target vault folder') }}</label>
				<select id="ncgp-mig-folder" v-model="targetFolderId">
					<option value="">{{ t('nc_group_passwords', 'Vault root') }}</option>
					<option v-for="f in folders" :key="f.id" :value="String(f.id)">
						{{ folderLabel(f) }}
					</option>
				</select>
			</div>
		</div>

		<div v-if="loaded && !passwords.length" class="ncgp-empty">
			<p>{{ t('nc_group_passwords', 'User has no SSE-encrypted passwords. CSE entries need a client-side wizard (Phase 7b).') }}</p>
		</div>

		<template #actions>
			<NcButton type="tertiary" @click="$emit('close')">
				{{ t('nc_group_passwords', 'Cancel') }}
			</NcButton>
			<NcButton type="primary"
				:disabled="!selected.length || migrating"
				@click="onMigrate">
				{{ migrating
					? t('nc_group_passwords', 'Migrating {n}/{total}…', { n: progress, total: selected.length })
					: t('nc_group_passwords', 'Migrate {n} selected', { n: selected.length }) }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<script setup>
import { computed, defineEmits, defineProps, ref } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcButton from '@nextcloud/vue/components/NcButton'
import { useVaultStore } from '../store.js'

const props = defineProps({
	groupId: { type: String, required: true },
	folders: { type: Array, default: () => [] },
})
const emit = defineEmits(['close'])

const store = useVaultStore()
const userId = ref('')
const passwords = ref([])
const selected = ref([])
const targetFolderId = ref('')
const loading = ref(false)
const loaded = ref(false)
const migrating = ref(false)
const progress = ref(0)

const allSelected = computed(() => passwords.value.length > 0 && selected.value.length === passwords.value.length)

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

function toggleAll(e) {
	selected.value = e.target.checked ? passwords.value.map(p => p.uuid) : []
}

async function onLoad() {
	if (!userId.value.trim()) return
	loading.value = true
	loaded.value = false
	selected.value = []
	try {
		passwords.value = await store.listTransferable(userId.value.trim())
		loaded.value = true
	} finally {
		loading.value = false
	}
}

async function onMigrate() {
	if (!selected.value.length || migrating.value) return
	migrating.value = true
	progress.value = 0
	const folderIdParam = targetFolderId.value || null
	const failed = []
	for (const uuid of selected.value) {
		try {
			await store.transferPassword(props.groupId, {
				sourceOwnerUserId: userId.value.trim(),
				sourcePasswordUuid: uuid,
				folderId: folderIdParam,
			})
		} catch (e) {
			failed.push(uuid)
		}
		progress.value++
	}
	migrating.value = false
	if (failed.length === 0) {
		emit('close')
	} else {
		// Refresh list — successful entries are gone from source already.
		await onLoad()
	}
}
</script>

<style scoped>
.ncgp-form {
	display: flex;
	flex-direction: column;
	gap: 0.5rem;
	padding: 0.5rem 0;
}

.ncgp-pw-list {
	margin-top: 1rem;
}

.ncgp-passwords-table {
	width: 100%;
	border-collapse: collapse;
	margin: 0.5rem 0;
}

.ncgp-passwords-table th,
.ncgp-passwords-table td {
	padding: 0.3rem 0.5rem;
	text-align: left;
	border-bottom: 1px solid var(--color-border);
}

.ncgp-folder-row {
	display: flex;
	flex-direction: column;
	gap: 0.25rem;
	margin-top: 0.5rem;
}

.ncgp-folder-row select {
	padding: 0.4rem 0.5rem;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
	background: var(--color-main-background);
	color: var(--color-main-text);
}

.ncgp-empty {
	padding: 1rem 0;
	color: var(--color-text-maxcontrast);
}
</style>
