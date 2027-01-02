<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\Db\Share;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Service\PublicFormService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Replaces a link token stored as the author or last editor of a row or cell by the fixed
 * author of rows written through a link: public:form for a form link, public:link for any
 * other or a deleted link. Such a value is "public-" followed by the 16 characters of a token.
 */
class ReplaceLinkTokensAsRowAuthors implements IRepairStep {
	private const TOKEN_AUTHOR = '/^public-[a-zA-Z0-9]{16}$/';

	public function __construct(
		private readonly IDBConnection $dbc,
		private readonly ColumnsHelper $columnsHelper,
	) {
	}

	public function getName(): string {
		return 'Replace link tokens stored as row authors';
	}

	public function run(IOutput $output): void {
		$columnsByTable = ['tables_row_sleeves' => ['created_by', 'last_edit_by']];
		foreach ($this->columnsHelper->columns as $type) {
			$columnsByTable[ColumnsHelper::cellTable($type)] = ['last_edit_by'];
		}

		$replaced = 0;
		foreach ($columnsByTable as $table => $columns) {
			foreach ($columns as $column) {
				foreach ($this->tokenAuthors($table, $column) as $tokenAuthor) {
					$update = $this->dbc->getQueryBuilder();
					$update->update($table)
						->set($column, $update->createNamedParameter($this->authorFor($tokenAuthor)))
						->where($update->expr()->eq($column, $update->createNamedParameter($tokenAuthor)));
					$replaced += $update->executeStatement();
				}
			}
		}

		$output->info(sprintf('%d row authors that were a link token were replaced.', $replaced));
	}

	/**
	 * @return list<string> the distinct values of the column that are "public-" and a token
	 */
	private function tokenAuthors(string $table, string $column): array {
		$select = $this->dbc->getQueryBuilder();
		$select->selectDistinct($column)
			->from($table)
			->where($select->expr()->like($column, $select->createNamedParameter($this->dbc->escapeLikeParameter('public-') . '%')));
		$result = $select->executeQuery();
		$values = $result->fetchFirstColumn();
		$result->closeCursor();
		return array_values(array_filter($values, static fn ($value): bool => is_string($value) && preg_match(self::TOKEN_AUTHOR, $value) === 1));
	}

	private function authorFor(string $tokenAuthor): string {
		$select = $this->dbc->getQueryBuilder();
		$select->select('node_type')
			->from('tables_shares')
			->where($select->expr()->eq('token', $select->createNamedParameter(substr($tokenAuthor, strlen('public-')), IQueryBuilder::PARAM_STR)));
		$result = $select->executeQuery();
		$nodeType = $result->fetchOne();
		$result->closeCursor();
		return $nodeType === PublicFormService::SHARE_NODE_TYPE ? Share::ROW_AUTHOR_FORM : Share::ROW_AUTHOR_LINK;
	}
}
