<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Errors\NotFoundError;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IConditionalWidget;
use OCP\Dashboard\IManager;
use OCP\Dashboard\IWidget;
use OCP\Dashboard\Model\WidgetItem;

/**
 * Reads the widgets other apps register on the Nextcloud Dashboard, so a page can show their items
 * for the person who looks at it. Only widgets that answer items through the Dashboard API can be shown.
 */
class DashboardWidgetService {
	public const MIN_LIMIT = 1;
	public const MAX_LIMIT = 20;

	public function __construct(
		private readonly IManager $dashboardManager,
	) {
	}

	/**
	 * The widgets a page can show: enabled ones that list items through the Dashboard API.
	 *
	 * @return list<array{id: string, title: string, iconClass: string, url: string|null}>
	 */
	public function findAll(): array {
		$widgets = [];
		foreach ($this->dashboardManager->getWidgets() as $widget) {
			if ($this->isShowable($widget)) {
				$widgets[] = [
					'id' => $widget->getId(),
					'title' => $widget->getTitle(),
					'iconClass' => $widget->getIconClass(),
					'url' => $widget->getUrl(),
				];
			}
		}

		return $widgets;
	}

	/**
	 * The items of a widget for one person, newest first as the widget gives them.
	 *
	 * @param string $widgetId Id of the Dashboard widget
	 * @param string $userId Person the items are read for
	 * @param int $limit Most items to return, kept between MIN_LIMIT and MAX_LIMIT
	 * @return list<array{title: string, subtitle: string, link: string, iconUrl: string, sinceId: string}>
	 * @throws NotFoundError When no enabled widget with this id lists items
	 */
	public function findItems(string $widgetId, string $userId, int $limit): array {
		$limit = max(self::MIN_LIMIT, min(self::MAX_LIMIT, $limit));
		$widget = $this->dashboardManager->getWidgets()[$widgetId] ?? null;
		if (!$widget instanceof IWidget || !$this->isShowable($widget)) {
			throw new NotFoundError('No dashboard widget ' . $widgetId . ' can be shown');
		}

		if ($widget instanceof IAPIWidgetV2) {
			$items = $widget->getItemsV2($userId, null, $limit)->getItems();
		} elseif ($widget instanceof IAPIWidget) {
			$items = $widget->getItems($userId, null, $limit);
		} else {
			throw new NotFoundError('No dashboard widget ' . $widgetId . ' can be shown');
		}

		return array_map(static fn (WidgetItem $item): array => [
			'title' => $item->getTitle(),
			'subtitle' => $item->getSubtitle(),
			'link' => $item->getLink(),
			'iconUrl' => $item->getIconUrl(),
			'sinceId' => $item->getSinceId(),
		], array_slice(array_values($items), 0, $limit));
	}

	private function isShowable(IWidget $widget): bool {
		if (!$widget instanceof IAPIWidget && !$widget instanceof IAPIWidgetV2) {
			return false;
		}

		return !$widget instanceof IConditionalWidget || $widget->isEnabled();
	}
}
