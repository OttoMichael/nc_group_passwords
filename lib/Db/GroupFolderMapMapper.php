<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<GroupFolderMap>
 */
class GroupFolderMapMapper extends QBMapper {
	public const TABLE = 'nc_grppw_folder_map';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE, GroupFolderMap::class);
	}

	/**
	 * @throws DoesNotExistException
	 */
	public function findOne(int $groupFolderId, string $userId): GroupFolderMap {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('group_folder_id', $qb->createNamedParameter($groupFolderId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));

		return $this->findEntity($qb);
	}

	/**
	 * @return GroupFolderMap[]
	 */
	public function findByUser(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));

		return $this->findEntities($qb);
	}

	/**
	 * @return GroupFolderMap[]
	 */
	public function findByGroupFolder(int $groupFolderId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('group_folder_id', $qb->createNamedParameter($groupFolderId, IQueryBuilder::PARAM_INT)));

		return $this->findEntities($qb);
	}

	/**
	 * Mappings für alle Folder einer Gruppe für einen User.
	 *
	 * @return GroupFolderMap[]
	 */
	public function findByGroupAndUser(string $groupId, string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('m.*')
			->from($this->getTableName(), 'm')
			->innerJoin('m', GroupFolderMapper::TABLE, 'f', $qb->expr()->eq('m.group_folder_id', 'f.id'))
			->where($qb->expr()->eq('f.group_id', $qb->createNamedParameter($groupId)))
			->andWhere($qb->expr()->eq('m.user_id', $qb->createNamedParameter($userId)));

		return $this->findEntities($qb);
	}

	public function deleteByUser(string $userId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));

		return $qb->executeStatement();
	}

	public function deleteByGroupAndUser(string $groupId, string $userId): int {
		$qb = $this->db->getQueryBuilder();

		$inner = $this->db->getQueryBuilder();
		$inner->select('id')
			->from(GroupFolderMapper::TABLE)
			->where($inner->expr()->eq('group_id', $inner->createNamedParameter($groupId)));
		$folderIds = array_column($inner->executeQuery()->fetchAll(), 'id');

		if (empty($folderIds)) {
			return 0;
		}

		$qb->delete($this->getTableName())
			->where($qb->expr()->in('group_folder_id', $qb->createNamedParameter(array_map('intval', $folderIds), IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));

		return $qb->executeStatement();
	}

	public function deleteByGroupFolder(int $groupFolderId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('group_folder_id', $qb->createNamedParameter($groupFolderId, IQueryBuilder::PARAM_INT)));

		return $qb->executeStatement();
	}

	/**
	 * Override: composite PK (group_folder_id, user_id) — kein numerischer id-Spalte.
	 */
	public function delete(Entity $entity): Entity {
		if (!$entity instanceof GroupFolderMap) {
			throw new \InvalidArgumentException('Expected GroupFolderMap');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('group_folder_id', $qb->createNamedParameter($entity->getGroupFolderId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($entity->getUserId())));
		$qb->executeStatement();
		return $entity;
	}
}
