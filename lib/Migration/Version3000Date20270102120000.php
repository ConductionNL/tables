<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use Closure;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Clears the manage flag of every application (context) share. An application
 * share never gives manage, so the stored flag only misleads what reads it,
 * such as the admin share review. The data flags stay as they are.
 */
class Version3000Date20270102120000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $connection,
	) {
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update('tables_shares')
			->set('permission_manage', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('node_type', $qb->createNamedParameter('context')))
			->andWhere($qb->expr()->eq('permission_manage', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
		$changed = $qb->executeStatement();
		$output->info('Application shares whose manage flag was cleared: ' . $changed);
	}
}
