<?php

declare(strict_types=1);

return [
	'routes' => [
		['name' => 'groupVault#listGroups', 'url' => '/api/v1/groups', 'verb' => 'GET'],
		['name' => 'groupVault#setupVault', 'url' => '/api/v1/groups/{groupId}/vault', 'verb' => 'POST'],
		['name' => 'groupVault#teardownVault', 'url' => '/api/v1/groups/{groupId}/vault', 'verb' => 'DELETE'],
		['name' => 'groupVault#enableVault', 'url' => '/api/v1/groups/{groupId}/vault/enable', 'verb' => 'POST'],
		['name' => 'groupVault#disableVault', 'url' => '/api/v1/groups/{groupId}/vault/disable', 'verb' => 'POST'],
		['name' => 'groupVault#listPasswords', 'url' => '/api/v1/groups/{groupId}/passwords', 'verb' => 'GET'],
		['name' => 'groupVault#createPassword', 'url' => '/api/v1/groups/{groupId}/passwords', 'verb' => 'POST'],
		['name' => 'groupVault#deletePassword', 'url' => '/api/v1/groups/{groupId}/passwords/{passwordUuid}', 'verb' => 'DELETE'],
		['name' => 'groupVault#listFolders', 'url' => '/api/v1/groups/{groupId}/folders', 'verb' => 'GET'],
		['name' => 'groupVault#createFolder', 'url' => '/api/v1/groups/{groupId}/folders', 'verb' => 'POST'],
		['name' => 'groupVault#renameFolder', 'url' => '/api/v1/groups/{groupId}/folders/{folderId}', 'verb' => 'PATCH'],
		['name' => 'groupVault#deleteFolder', 'url' => '/api/v1/groups/{groupId}/folders/{folderId}', 'verb' => 'DELETE'],
		['name' => 'groupVault#listTransferable', 'url' => '/api/v1/users/{userId}/transferable', 'verb' => 'GET'],
		['name' => 'groupVault#transferPassword', 'url' => '/api/v1/groups/{groupId}/passwords/transfer', 'verb' => 'POST'],
	],
];
