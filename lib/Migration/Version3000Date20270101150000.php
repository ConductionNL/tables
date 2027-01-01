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
 * Gives every existing application (context) share the four data rights.
 *
 * The rights of a recipient on a node of an application are the node's own
 * permissions limited by the rights on the recipient's share. Shares made
 * before that rule carry no rights, so they get read, create, update and
 * delete and every recipient keeps exactly what the node permissions gave
 * them. The manage flag stays off: it would make the recipient a manager of
 * the application itself, and managing a node is decided by the node.
 */
class Version3000Date20270101150000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $connection,
	) {
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update('tables_shares')
			->set('permission_read', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
			->set('permission_create', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
			->set('permission_update', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
			->set('permission_delete', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('node_type', $qb->createNamedParameter('context')))
			->andWhere($qb->expr()->eq('permission_read', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
			->andWhere($qb->expr()->eq('permission_create', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
			->andWhere($qb->expr()->eq('permission_update', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
			->andWhere($qb->expr()->eq('permission_delete', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
			->andWhere($qb->expr()->eq('permission_manage', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)));
		$changed = $qb->executeStatement();
		$output->info('Application shares given the data rights: ' . $changed);
	}
}
