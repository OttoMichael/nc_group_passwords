<template>
	<div class="ncgp-admin">
		<NcSettingsSection :name="t('nc_group_passwords', 'Group Passwords')"
			:description="t('nc_group_passwords', 'Aktiviere für eine Gruppe einen Vault — alle Mitglieder sehen die Vault-Passwörter automatisch in ihrer Passwords-App.')">
			<div v-if="store.loading" class="ncgp-loading">
				<NcLoadingIcon />
			</div>

			<div v-else class="ncgp-groups">
				<GroupRow v-for="group in store.groups"
					:key="group.id"
					:group="group" />
			</div>
		</NcSettingsSection>
	</div>
</template>

<script setup>
import { onMounted } from 'vue'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { useVaultStore } from './store.js'
import GroupRow from './components/GroupRow.vue'

const store = useVaultStore()

onMounted(() => {
	store.loadGroups()
})
</script>

<style scoped>
.ncgp-loading {
	display: flex;
	justify-content: center;
	padding: 2rem;
}

.ncgp-groups {
	display: flex;
	flex-direction: column;
	gap: 0.5rem;
}
</style>
