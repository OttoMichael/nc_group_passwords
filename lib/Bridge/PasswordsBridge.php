<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Bridge;

use OCA\Passwords\Db\AbstractMapper;
use OCA\Passwords\Db\Folder;
use OCA\Passwords\Db\FolderRevision;
use OCA\Passwords\Db\Keychain;
use OCA\Passwords\Db\Password;
use OCA\Passwords\Db\Share;
use OCA\Passwords\Services\EncryptionService;
use OCA\Passwords\Services\EnvironmentService;
use OCA\Passwords\Services\Object\AbstractService;
use OCA\Passwords\Services\Object\FolderRevisionService;
use OCA\Passwords\Services\Object\FolderService;
use OCA\Passwords\Services\Object\KeychainService;
use OCA\Passwords\Services\Object\PasswordRevisionService;
use OCA\Passwords\Services\Object\PasswordService;
use OCA\Passwords\Services\Object\ShareService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * Anti-Corruption-Layer um die Passwords-App.
 *
 * Single Point of Change für alle Aufrufe gegen `OCA\Passwords\Services\*`.
 * Bündelt Folder-, Password- und Share-Operationen und kapselt das
 * 2-stufige Model-/Revision-Pattern. Erlaubt explizit Owner-Override
 * (Vault-User als Owner statt Session-User), indem nach `create()`
 * der `userId`-Setter auf der Entity vor `save()` aufgerufen wird.
 *
 * Voraussetzungen:
 * - Passwords-App ist installiert und ihre Klassen autoloaded.
 * - Aufrufer hat Berechtigung im NC-Sinn (z.B. Admin-Settings).
 */
class PasswordsBridge {

	public function __construct(
		private FolderService $folderService,
		private FolderRevisionService $folderRevisionService,
		private PasswordService $passwordService,
		private PasswordRevisionService $passwordRevisionService,
		private ShareService $shareService,
		private KeychainService $keychainService,
		private EnvironmentService $environment,
		private IUserManager $userManager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Führt einen Closure unter der Identität eines Ziel-Users aus.
	 *
	 * Hintergrund: Cross-User-Operationen (z.B. ein Passwort im Namen vom
	 * Service-Account anlegen, während wir als Admin eingeloggt sind) sind
	 * in der Passwords-App über zwei Layer geschützt:
	 *
	 * 1. `SseV3Encryption::getUserKey()` wirft, wenn `current.userId !==
	 *    $userId` und der App-Mode nicht `MODE_GLOBAL` ist.
	 * 2. `ConfigurationService::getUserId()` wirft, wenn `current.userId !==
	 *    $user`. KEIN MODE_GLOBAL-Bypass.
	 *
	 * Damit Cross-User-Operationen aus einem normalen HTTP-Request
	 * funktionieren (Admin → Service-Account), setzen wir per Reflection
	 * temporär:
	 *  - `EnvironmentService::$appMode = MODE_GLOBAL`
	 *  - `EnvironmentService::$userId = $targetUserId`
	 *  - `AbstractService::$userId = $targetUserId` auf jedem injizierten
	 *    Passwords-Service (die haben die userId zur Konstruktionszeit
	 *    gecached und greifen sie darüber)
	 *
	 * Single Point of Hack. Wenn die Passwords-App ihre Authority-Layer
	 * ändert, fällt es hier auf — wir sehen sofort welche Prüfung greift.
	 *
	 * @template T
	 * @param string         $targetUserId Service-Account, in dessen Namen wir agieren
	 * @param callable(): T  $action
	 * @return T
	 */
	public function runAsUser(string $targetUserId, callable $action) {
		$targetUser = $this->userManager->get($targetUserId);
		if ($targetUser === null) {
			throw new \RuntimeException("Target user '$targetUserId' not found");
		}

		$envReflection = new ReflectionClass(EnvironmentService::class);

		$appModeProp = $envReflection->getProperty('appMode');
		$appModeProp->setAccessible(true);
		$prevAppMode = $appModeProp->getValue($this->environment);

		$userProp = $envReflection->getProperty('user');
		$userProp->setAccessible(true);
		$hadUser = $userProp->isInitialized($this->environment);
		$prevUser = $hadUser ? $userProp->getValue($this->environment) : null;

		$serviceUserIdProp = (new ReflectionClass(AbstractService::class))->getProperty('userId');
		$serviceUserIdProp->setAccessible(true);

		$mapperUserIdProp = (new ReflectionClass(AbstractMapper::class))->getProperty('userId');
		$mapperUserIdProp->setAccessible(true);

		$mapperCacheProp = (new ReflectionClass(AbstractMapper::class))->getProperty('entityCache');
		$mapperCacheProp->setAccessible(true);

		$serviceMapperProp = (new ReflectionClass(AbstractService::class))->getProperty('mapper');
		$serviceMapperProp->setAccessible(true);

		$services = [
			$this->folderService,
			$this->folderRevisionService,
			$this->passwordService,
			$this->passwordRevisionService,
			$this->shareService,
			$this->keychainService,
		];

		$prevServiceUserIds = [];
		$prevMapperUserIds = [];
		$mappers = [];
		foreach ($services as $i => $service) {
			$prevServiceUserIds[$i] = $serviceUserIdProp->getValue($service);
			$mapper = $serviceMapperProp->getValue($service);
			$mappers[$i] = $mapper;
			if ($mapper instanceof AbstractMapper) {
				$prevMapperUserIds[$i] = $mapperUserIdProp->getValue($mapper);
			}
		}

		$appModeProp->setValue($this->environment, EnvironmentService::MODE_GLOBAL);
		$userProp->setValue($this->environment, $targetUser);
		foreach ($services as $i => $service) {
			$serviceUserIdProp->setValue($service, $targetUserId);
			if ($mappers[$i] instanceof AbstractMapper) {
				$mapperUserIdProp->setValue($mappers[$i], $targetUserId);
				// Cache flush — sonst sieht der Mapper alte Entitäten unter
				// vorigem User-Filter, die zur neuen Identität nicht passen.
				$mapperCacheProp->setValue($mappers[$i], []);
			}
		}

		try {
			return $action();
		} finally {
			$appModeProp->setValue($this->environment, $prevAppMode);
			if ($hadUser && $prevUser !== null) {
				$userProp->setValue($this->environment, $prevUser);
			}
			foreach ($services as $i => $service) {
				$serviceUserIdProp->setValue($service, $prevServiceUserIds[$i]);
				if ($mappers[$i] instanceof AbstractMapper && isset($prevMapperUserIds[$i])) {
					$mapperUserIdProp->setValue($mappers[$i], $prevMapperUserIds[$i]);
				}
			}
		}
	}

	// =========================================================================
	// READ
	// =========================================================================

	/**
	 * @return Folder[]
	 */
	public function findFoldersByOwner(string $userId): array {
		return $this->folderService->findAll($userId);
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	public function findFolder(string $uuid): Folder {
		return $this->folderService->findByUuid($uuid);
	}

	/**
	 * @return Password[]
	 */
	public function findPasswordsByOwner(string $userId): array {
		return $this->passwordService->findByUserId($userId);
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	public function findPassword(string $uuid): Password {
		return $this->passwordService->findByUuid($uuid);
	}

	/**
	 * Liest ein Passwort inkl. aktueller (entschlüsselter) Revision unter der
	 * Owner-Identität. Wird für Migration in den Vault gebraucht.
	 *
	 * Bei CSE-encrypted Passwörtern ist `plaintext` der CSE-Cipher (Server kann
	 * nicht entschlüsseln) — der Caller muss `isCse` prüfen.
	 *
	 * @return array{
	 *     password: Password,
	 *     isCse: bool,
	 *     plaintext: string,
	 *     username: string,
	 *     url: string,
	 *     notes: string,
	 *     label: string,
	 *     customFields: string,
	 *     folder: string
	 * }
	 */
	public function readPasswordAs(string $ownerUserId, string $passwordUuid): array {
		return $this->runAsUser($ownerUserId, function () use ($passwordUuid) {
			$password = $this->passwordService->findByUuid($passwordUuid);
			$revision = $this->passwordRevisionService->findCurrentRevisionByModel($passwordUuid, true);
			return [
				'password' => $password,
				'isCse' => $revision->getCseType() !== EncryptionService::DEFAULT_CSE_ENCRYPTION,
				'plaintext' => $revision->getPassword(),
				'username' => $revision->getUsername(),
				'url' => $revision->getUrl(),
				'notes' => $revision->getNotes(),
				'label' => $revision->getLabel(),
				'customFields' => $revision->getCustomFields(),
				'folder' => $revision->getFolder(),
			];
		});
	}

	/**
	 * Listet alle Passwörter eines Users, die SSE-encrypted sind und damit
	 * server-side migrierbar. Filter wird via aktuelle Revision aufgelöst —
	 * für sehr viele Passwörter teuer; für MVP akzeptabel.
	 *
	 * @return array<int, array{uuid:string, label:string, folder:string}>
	 */
	public function listMigratablePasswords(string $ownerUserId): array {
		return $this->runAsUser($ownerUserId, function () use ($ownerUserId) {
			$out = [];
			foreach ($this->passwordService->findByUserId($ownerUserId) as $password) {
				try {
					$revision = $this->passwordRevisionService->findCurrentRevisionByModel($password->getUuid(), true);
				} catch (\Throwable $e) {
					$this->logger->warning('Skipping password during listMigratable', [
						'app' => 'nc_group_passwords',
						'uuid' => $password->getUuid(),
						'exception' => $e->getMessage(),
					]);
					continue;
				}
				if ($revision->getCseType() !== EncryptionService::DEFAULT_CSE_ENCRYPTION) {
					continue; // CSE — nicht server-side migrierbar
				}
				$out[] = [
					'uuid' => $password->getUuid(),
					'label' => $revision->getLabel(),
					'folder' => $revision->getFolder(),
				];
			}
			return $out;
		});
	}

	/**
	 * @return Share[]
	 */
	public function findSharesBySourcePassword(string $passwordUuid): array {
		return $this->shareService->findBySourcePassword($passwordUuid);
	}

	/**
	 * Findet Shares unter der Identität eines Owner-Users — umgeht den
	 * AbstractMapper::user_id-Filter, der Cross-User-Reads blockiert.
	 *
	 * @return Share[]
	 */
	public function findSharesAsUser(string $ownerUserId, string $passwordUuid): array {
		return $this->runAsUser($ownerUserId, function () use ($passwordUuid) {
			return $this->shareService->findBySourcePassword($passwordUuid);
		});
	}

	public function findShareByPasswordAndReceiver(string $passwordUuid, string $receiverUserId): ?Share {
		try {
			return $this->shareService->findBySourcePasswordAndReceiver($passwordUuid, $receiverUserId);
		} catch (DoesNotExistException) {
			// Passwords-App-Bug: Service deklariert nullable, Mapper wirft trotzdem.
			return null;
		}
	}

	// =========================================================================
	// FOLDER WRITE (Owner-Override-fähig)
	// =========================================================================

	/**
	 * Legt einen Folder im Namen des angegebenen Owner-Users an.
	 *
	 * Der Folder ist initial leer (kein CSE/SSE Inhalt) und wird mit einer
	 * Initial-Revision verknüpft. Returnt die Folder-UUID.
	 *
	 * @param string      $ownerUserId Vault-Service-Account oder normaler User
	 * @param string      $label       Anzeigename
	 * @param string|null $parentUuid  null = Root (Home)
	 */
	public function createFolderAs(string $ownerUserId, string $label, ?string $parentUuid = null): string {
		return $this->runAsUser($ownerUserId, function () use ($ownerUserId, $label, $parentUuid) {
			$model = $this->folderService->create();
			$model->setUserId($ownerUserId);

			$revision = $this->folderRevisionService->create(
				$model->getUuid(),
				$label,
				$parentUuid ?? FolderService::BASE_FOLDER_UUID,
				'',
				EncryptionService::DEFAULT_CSE_ENCRYPTION,
				time(),
				false,
				false,
				false,
			);
			$revision->setUserId($ownerUserId);
			$this->folderRevisionService->save($revision);

			$this->folderService->setRevision($model, $revision);

			return $model->getUuid();
		});
	}

	/**
	 * Benennt einen Folder um (oder verschiebt ihn) — angelegt im Namen des
	 * Folder-Owner-Users (= aktueller Owner des Folders, NICHT des
	 * aufrufenden Admins). Erstellt eine neue Revision auf dem bestehenden
	 * Folder-Model und verknüpft sie.
	 *
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	public function updateFolderLabelOrParent(string $ownerUserId, string $folderUuid, ?string $newLabel = null, ?string $newParentUuid = null): void {
		$this->runAsUser($ownerUserId, function () use ($ownerUserId, $folderUuid, $newLabel, $newParentUuid) {
			$folder = $this->folderService->findByUuid($folderUuid);
			$current = $this->folderRevisionService->findCurrentRevisionByModel($folderUuid);

			$revision = $this->folderRevisionService->create(
				$folderUuid,
				$newLabel ?? $current->getLabel(),
				$newParentUuid ?? $current->getParent(),
				$current->getCseKey(),
				$current->getCseType(),
				time(),
				$current->getHidden(),
				$current->getTrashed(),
				$current->getFavorite(),
			);
			$revision->setUserId($ownerUserId);
			$this->folderRevisionService->save($revision);
			$this->folderService->setRevision($folder, $revision);
		});
	}

	/**
	 * Markiert einen Folder als gelöscht (soft delete).
	 *
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	public function deleteFolder(string $ownerUserId, string $folderUuid): void {
		$this->runAsUser($ownerUserId, function () use ($folderUuid) {
			$folder = $this->folderService->findByUuid($folderUuid);
			$this->folderService->delete($folder);
		});
	}

	// =========================================================================
	// PASSWORD WRITE (Owner-Override-fähig)
	// =========================================================================

	/**
	 * Legt ein neues Passwort im Namen des angegebenen Owners (Vault-Account) an.
	 *
	 * Klartext kommt rein, Server speichert SSE-encrypted (kein CSE — der
	 * Service-Account kann keine clientseitige Krypto initialisieren).
	 *
	 * @return string UUID des neuen Passworts
	 */
	public function createPasswordAs(
		string $ownerUserId,
		string $passwordPlaintext,
		string $label,
		string $username = '',
		string $url = '',
		string $notes = '',
		?string $folderUuid = null,
		string $customFields = '',
	): string {
		return $this->runAsUser($ownerUserId, function () use ($ownerUserId, $passwordPlaintext, $label, $username, $url, $notes, $folderUuid, $customFields) {
			$model = $this->passwordService->create();
			$model->setUserId($ownerUserId);

			$revision = $this->passwordRevisionService->create(
				$model->getUuid(),
				$passwordPlaintext,
				$username,
				'',
				EncryptionService::DEFAULT_CSE_ENCRYPTION,
				sha1($passwordPlaintext),
				$label,
				$url,
				$notes,
				$customFields,
				$folderUuid ?? FolderService::BASE_FOLDER_UUID,
				time(),
				false,
				false,
				false,
			);
			$revision->setUserId($ownerUserId);
			$this->passwordRevisionService->save($revision);

			$this->passwordService->setRevision($model, $revision);

			return $model->getUuid();
		});
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	public function deletePassword(string $ownerUserId, string $passwordUuid): void {
		$this->runAsUser($ownerUserId, function () use ($passwordUuid) {
			$password = $this->passwordService->findByUuid($passwordUuid);
			$this->passwordService->delete($password);
		});
	}

	// =========================================================================
	// SHARE WRITE
	// =========================================================================

	/**
	 * Legt einen User-zu-User-Share an, dessen `userId`-Owner der angegebene
	 * Vault-User ist (NICHT der aktuelle Session-User). Damit überdauert der
	 * Share auch dann, wenn der ursprünglich erstellende Admin gelöscht wird.
	 *
	 * @param string $ownerUserId        Vault-Account, der den Share initiiert
	 * @param string $sourcePasswordUuid Passwort, das geshared wird
	 * @param string $receiverUserId     Ziel-User
	 */
	public function createShareAs(
		string $ownerUserId,
		string $sourcePasswordUuid,
		string $receiverUserId,
		bool $editable = true,
		bool $shareable = true,
		?int $expires = null,
	): string {
		return $this->runAsUser($ownerUserId, function () use ($ownerUserId, $sourcePasswordUuid, $receiverUserId, $editable, $shareable, $expires) {
			$share = $this->shareService->create(
				$sourcePasswordUuid,
				$receiverUserId,
				Share::TYPE_USER,
				$editable,
				$expires,
				$shareable,
			);
			$share->setUserId($ownerUserId);
			$this->shareService->save($share);

			return $share->getUuid();
		});
	}

	public function updateShareEditable(string $ownerUserId, string $shareUuid, bool $editable): void {
		$this->runAsUser($ownerUserId, function () use ($shareUuid, $editable) {
			$share = $this->shareService->findByUuid($shareUuid);
			$share->setEditable($editable);
			$this->shareService->save($share);
		});
	}

	public function deleteShare(string $ownerUserId, string $shareUuid): void {
		$this->runAsUser($ownerUserId, function () use ($shareUuid) {
			$share = $this->shareService->findByUuid($shareUuid);
			$this->shareService->delete($share);
		});
	}

	// =========================================================================
	// E2E / CSE Detection
	// =========================================================================

	/**
	 * Prüft, ob ein User clientseitige Verschlüsselung (CSEv1r1) aktiviert hat.
	 *
	 * Indikator: Es existiert ein Keychain vom Typ `CSEv1r1` für den User.
	 * Solange das nicht der Fall ist, kann der Server selbst SSE-Shares anlegen.
	 */
	public function hasCseEnabled(string $userId): bool {
		try {
			$keychains = $this->keychainService->findByUserId($userId);
		} catch (\Throwable $e) {
			$this->logger->warning('CSE keychain lookup failed', ['app' => 'nc_group_passwords', 'userId' => $userId, 'exception' => $e]);
			return false;
		}

		foreach ($keychains as $keychain) {
			if ($keychain->getType() === Keychain::TYPE_CSE_V1V1) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Prüft, ob ein konkretes Passwort CSE-encrypted ist.
	 *
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 */
	public function isPasswordCseEncrypted(string $passwordUuid): bool {
		$revision = $this->passwordRevisionService->findCurrentRevisionByModel($passwordUuid);
		return $revision->getCseType() === EncryptionService::CSE_ENCRYPTION_V1R1;
	}
}
