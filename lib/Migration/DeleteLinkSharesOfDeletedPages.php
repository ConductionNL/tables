<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Service\PublicFormService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Deletes the link shares of form pages that no longer exist. Deleting a page or
 * its application deletes its shares too, so this only finds shares left from
 * before that.
 */
class DeleteLinkSharesOfDeletedPages implements IRepairStep {

	public function __construct(
		private readonly IDBConnection $dbc,
	) {
	}

	public function getName(): string {
		return 'Delete the link shares of deleted form pages';
	}

	public function run(IOutput $output): void {
		$select = $this->dbc->getQueryBuilder();
		$select->select('s.id')
			->from('tables_shares', 's')
			->leftJoin('s', 'tables_applications_page', 'p', $select->expr()->eq('p.id', 's.node_id'))
			->where($select->expr()->eq('s.node_type', $select->createNamedParameter(PublicFormService::SHARE_NODE_TYPE, IQueryBuilder::PARAM_STR)))
			->andWhere($select->expr()->isNull('p.id'));
		$result = $select->executeQuery();
		$shareIds = array_map('intval', $result->fetchFirstColumn());
		$result->closeCursor();

		$delete = $this->dbc->getQueryBuilder();
		$delete->delete('tables_shares')
			->where($delete->expr()->in('id', $delete->createParameter('ids')));
		foreach (array_chunk($shareIds, Application::MAX_IN_PARAMETERS) as $chunk) {
			$delete->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$delete->executeStatement();
		}

		$output->info(sprintf('%d link shares of deleted form pages were deleted.', count($shareIds)));
	}
}
