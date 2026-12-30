<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Helper\PageSidebar;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Takes the columns that no longer exist out of the sidebar tabs of detail pages, once.
 */
class RemoveDeletedColumnsFromPageSidebars implements IRepairStep {
	private const DONE_KEY = 'page_sidebar_deleted_columns_removed';

	public function __construct(
		private readonly PageMapper $pageMapper,
		private readonly ColumnMapper $columnMapper,
		private readonly IAppConfig $appConfig,
	) {
	}

	public function getName(): string {
		return 'Remove deleted columns from the sidebars of detail pages';
	}

	public function run(IOutput $output): void {
		if ($this->appConfig->getValueBool('tables', self::DONE_KEY)) {
			return;
		}
		$fixed = 0;
		foreach ($this->pageMapper->findWithSidebar() as $page) {
			$tabs = $page->getSidebarList();
			if ($tabs === null) {
				continue;
			}
			$named = array_values(array_unique(array_merge(...array_column($tabs, 'columnIds'))));
			if ($named === []) {
				continue;
			}
			$existing = array_map(static fn (Column $column): int => $column->getId(), $this->columnMapper->findAll($named));
			$left = $tabs;
			foreach (array_diff($named, $existing) as $deleted) {
				$left = PageSidebar::withoutColumn($left, $deleted);
			}
			if ($left !== $tabs) {
				$page->setSidebarList($left);
				$this->pageMapper->update($page);
				$fixed++;
			}
		}
		$this->appConfig->setValueBool('tables', self::DONE_KEY, true);
		$output->info(sprintf('%d detail page sidebars no longer name deleted columns.', $fixed));
	}
}
