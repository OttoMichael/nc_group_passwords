<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Db;

use DateTimeImmutable;
use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method string getGroupId()
 * @method void setGroupId(string $groupId)
 * @method string getServiceUserId()
 * @method void setServiceUserId(string $serviceUserId)
 * @method bool getEnabled()
 * @method void setEnabled(bool $enabled)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $createdBy)
 */
class GroupVault extends Entity implements JsonSerializable {
	protected string $groupId = '';
	protected string $serviceUserId = '';
	protected bool $enabled = true;
	protected ?\DateTime $createdAt = null;
	protected string $createdBy = '';

	public function __construct() {
		$this->addType('groupId', 'string');
		$this->addType('serviceUserId', 'string');
		$this->addType('enabled', 'boolean');
		$this->addType('createdAt', 'datetime');
		$this->addType('createdBy', 'string');
	}

	public function jsonSerialize(): array {
		return [
			'groupId' => $this->getGroupId(),
			'serviceUserId' => $this->getServiceUserId(),
			'enabled' => $this->getEnabled(),
			'createdAt' => $this->getCreatedAt()?->format(DateTimeImmutable::ATOM),
			'createdBy' => $this->getCreatedBy(),
		];
	}
}
