<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

// Finds duplicates by content (digest) and by sender and reference (twin). Null never matches.
class Version0150Date20261223223000 extends SimpleMigrationStep {
	public function __construct(private IDBConnection $db) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$table = $schema->getTable('filing_documents');
		if ($table->hasColumn('digest')) {
			return null;
		}
		foreach (['digest', 'twin'] as $name) {
			$table->addColumn($name, Types::STRING, ['length' => 64, 'notnull' => false]);
			$table->addIndex(['user_id', $name], 'filing_doc_' . $name);
		}
		return $schema;
	}

	/** Queues finished rows. The worker fills the new columns without extracting text again. */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$q = $this->db->getQueryBuilder();
		$q->update('filing_documents')->set('due', $q->createNamedParameter(0))
			->where($q->expr()->in('state', $q->createNamedParameter(['ready', 'failed'], IQueryBuilder::PARAM_STR_ARRAY)))
			->executeStatement();
	}
}
