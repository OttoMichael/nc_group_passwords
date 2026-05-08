<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Db;

use DateTimeImmutable;
use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method string getPasswordId()
 * @method void setPasswordId(string $passwordId)
 * @method string getGroupId()
 * @method void setGroupId(string $groupId)
 * @method int|null getGroupFolderId()
 * @method void setGroupFolderId(?int $groupFolderId)
 * @method string getAddedBy()
 * @method void setAddedBy(string $addedBy)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 */
class GroupAssignment extends Entity implements JsonSerializable {
	protected string $passwordId = '';
	protected string $groupId = '';
	protected ?int $groupFolderId = null;
	protected string $addedBy = '';
	protected ?\DateTime $createdAt = null;

	public function __construct() {
		$this->addType('passwordId', 'string');
		$this->addType('groupId', 'string');
		$this->addType('groupFolderId', 'integer');
		$this->addType('addedBy', 'string');
		$this->addType('createdAt', 'datetime');
	}

	public function jsonSerialize(): array {
		return [
			'passwordId' => $this->getPasswordId(),
			'groupId' => $this->getGroupId(),
			'groupFolderId' => $this->getGroupFolderId(),
			'addedBy' => $this->getAddedBy(),
			'createdAt' => $this->getCreatedAt()?->format(DateTimeImmutable::ATOM),
		];
	}
}
