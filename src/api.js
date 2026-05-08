import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const base = (path) => generateUrl(`/apps/nc_group_passwords${path}`)

export const api = {
	listGroups() {
		return axios.get(base('/api/v1/groups'))
	},
	setupVault(groupId) {
		return axios.post(base(`/api/v1/groups/${encodeURIComponent(groupId)}/vault`))
	},
	teardownVault(groupId) {
		return axios.delete(base(`/api/v1/groups/${encodeURIComponent(groupId)}/vault`))
	},
	enableVault(groupId) {
		return axios.post(base(`/api/v1/groups/${encodeURIComponent(groupId)}/vault/enable`))
	},
	disableVault(groupId) {
		return axios.post(base(`/api/v1/groups/${encodeURIComponent(groupId)}/vault/disable`))
	},
	listPasswords(groupId) {
		return axios.get(base(`/api/v1/groups/${encodeURIComponent(groupId)}/passwords`))
	},
	createPassword(groupId, payload) {
		return axios.post(base(`/api/v1/groups/${encodeURIComponent(groupId)}/passwords`), payload)
	},
	deletePassword(groupId, passwordUuid) {
		return axios.delete(base(`/api/v1/groups/${encodeURIComponent(groupId)}/passwords/${encodeURIComponent(passwordUuid)}`))
	},
	listFolders(groupId) {
		return axios.get(base(`/api/v1/groups/${encodeURIComponent(groupId)}/folders`))
	},
	createFolder(groupId, payload) {
		return axios.post(base(`/api/v1/groups/${encodeURIComponent(groupId)}/folders`), payload)
	},
	renameFolder(groupId, folderId, label) {
		return axios.patch(base(`/api/v1/groups/${encodeURIComponent(groupId)}/folders/${encodeURIComponent(folderId)}`), { label })
	},
	deleteFolder(groupId, folderId) {
		return axios.delete(base(`/api/v1/groups/${encodeURIComponent(groupId)}/folders/${encodeURIComponent(folderId)}`))
	},
	listTransferable(userId) {
		return axios.get(base(`/api/v1/users/${encodeURIComponent(userId)}/transferable`))
	},
	transferPassword(groupId, payload) {
		return axios.post(base(`/api/v1/groups/${encodeURIComponent(groupId)}/passwords/transfer`), payload)
	},
}
