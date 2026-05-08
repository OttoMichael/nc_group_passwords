<template>
	<div class="ncgp-row" :class="{ 'has-vault': !!group.vault }">
		<div class="ncgp-row-head" @click="toggleExpand">
			<div class="ncgp-row-title">
				<strong>{{ group.displayName }}</strong>
				<span class="ncgp-row-meta">
					{{ n('nc_group_passwords', '%n member', '%n members', group.memberCount) }}
				</span>
				<span v-if="group.vault" class="ncgp-row-status" :class="{ disabled: !group.vault.enabled }">
					{{ group.vault.enabled
						? n('nc_group_passwords', '%n password', '%n passwords', group.vault.assignedPasswords)
						: t('nc_group_passwords', 'Vault disabled') }}
				</span>
			</div>

			<div class="ncgp-row-actions" @click.stop>
				<NcButton v-if="!group.vault" type="primary" @click="onSetup">
					{{ t('nc_group_passwords', 'Activate vault') }}
				</NcButton>
				<template v-else>
					<NcCheckboxRadioSwitch :model-value="group.vault.enabled"
						type="switch"
						@update:model-value="onToggle">
						{{ t('nc_group_passwords', 'Enabled') }}
					</NcCheckboxRadioSwitch>
					<NcButton type="tertiary" @click="onTeardown">
						{{ t('nc_group_passwords', 'Remove vault') }}
					</NcButton>
				</template>
			</div>
		</div>

		<div v-if="expanded && group.vault" class="ncgp-row-body">
			<PasswordList :group-id="group.id" />
		</div>
	</div>
</template>

<script setup>
import { ref, defineProps } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import { useVaultStore } from '../store.js'
import PasswordList from './PasswordList.vue'

const props = defineProps({
	group: { type: Object, required: true },
})

const store = useVaultStore()
const expanded = ref(false)

function toggleExpand() {
	if (!props.group.vault) {
		return
	}
	expanded.value = !expanded.value
	if (expanded.value) {
		store.loadPasswords(props.group.id)
	}
}

async function onSetup() {
	if (!confirm(t('nc_group_passwords', 'Activate vault for "{name}"? This creates a service account and shares all future vault passwords with every member.', { name: props.group.displayName }))) {
		return
	}
	await store.setupVault(props.group.id)
}

async function onTeardown() {
	if (!confirm(t('nc_group_passwords', 'Remove vault and all assigned passwords from "{name}"? This cannot be undone.', { name: props.group.displayName }))) {
		return
	}
	await store.teardownVault(props.group.id)
}

function onToggle(value) {
	store.toggleVault(props.group.id, value)
}
</script>

<style scoped>
.ncgp-row {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
}

.ncgp-row.has-vault {
	border-color: var(--color-success);
}

.ncgp-row-head {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: 0.75rem 1rem;
	cursor: pointer;
	gap: 1rem;
}

.ncgp-row-title {
	display: flex;
	flex-direction: column;
	gap: 0.15rem;
	min-width: 0;
}

.ncgp-row-meta {
	font-size: 0.85em;
	color: var(--color-text-maxcontrast);
}

.ncgp-row-status {
	font-size: 0.85em;
	color: var(--color-success);
}

.ncgp-row-status.disabled {
	color: var(--color-warning);
}

.ncgp-row-actions {
	display: flex;
	align-items: center;
	gap: 0.5rem;
}

.ncgp-row-body {
	border-top: 1px solid var(--color-border);
	padding: 1rem;
}
</style>
