<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\WidgetFilterConverter;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Turns the flat filter list of stat and chart widgets into the filter groups a view uses,
 * once. The list becomes one group with the same conditions, so every widget counts the same
 * rows. A condition on a column its source no longer has is reported and the widget is left as it is.
 */
class ConvertWidgetFiltersToGroups implements IRepairStep {
	private const DONE_KEY = 'widget_filters_converted_to_groups';

	public function __construct(
		private readonly WidgetMapper $widgetMapper,
		private readonly WidgetFilterConverter $converter,
		private readonly IAppConfig $appConfig,
	) {
	}

	public function getName(): string {
		return 'Store the filters of stat and chart widgets as filter groups';
	}

	public function run(IOutput $output): void {
		if ($this->appConfig->getValueBool('tables', self::DONE_KEY)) {
			return;
		}
		$converted = 0;
		$columnsBySource = [];
		foreach ($this->widgetMapper->findByTypes(GridWidgetTypes::AGGREGATE_TYPES) as $widget) {
			$settings = $widget->getSettingsArray();
			if (!WidgetFilterConverter::needsConversion($settings['filter'] ?? null)) {
				continue;
			}
			$nodeRelId = $widget->getNodeRelId();
			if ($nodeRelId === null) {
				$output->warning(sprintf('Widget %d has a filter but no table or view; its filter is left as it is.', $widget->getId()));
				continue;
			}
			$columnsBySource[$nodeRelId] ??= $this->converter->columnsOf($nodeRelId);
			try {
				$settings['filter'] = WidgetFilterConverter::toGroups($settings['filter'], $columnsBySource[$nodeRelId]);
			} catch (BadRequestError $e) {
				$output->warning(sprintf('Widget %d: %s Its filter is left as it is.', $widget->getId(), $e->getMessage()));
				continue;
			}
			$widget->setSettingsArray($settings);
			$this->widgetMapper->update($widget);
			$converted++;
		}
		$this->appConfig->setValueBool('tables', self::DONE_KEY, true);
		$output->info(sprintf('%d widget filters are filter groups now.', $converted));
	}
}
