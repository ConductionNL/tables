<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\Widget;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\Model\WidgetStyle;
use OCA\Tables\Service\WidgetColumnGuard;
use OCA\Tables\Service\WidgetService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class WidgetServiceStyleTest extends TestCase {
	public function testAStyledWidgetIsStoredAndAnsweredWithItsStyle(): void {
		$style = WidgetStyle::createFromInputArray(['background' => 'warning']);
		$widgets = [
			new WidgetInput(null, 'text', null, null, null, 0, 0, 6, 2, [], null, style: $style),
			new WidgetInput(null, 'text', null, null, null, 6, 0, 6, 2, [], null),
		];
		/** @var list<Widget> $stored */
		$stored = [];
		$widgetMapper = $this->createMock(WidgetMapper::class);
		$widgetMapper->method('insert')->willReturnCallback(static function (Widget $widget) use (&$stored): Widget {
			$widget->setId(count($stored) + 1);
			$stored[] = $widget;
			return $widget;
		});
		$widgetMapper->method('findByPageIds')->willReturnCallback(static function () use (&$stored): array {
			return $stored;
		});
		$nodeRelMapper = $this->createMock(ApplicationNodeRelationMapper::class);
		$nodeRelMapper->method('filterIdsOfPageContext')->willReturn([]);
		$service = new WidgetService($widgetMapper, $nodeRelMapper, $this->createMock(IDBConnection::class), $this->createMock(WidgetColumnGuard::class));

		$service->insertAll(3, $widgets);

		$this->assertSame(['{"background":"warning","border":null}', null], array_map(static fn (Widget $widget): ?string => $widget->getStyle(), $stored));
		$answered = $service->findByPageIds([3]);
		$this->assertSame(
			[['background' => 'warning', 'border' => null], null],
			array_map(static fn (array $widget): ?array => $widget['style'], array_merge(...array_values($answered))),
		);
	}
}
