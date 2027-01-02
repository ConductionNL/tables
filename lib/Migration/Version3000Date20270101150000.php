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
 * Gives every existing application (context) share without data rights the
 * four data rights.
 *
 * The rights of a recipient on a node of an application are the node's own
 * permissions limited by the rights on the recipient's share. Shares made
 * before that rule carry no data rights (false or unset), so they get read,
 * create, update and delete and every recipient keeps exactly what the node
 * permissions gave them. The manage flag of the shares it changes is cleared
 * as well; Version3000Date20270102120000 clears it on every other application
 * share.
 */
class Version3000Date20270101150000 extends SimpleMigrationStep {
	private const DATA_FLAGS = ['permission_read', 'permission_create', 'permission_update', 'permission_delete'];

	public function __construct(
		private IDBConnection $connection,
	) {
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->update('tables_shares')
			->set('permission_manage', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('node_type', $qb->createNamedParameter('context')));
		foreach (self::DATA_FLAGS as $flag) {
			$qb->set($flag, $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
				->andWhere($qb->expr()->orX(
					$qb->expr()->isNull($flag),
					$qb->expr()->eq($flag, $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)),
				));
		}
		$changed = $qb->executeStatement();
		$output->info('Application shares given the data rights: ' . $changed);
	}
}
