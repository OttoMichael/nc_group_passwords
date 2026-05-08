<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Db;

use DateTimeImmutable;
use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method string getGroupId()
 * @method void setGroupId(string $groupId)
 * @method int|null getParentId()
 * @method void setParentId(?int $parentId)
 * @method string getName()
 * @method void setName(string $name)
 * @method string getServiceFolderId()
 * @method void setServiceFolderId(string $serviceFolderId)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getUpdatedAt()
 * @method void setUpdatedAt(\DateTime $updatedAt)
 */
class GroupFolder extends Entity implements JsonSerializable {
	protected ?int $parentId = null;
	protected string $groupId = '';
	protected string $name = '';
	protected string $serviceFolderId = '';
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('parentId', 'integer');
		$this->addType('groupId', 'string');
		$this->addType('name', 'string');
		$this->addType('serviceFolderId', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'groupId' => $this->getGroupId(),
			'parentId' => $this->getParentId(),
			'name' => $this->getName(),
			'serviceFolderId' => $this->getServiceFolderId(),
			'createdAt' => $this->getCreatedAt()?->format(DateTimeImmutable::ATOM),
			'updatedAt' => $this->getUpdatedAt()?->format(DateTimeImmutable::ATOM),
		];
	}
}
