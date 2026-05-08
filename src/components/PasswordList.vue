<template>
	<div class="ncgp-passwords">
		<div class="ncgp-folder-bar">
			<button class="ncgp-folder-chip"
				:class="{ active: activeFolderId === null }"
				@click="activeFolderId = null">
				{{ t('nc_group_passwords', 'All') }}
				<span class="count">{{ passwords.length }}</span>
			</button>

			<button v-for="f in folders"
				:key="f.id"
				class="ncgp-folder-chip"
				:class="{ active: activeFolderId === f.id }"
				@click="activeFolderId = f.id">
				<span class="indent" :style="{ paddingLeft: depthOf(f) * 0.75 + 'rem' }">{{ f.name }}</span>
				<span class="count">{{ passwordCountFor(f.id) }}</span>
			</button>

			<NcButton type="tertiary" @click="onAddFolder">
				+ {{ t('nc_group_passwords', 'Folder') }}
			</NcButton>
		</div>

		<div class="ncgp-passwords-head">
			<h4>
				{{ activeFolderName }}
				<NcButton v-if="activeFolderId !== null"
					type="tertiary"
					@click="onRenameFolder">
					{{ t('nc_group_passwords', 'Rename') }}
				</NcButton>
				<NcButton v-if="activeFolderId !== null"
					type="tertiary"
					@click="onDeleteFolder">
					{{ t('nc_group_passwords', 'Delete folder') }}
				</NcButton>
			</h4>
			<div class="ncgp-head-actions">
				<NcButton type="tertiary" @click="migrateOpen = true">
					{{ t('nc_group_passwords', 'Migrate from user…') }}
				</NcButton>
				<NcButton type="primary" @click="dialogOpen = true">
					{{ t('nc_group_passwords', 'Add password') }}
				</NcButton>
			</div>
		</div>

		<NcEmptyContent v-if="!visiblePasswords.length"
			:name="t('nc_group_passwords', 'No passwords yet')"
			:description="t('nc_group_passwords', 'Add a password to share it with all group members.')" />

		<table v-else class="ncgp-passwords-table">
			<thead>
				<tr>
					<th>{{ t('nc_group_passwords', 'ID') }}</th>
					<th>{{ t('nc_group_passwords', 'Folder') }}</th>
					<th>{{ t('nc_group_passwords', 'Added by') }}</th>
					<th>{{ t('nc_group_passwords', 'Created') }}</th>
					<th />
				</tr>
			</thead>
			<tbody>
				<tr v-for="row in visiblePasswords" :key="row.id">
					<td><code>{{ row.id.slice(0, 8) }}…</code></td>
					<td>{{ folderName(row.folderId) }}</td>
					<td>{{ row.createdBy }}</td>
					<td>{{ formatDate(row.createdAt) }}</td>
					<td class="actions">
						<NcButton type="tertiary" @click="onDelete(row)">
							{{ t('nc_group_passwords', 'Delete') }}
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>

		<PasswordCreateDialog v-if="dialogOpen"
			:group-id="groupId"
			:default-folder-id="activeFolderId"
			:folders="folders"
			@close="dialogOpen = false" />

		<PasswordMigrateDialog v-if="migrateOpen"
			:group-id="groupId"
			:folders="folders"
			@close="migrateOpen = false" />
	</div>
</template>

<script setup>
import { computed, defineProps, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import { useVaultStore } from '../store.js'
import PasswordCreateDialog from './PasswordCreateDialog.vue'
import PasswordMigrateDialog from './PasswordMigrateDialog.vue'

const props = defineProps({
	groupId: { type: String, required: true },
})

const store = useVaultStore()
const dialogOpen = ref(false)
const migrateOpen = ref(false)
const activeFolderId = ref(null)

onMounted(() => {
	store.loadFolders(props.groupId)
})

const passwords = computed(() => store.passwordsByGroup[props.groupId] ?? [])
const folders = computed(() => store.foldersByGroup[props.groupId] ?? [])

const visiblePasswords = computed(() => {
	if (activeFolderId.value === null) {
		return passwords.value
	}
	return passwords.value.filter(p => p.folderId === activeFolderId.value)
})

const activeFolderName = computed(() => {
	if (activeFolderId.value === null) {
		return t('nc_group_passwords', 'All passwords')
	}
	return folders.value.find(f => f.id === activeFolderId.value)?.name ?? '?'
})

function folderName(id) {
	if (id === null || id === undefined) {
		return '—'
	}
	return folders.value.find(f => f.id === id)?.name ?? id.slice(0, 8) + '…'
}

function passwordCountFor(folderId) {
	return passwords.value.filter(p => p.folderId === folderId).length
}

function depthOf(folder) {
	let depth = 0
	let current = folder
	const map = Object.fromEntries(folders.value.map(f => [f.id, f]))
	while (current?.parentId && map[current.parentId]) {
		depth++
		current = map[current.parentId]
	}
	return depth
}

function formatDate(iso) {
	if (!iso) {
		return '—'
	}
	return new Date(iso).toLocaleString()
}

async function onDelete(row) {
	if (!confirm(t('nc_group_passwords', 'Delete this password from the vault? Members will lose access immediately.'))) {
		return
	}
	await store.deletePassword(props.groupId, row.id)
}

async function onAddFolder() {
	const label = prompt(t('nc_group_passwords', 'Folder name:'))
	if (!label?.trim()) {
		return
	}
	try {
		await store.createFolder(props.groupId, {
			label: label.trim(),
			parentId: activeFolderId.value !== null ? String(activeFolderId.value) : null,
		})
	} catch (e) {
		// store handles error toast
	}
}

async function onRenameFolder() {
	const folder = folders.value.find(f => f.id === activeFolderId.value)
	if (!folder) {
		return
	}
	const newLabel = prompt(t('nc_group_passwords', 'New folder name:'), folder.name)
	if (!newLabel?.trim() || newLabel.trim() === folder.name) {
		return
	}
	await store.renameFolder(props.groupId, folder.id, newLabel.trim())
}

async function onDeleteFolder() {
	const folder = folders.value.find(f => f.id === activeFolderId.value)
	if (!folder) {
		return
	}
	if (!confirm(t('nc_group_passwords', 'Delete folder "{name}"? Subfolders are deleted too. Passwords inside will fall back to the vault root.', { name: folder.name }))) {
		return
	}
	await store.deleteFolder(props.groupId, folder.id)
	activeFolderId.value = null
}
</script>

<style scoped>
.ncgp-folder-bar {
	display: flex;
	flex-wrap: wrap;
	gap: 0.4rem;
	margin-bottom: 0.75rem;
	align-items: center;
}

.ncgp-folder-chip {
	display: inline-flex;
	align-items: center;
	gap: 0.4rem;
	padding: 0.3rem 0.7rem;
	border-radius: var(--border-radius-pill);
	border: 1px solid var(--color-border);
	background: var(--color-main-background);
	color: var(--color-main-text);
	cursor: pointer;
	font-size: 0.9em;
}

.ncgp-folder-chip:hover {
	background: var(--color-background-hover);
}

.ncgp-folder-chip.active {
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
	border-color: var(--color-primary-element);
}

.ncgp-folder-chip .count {
	opacity: 0.7;
	font-size: 0.85em;
}

.ncgp-passwords-head {
	display: flex;
	justify-content: space-between;
	align-items: center;
	margin-bottom: 0.75rem;
	gap: 0.5rem;
}

.ncgp-passwords-head h4 {
	display: inline-flex;
	align-items: center;
	gap: 0.5rem;
	margin: 0;
}

.ncgp-head-actions {
	display: flex;
	gap: 0.5rem;
	align-items: center;
}

.ncgp-passwords-table {
	width: 100%;
	border-collapse: collapse;
}

.ncgp-passwords-table th,
.ncgp-passwords-table td {
	padding: 0.4rem 0.6rem;
	text-align: left;
	border-bottom: 1px solid var(--color-border);
}

.ncgp-passwords-table td.actions {
	text-align: right;
}
</style>
