<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use InvalidArgumentException;
use JsonException;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Model\FormConfig;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Takes the columns that no longer exist out of every stored form, once. A step left
 * empty goes, and a form left without columns or that cannot be read is cleared, as
 * deleting its last column does.
 */
class RepairFormLeftovers implements IRepairStep {
	public const DONE_KEY = 'form_leftovers_repaired';

	public function __construct(
		private readonly IDBConnection $dbc,
		private readonly IAppConfig $appConfig,
	) {
	}

	public function getName(): string {
		return 'Take deleted columns out of the forms of form pages';
	}

	public function run(IOutput $output): void {
		if ($this->appConfig->getValueBool(Application::APP_ID, self::DONE_KEY)) {
			return;
		}

		$forms = $this->storedForms();
		$existing = $this->existingColumnIds(array_values(array_unique(array_merge(...array_values(array_map(
			static fn (?FormConfig $form): array => $form?->getColumnIds() ?? [],
			$forms,
		))))));

		$update = $this->dbc->getQueryBuilder();
		$update->update('tables_contexts_page')
			->set('form_config', $update->createParameter('form'))
			->where($update->expr()->eq('id', $update->createParameter('pageId')));
		$repaired = 0;
		foreach ($forms as $pageId => $form) {
			$missing = $form === null ? [] : array_values(array_diff($form->getColumnIds(), $existing));
			if ($form !== null && $missing === []) {
				continue;
			}
			$remaining = $form?->withoutColumns($missing);
			$update->setParameter('pageId', $pageId, IQueryBuilder::PARAM_INT);
			$update->setParameter('form', $remaining?->toJson(), $remaining === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR);
			$update->executeStatement();
			$repaired++;
		}

		$this->appConfig->setValueBool(Application::APP_ID, self::DONE_KEY, true);
		$output->info(sprintf('%d forms named columns that no longer exist and were repaired.', $repaired));
	}

	/**
	 * @return array<int, ?FormConfig> every stored form by page id; null for one that cannot be read
	 */
	private function storedForms(): array {
		$qb = $this->dbc->getQueryBuilder();
		$qb->select('id', 'form_config')
			->from('tables_contexts_page')
			->where($qb->expr()->isNotNull('form_config'));
		$result = $qb->executeQuery();
		$forms = [];
		while ($row = $result->fetchAssociative()) {
			try {
				$forms[(int)$row['id']] = FormConfig::fromJson((string)$row['form_config']);
			} catch (InvalidArgumentException|JsonException) {
				$forms[(int)$row['id']] = null;
			}
		}
		$result->closeCursor();
		return $forms;
	}

	/**
	 * @param list<int> $columnIds
	 * @return list<int> those of the given column ids that still exist
	 */
	private function existingColumnIds(array $columnIds): array {
		$existing = [];
		if ($columnIds === []) {
			return $existing;
		}
		$qb = $this->dbc->getQueryBuilder();
		$qb->select('id')
			->from('tables_columns')
			->where($qb->expr()->in('id', $qb->createParameter('ids')));
		foreach (array_chunk($columnIds, Application::MAX_IN_PARAMETERS) as $chunk) {
			$qb->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $qb->executeQuery();
			while ($row = $result->fetchAssociative()) {
				$existing[] = (int)$row['id'];
			}
			$result->closeCursor();
		}
		return $existing;
	}
}
