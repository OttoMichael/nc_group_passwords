<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Db;

use DateTimeImmutable;
use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method int getGroupFolderId()
 * @method void setGroupFolderId(int $groupFolderId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getUserFolderId()
 * @method void setUserFolderId(string $userFolderId)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 */
class GroupFolderMap extends Entity implements JsonSerializable {
	protected int $groupFolderId = 0;
	protected string $userId = '';
	protected string $userFolderId = '';
	protected ?\DateTime $createdAt = null;

	public function __construct() {
		$this->addType('groupFolderId', 'integer');
		$this->addType('userId', 'string');
		$this->addType('userFolderId', 'string');
		$this->addType('createdAt', 'datetime');
	}

	public function jsonSerialize(): array {
		return [
			'groupFolderId' => $this->getGroupFolderId(),
			'userId' => $this->getUserId(),
			'userFolderId' => $this->getUserFolderId(),
			'createdAt' => $this->getCreatedAt()?->format(DateTimeImmutable::ATOM),
		];
	}
}
