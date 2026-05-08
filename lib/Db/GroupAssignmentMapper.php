<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<GroupAssignment>
 */
class GroupAssignmentMapper extends QBMapper {
	public const TABLE = 'nc_grppw_assignments';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE, GroupAssignment::class);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findOne(string $passwordId, string $groupId): GroupAssignment {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('password_id', $qb->createNamedParameter($passwordId)))
			->andWhere($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)));

		return $this->findEntity($qb);
	}

	/**
	 * @return GroupAssignment[]
	 */
	public function findByGroup(string $groupId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)));

		return $this->findEntities($qb);
	}

	/**
	 * @return GroupAssignment[]
	 */
	public function findByGroupFolder(int $groupFolderId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('group_folder_id', $qb->createNamedParameter($groupFolderId, IQueryBuilder::PARAM_INT)));

		return $this->findEntities($qb);
	}

	/**
	 * @return GroupAssignment[]
	 */
	public function findByPassword(string $passwordId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('password_id', $qb->createNamedParameter($passwordId)));

		return $this->findEntities($qb);
	}

	public function deleteByGroup(string $groupId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)));

		return $qb->executeStatement();
	}

	public function deleteByPassword(string $passwordId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('password_id', $qb->createNamedParameter($passwordId)));

		return $qb->executeStatement();
	}

	public function deleteOne(string $passwordId, string $groupId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('password_id', $qb->createNamedParameter($passwordId)))
			->andWhere($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)));

		return $qb->executeStatement();
	}

	/**
	 * Override: composite PK (password_id, group_id) — kein numerischer id-Spalte.
	 */
	public function update(Entity $entity): Entity {
		if (!$entity instanceof GroupAssignment) {
			throw new \InvalidArgumentException('Expected GroupAssignment');
		}

		$paramTypeMap = [
			'groupFolderId' => IQueryBuilder::PARAM_INT,
		];

		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->where($qb->expr()->eq('password_id', $qb->createNamedParameter($entity->getPasswordId())))
			->andWhere($qb->expr()->eq('group_id', $qb->createNamedParameter($entity->getGroupId())));

		foreach ($entity->getUpdatedFields() as $property => $_) {
			if (in_array($property, ['passwordId', 'groupId'], true)) {
				continue;
			}
			$column = $entity->propertyToColumn($property);
			$getter = 'get' . ucfirst($property);
			$type = $paramTypeMap[$property] ?? IQueryBuilder::PARAM_STR;
			$qb->set($column, $qb->createNamedParameter($entity->$getter(), $type));
		}

		$qb->executeStatement();
		return $entity;
	}

	public function delete(Entity $entity): Entity {
		if (!$entity instanceof GroupAssignment) {
			throw new \InvalidArgumentException('Expected GroupAssignment');
		}
		$this->deleteOne($entity->getPasswordId(), $entity->getGroupId());
		return $entity;
	}
}
