<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Service;

use DateTime;
use OCA\NCGroupPasswords\AppInfo\Application;
use OCA\NCGroupPasswords\Db\GroupVault;
use OCA\NCGroupPasswords\Db\GroupVaultMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * Lifecycle des Vault-Service-Accounts pro Gruppe.
 *
 * Konvention: User-ID = `group_vault_<sha1(groupId)[:12]>_<random[:4]>`.
 * - Hash der Group-ID, weil Group-IDs Sonderzeichen enthalten können, die in
 *   NC-User-IDs verboten sind, und weil die User-ID auf 64 Zeichen begrenzt ist.
 * - Random-Suffix, damit nach einem `destroyVault()` ein erneutes
 *   `getOrCreateVault()` einen frischen Namen bekommt — die Passwords-App
 *   `BeforeUserCreatedListener` blockt sonst den exakt gleichen
 *   Username für ~6h ("queued for deletion").
 * - Mapping ist nicht mehr aus der Group-ID ableitbar; die Wahrheit liegt
 *   in der `nc_grppw_vaults`-Tabelle.
 *
 * Login wird durch `setEnabled(false)` blockiert. Das Passwort wird zufällig
 * generiert und nicht persistiert — wir loggen den Account nie ein. Falls
 * doch einmal nötig: per `occ user:resetpassword` neu setzen.
 */
class ServiceAccountService {

	private const HASH_PREFIX_LEN = 12;
	private const RANDOM_SUFFIX_LEN = 4;
	private const RANDOM_PASSWORD_LEN = 64;

	public function __construct(
		private GroupVaultMapper $vaultMapper,
		private IUserManager $userManager,
		private ISecureRandom $secureRandom,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Generiert eine frische Service-User-ID für eine Gruppe. NICHT deterministisch:
	 * jeder Aufruf liefert ein anderes Suffix. Bestehende Vaults werden
	 * über die `nc_grppw_vaults`-Tabelle nachgeschlagen, nicht rekonstruiert.
	 */
	private function generateServiceUserId(string $groupId): string {
		$hash = substr(sha1($groupId), 0, self::HASH_PREFIX_LEN);
		$suffix = strtolower(bin2hex(random_bytes((int)ceil(self::RANDOM_SUFFIX_LEN / 2))));
		$suffix = substr($suffix, 0, self::RANDOM_SUFFIX_LEN);
		return Application::SERVICE_ACCOUNT_PREFIX . $hash . '_' . $suffix;
	}

	/**
	 * Existiert ein Vault für diese Gruppe?
	 */
	public function vaultExists(string $groupId): bool {
		try {
			$this->vaultMapper->findByGroupId($groupId);
			return true;
		} catch (DoesNotExistException) {
			return false;
		}
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function getVault(string $groupId): GroupVault {
		return $this->vaultMapper->findByGroupId($groupId);
	}

	/**
	 * Liefert den NC-IUser des Service-Accounts.
	 *
	 * @throws DoesNotExistException
	 * @throws ServiceAccountException Wenn DB-Eintrag existiert, NC-User aber nicht (Inkonsistenz)
	 */
	public function getVaultUser(string $groupId): IUser {
		$vault = $this->getVault($groupId);
		$user = $this->userManager->get($vault->getServiceUserId());

		if ($user === null) {
			throw new ServiceAccountException(sprintf(
				'Vault user "%s" für Gruppe "%s" steht in DB, existiert aber nicht in NC.',
				$vault->getServiceUserId(),
				$groupId,
			));
		}

		return $user;
	}

	/**
	 * Idempotent: legt Vault an, falls keiner existiert. Sonst returnt vorhandenen.
	 *
	 * @param string $groupId         NC-Group-ID
	 * @param string $groupDisplayName Anzeigename, der im NC-User-Profil als "[Vault] xy" landet
	 * @param string $createdByUserId Admin, der die Aktion auslöst (Audit)
	 *
	 * @throws ServiceAccountException
	 */
	public function getOrCreateVault(string $groupId, string $groupDisplayName, string $createdByUserId): GroupVault {
		try {
			return $this->getVault($groupId);
		} catch (DoesNotExistException) {
			// Fall-through to creation
		}

		// Frische User-ID — bei vorherigem Teardown ist die alte vermutlich noch
		// in der Passwords-App-Lösch-Queue. Bei Kollision (extrem unwahrscheinlich
		// bei 4-Zeichen-Suffix, aber möglich) regeneriert die Schleife.
		$serviceUserId = $this->generateServiceUserId($groupId);
		$attempts = 0;
		while ($this->userManager->get($serviceUserId) !== null && $attempts < 5) {
			$serviceUserId = $this->generateServiceUserId($groupId);
			$attempts++;
		}

		$user = $this->createNcUser($serviceUserId, $groupDisplayName);

		$vault = new GroupVault();
		$vault->setGroupId($groupId);
		$vault->setServiceUserId($user->getUID());
		$vault->setEnabled(true);
		$vault->setCreatedAt(new DateTime());
		$vault->setCreatedBy($createdByUserId);

		return $this->vaultMapper->insert($vault);
	}

	/**
	 * Vault temporär stilllegen — Daten bleiben, aber Sync-Operationen ignorieren ihn.
	 *
	 * @throws DoesNotExistException
	 */
	public function disableVault(string $groupId): GroupVault {
		$vault = $this->getVault($groupId);
		$vault->setEnabled(false);
		return $this->vaultMapper->update($vault);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function enableVault(string $groupId): GroupVault {
		$vault = $this->getVault($groupId);
		$vault->setEnabled(true);
		return $this->vaultMapper->update($vault);
	}

	/**
	 * Vault inkl. NC-User restlos entfernen.
	 *
	 * Aufrufer ist verantwortlich, vorher Shares/Folders/Assignments zu cleanen.
	 *
	 * @throws ServiceAccountException
	 */
	public function destroyVault(string $groupId): void {
		try {
			$vault = $this->getVault($groupId);
		} catch (DoesNotExistException) {
			$this->logger->warning('destroyVault called but vault not found', [
				'app' => Application::APP_ID,
				'groupId' => $groupId,
			]);
			return;
		}

		$user = $this->userManager->get($vault->getServiceUserId());
		if ($user !== null) {
			if (!$user->delete()) {
				throw new ServiceAccountException(sprintf(
					'NC-User "%s" konnte nicht gelöscht werden.',
					$vault->getServiceUserId(),
				));
			}
		}

		$this->vaultMapper->delete($vault);
	}

	private function createNcUser(string $serviceUserId, string $groupDisplayName): IUser {
		$randomPassword = $this->secureRandom->generate(
			self::RANDOM_PASSWORD_LEN,
			ISecureRandom::CHAR_ALPHANUMERIC . ISecureRandom::CHAR_SYMBOLS,
		);

		$user = $this->userManager->createUser($serviceUserId, $randomPassword);
		if ($user === false) {
			throw new ServiceAccountException(sprintf(
				'Konnte NC-User "%s" nicht anlegen.',
				$serviceUserId,
			));
		}

		$user->setDisplayName('[Vault] ' . $groupDisplayName);
		// Kein E-Mail. Login blockieren via disabled.
		$user->setEnabled(false);

		$this->logger->info('Created vault service account', [
			'app' => Application::APP_ID,
			'serviceUserId' => $serviceUserId,
			'displayName' => $user->getDisplayName(),
		]);

		return $user;
	}
}
