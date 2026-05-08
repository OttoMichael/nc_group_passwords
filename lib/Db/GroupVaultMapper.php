<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<GroupVault>
 */
class GroupVaultMapper extends QBMapper {
	public const TABLE = 'nc_grppw_vaults';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE, GroupVault::class);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findByGroupId(string $groupId): GroupVault {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)));

		return $this->findEntity($qb);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findByServiceUserId(string $serviceUserId): GroupVault {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('service_user_id', $qb->createNamedParameter($serviceUserId)));

		return $this->findEntity($qb);
	}

	/**
	 * @return GroupVault[]
	 */
	public function findAllEnabled(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('enabled', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));

		return $this->findEntities($qb);
	}

	/**
	 * @return GroupVault[]
	 */
	public function findAllVaults(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName());

		return $this->findEntities($qb);
	}

	/**
	 * Override: PK ist `group_id`, nicht `id`. Standard-QBMapper::update sucht
	 * nach `$entity->id` und wirft sonst.
	 */
	public function update(Entity $entity): Entity {
		if (!$entity instanceof GroupVault) {
			throw new \InvalidArgumentException('Expected GroupVault');
		}

		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->where($qb->expr()->eq('group_id', $qb->createNamedParameter($entity->getGroupId())));

		$paramTypeMap = [
			'enabled' => IQueryBuilder::PARAM_BOOL,
			'createdAt' => IQueryBuilder::PARAM_DATE,
		];

		foreach ($entity->getUpdatedFields() as $property => $_) {
			if ($property === 'groupId') {
				continue;
			}
			$column = $entity->propertyToColumn($property);
			$getter = 'get' . ucfirst($property);
			$value = $entity->$getter();
			$type = $paramTypeMap[$property] ?? IQueryBuilder::PARAM_STR;
			$qb->set($column, $qb->createNamedParameter($value, $type));
		}

		$qb->executeStatement();
		return $entity;
	}

	public function delete(Entity $entity): Entity {
		if (!$entity instanceof GroupVault) {
			throw new \InvalidArgumentException('Expected GroupVault');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('group_id', $qb->createNamedParameter($entity->getGroupId())));
		$qb->executeStatement();
		return $entity;
	}
}
