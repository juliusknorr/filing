<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version0130Date20261223180000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('filing_documents')) {
			return null;
		}
		$table = $schema->createTable('filing_documents');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['length' => 64, 'notnull' => true]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('revision', Types::STRING, ['length' => 128, 'default' => '']);
		$table->addColumn('state', Types::STRING, ['length' => 16, 'default' => 'pending']);
		foreach (['body', 'metadata', 'overrides'] as $name) {
			$table->addColumn($name, Types::TEXT, ['notnull' => false]);
		}
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['user_id', 'file_id'], 'filing_doc_user');
		$table->addIndex(['user_id', 'state', 'id'], 'filing_doc_queue');
		return $schema;
	}
}
