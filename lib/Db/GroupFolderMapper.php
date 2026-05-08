<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<GroupFolder>
 */
class GroupFolderMapper extends QBMapper {
	public const TABLE = 'nc_grppw_folders';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE, GroupFolder::class);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findById(int $id): GroupFolder {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		return $this->findEntity($qb);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findByServiceFolderId(string $serviceFolderId): GroupFolder {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('service_folder_id', $qb->createNamedParameter($serviceFolderId)));

		return $this->findEntity($qb);
	}

	/**
	 * @return GroupFolder[]
	 */
	public function findByGroup(string $groupId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)));

		return $this->findEntities($qb);
	}

	/**
	 * Top-level folders of a group (parent_id IS NULL).
	 *
	 * @return GroupFolder[]
	 */
	public function findRootsByGroup(string $groupId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)))
			->andWhere($qb->expr()->isNull('parent_id'));

		return $this->findEntities($qb);
	}

	/**
	 * @return GroupFolder[]
	 */
	public function findChildren(int $parentId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('parent_id', $qb->createNamedParameter($parentId, IQueryBuilder::PARAM_INT)));

		return $this->findEntities($qb);
	}

	public function deleteByGroup(string $groupId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)));

		return $qb->executeStatement();
	}
}
