<?php

declare(strict_types=1);

namespace OCA\NCGroupPasswords\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Schema-v2 — sauberer Aufbau:
 * - `nc_grppw_folders.id` als echtes BIGINT auto-increment (statt VARCHAR mit
 *   numerischen Strings, die durch das default-int Verhalten der NC-Entity
 *   bei UUID-Setzern zu schlecht reproduzierbaren Werten geführt haben).
 * - Foreign-Key-IDs (folder_map.group_folder_id, assignments.group_folder_id)
 *   ebenfalls BIGINT.
 *
 * MVP-Phase: bestehende Tabellen werden gedroppt. Keine Datenmigration —
 * es gibt produktiv keine relevanten Bestände.
 */
class Version000002Date20260506110000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		// Reihenfolge: erst FKs droppen (folder_map, assignments), dann referenzierte (folders, vaults).
		foreach ([
			'nc_grppw_folder_map',
			'nc_grppw_assignments',
			'nc_grppw_folders',
			'nc_grppw_vaults',
		] as $tableName) {
			if ($schema->hasTable($tableName)) {
				$schema->dropTable($tableName);
			}
		}

		$this->createVaultsTable($schema);
		$this->createFoldersTable($schema);
		$this->createFolderMapTable($schema);
		$this->createAssignmentsTable($schema);

		return $schema;
	}

	private function createVaultsTable(ISchemaWrapper $schema): void {
		$table = $schema->createTable('nc_grppw_vaults');
		$table->addColumn('group_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('service_user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('enabled', Types::BOOLEAN, ['notnull' => true, 'default' => true]);
		$table->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
		$table->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);

		$table->setPrimaryKey(['group_id'], 'grppw_vaults_pk');
		$table->addUniqueIndex(['service_user_id'], 'grppw_vaults_svc');
	}

	private function createFoldersTable(ISchemaWrapper $schema): void {
		$table = $schema->createTable('nc_grppw_folders');
		$table->addColumn('id', Types::BIGINT, [
			'autoincrement' => true,
			'notnull' => true,
			'length' => 20,
			'unsigned' => true,
		]);
		$table->addColumn('group_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('parent_id', Types::BIGINT, [
			'notnull' => false,
			'length' => 20,
			'unsigned' => true,
		]);
		$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
		$table->addColumn('service_folder_id', Types::STRING, ['notnull' => true, 'length' => 36]);
		$table->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
		$table->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);

		$table->setPrimaryKey(['id'], 'grppw_folders_pk');
		$table->addIndex(['group_id'], 'grppw_folders_grp');
		$table->addIndex(['parent_id'], 'grppw_folders_par');
		$table->addUniqueIndex(['service_folder_id'], 'grppw_folders_sfi');
	}

	private function createFolderMapTable(ISchemaWrapper $schema): void {
		$table = $schema->createTable('nc_grppw_folder_map');
		$table->addColumn('group_folder_id', Types::BIGINT, [
			'notnull' => true,
			'length' => 20,
			'unsigned' => true,
		]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('user_folder_id', Types::STRING, ['notnull' => true, 'length' => 36]);
		$table->addColumn('created_at', Types::DATETIME, ['notnull' => true]);

		$table->setPrimaryKey(['group_folder_id', 'user_id'], 'grppw_fmap_pk');
		$table->addIndex(['user_id'], 'grppw_fmap_user');
		$table->addUniqueIndex(['user_folder_id'], 'grppw_fmap_uf');
	}

	private function createAssignmentsTable(ISchemaWrapper $schema): void {
		$table = $schema->createTable('nc_grppw_assignments');
		$table->addColumn('password_id', Types::STRING, ['notnull' => true, 'length' => 36]);
		$table->addColumn('group_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('group_folder_id', Types::BIGINT, [
			'notnull' => false,
			'length' => 20,
			'unsigned' => true,
		]);
		$table->addColumn('added_by', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('created_at', Types::DATETIME, ['notnull' => true]);

		$table->setPrimaryKey(['password_id', 'group_id'], 'grppw_asgn_pk');
		$table->addIndex(['group_id'], 'grppw_asgn_grp');
		$table->addIndex(['group_folder_id'], 'grppw_asgn_fold');
	}
}
