<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Helper\GroupVisibility;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Takes groups that no longer exist out of the groups of menu items, pages and widgets,
 * for groups deleted while the listener that does this was not installed. Runs once:
 * afterwards the listener keeps the lists clean.
 */
class RemoveDeletedGroupsFromVisibility implements IRepairStep {
	public const DONE_KEY = 'visibility_groups_cleaned';
	private const TABLES = ['tables_applications_menu_item', 'tables_applications_page', 'tables_applications_widget'];

	public function __construct(
		private readonly IDBConnection $db,
		private readonly IGroupManager $groupManager,
		private readonly IAppConfig $appConfig,
	) {
	}

	public function getName(): string {
		return 'Remove deleted groups from the groups of menu items, pages and widgets';
	}

	public function run(IOutput $output): void {
		if ($this->appConfig->getValueBool(Application::APP_ID, self::DONE_KEY)) {
			return;
		}
		$changed = 0;
		$exists = [];
		foreach (self::TABLES as $table) {
			$select = $this->db->getQueryBuilder();
			$select->select('id', 'visible_groups')
				->from($table)
				->where($select->expr()->isNotNull('visible_groups'));
			$result = $select->executeQuery();
			$updates = [];
			while ($row = $result->fetch()) {
				$groups = GroupVisibility::decode((string)$row['visible_groups']);
				$kept = array_values(array_filter($groups ?? [], function (string $gid) use (&$exists): bool {
					return $exists[$gid] ??= $this->groupManager->groupExists($gid);
				}));
				if ($kept !== ($groups ?? [])) {
					$updates[(int)$row['id']] = GroupVisibility::encode($kept);
				}
			}
			$result->closeCursor();
			foreach ($updates as $id => $stored) {
				$update = $this->db->getQueryBuilder();
				$update->update($table)
					->set('visible_groups', $update->createNamedParameter($stored))
					->where($update->expr()->eq('id', $update->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
					->executeStatement();
				$changed++;
			}
		}
		$this->appConfig->setValueBool(Application::APP_ID, self::DONE_KEY, true);
		$output->info('Removed deleted groups from ' . $changed . ' menu items, pages and widgets');
	}
}
