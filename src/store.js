import { defineStore } from 'pinia'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { api } from './api.js'

export const useVaultStore = defineStore('vaults', {
	state: () => ({
		groups: [],
		loading: false,
		passwordsByGroup: {},
		foldersByGroup: {},
	}),

	actions: {
		async loadGroups() {
			this.loading = true
			try {
				const { data } = await api.listGroups()
				this.groups = data
			} catch (e) {
				showError(t('nc_group_passwords', 'Failed to load groups'))
				console.error(e)
			} finally {
				this.loading = false
			}
		},

		async setupVault(groupId) {
			try {
				await api.setupVault(groupId)
				showSuccess(t('nc_group_passwords', 'Vault activated'))
				await this.loadGroups()
			} catch (e) {
				showError(t('nc_group_passwords', 'Failed to activate vault'))
				console.error(e)
			}
		},

		async teardownVault(groupId) {
			try {
				await api.teardownVault(groupId)
				showSuccess(t('nc_group_passwords', 'Vault removed'))
				delete this.passwordsByGroup[groupId]
				await this.loadGroups()
			} catch (e) {
				showError(t('nc_group_passwords', 'Failed to remove vault'))
				console.error(e)
			}
		},

		async toggleVault(groupId, enabled) {
			try {
				if (enabled) {
					await api.enableVault(groupId)
				} else {
					await api.disableVault(groupId)
				}
				await this.loadGroups()
			} catch (e) {
				showError(t('nc_group_passwords', 'Failed to update vault status'))
				console.error(e)
			}
		},

		async loadPasswords(groupId) {
			try {
				const { data } = await api.listPasswords(groupId)
				this.passwordsByGroup[groupId] = data
			} catch (e) {
				showError(t('nc_group_passwords', 'Failed to load passwords'))
				console.error(e)
			}
		},

		async createPassword(groupId, payload) {
			try {
				await api.createPassword(groupId, payload)
				showSuccess(t('nc_group_passwords', 'Password created'))
				await this.loadPasswords(groupId)
				await this.loadGroups()
			} catch (e) {
				showError(t('nc_group_passwords', 'Failed to create password'))
				console.error(e)
				throw e
			}
		},

		async deletePassword(groupId, passwordUuid) {
			try {
				await api.deletePassword(groupId, passwordUuid)
				showSuccess(t('nc_group_passwords', 'Password removed'))
				await this.loadPasswords(groupId)
				await this.loadGroups()
			} catch (e) {
				showError(t('nc_group_passwords', 'Failed to remove password'))
				console.error(e)
			}
		},

		async loadFolders(groupId) {
			try {
				const { data } = await api.listFolders(groupId)
				this.foldersByGroup[groupId] = data
			} catch (e) {
				showError(t('nc_group_passwords', 'Failed to load folders'))
				console.error(e)
			}
		},

		async createFolder(groupId, payload) {
			try {
				await api.createFolder(groupId, payload)
				showSuccess(t('nc_group_passwords', 'Folder created'))
				await this.loadFolders(groupId)
			} catch (e) {
				showError(t('nc_group_passwords', 'Failed to create folder'))
				console.error(e)
				throw e
			}
		},

		async renameFolder(groupId, folderId, label) {
			try {
				await api.renameFolder(groupId, folderId, label)
				showSuccess(t('nc_group_passwords', 'Folder renamed'))
				await this.loadFolders(groupId)
			} catch (e) {
				showError(t('nc_group_passwords', 'Failed to rename folder'))
				console.error(e)
			}
		},

		async deleteFolder(groupId, folderId) {
			try {
				await api.deleteFolder(groupId, folderId)
				showSuccess(t('nc_group_passwords', 'Folder deleted'))
				await this.loadFolders(groupId)
				await this.loadPasswords(groupId)
			} catch (e) {
				showError(t('nc_group_passwords', 'Failed to delete folder'))
				console.error(e)
			}
		},

		async listTransferable(userId) {
			try {
				const { data } = await api.listTransferable(userId)
				return data
			} catch (e) {
				showError(t('nc_group_passwords', 'Failed to list passwords for user'))
				console.error(e)
				throw e
			}
		},

		async transferPassword(groupId, payload) {
			try {
				await api.transferPassword(groupId, payload)
				showSuccess(t('nc_group_passwords', 'Password migrated to vault'))
				await this.loadPasswords(groupId)
				await this.loadGroups()
			} catch (e) {
				const msg = e?.response?.data?.error || e?.message || 'unknown error'
				showError(t('nc_group_passwords', 'Migration failed: {error}', { error: msg }))
				console.error(e)
				throw e
			}
		},
	},
})
