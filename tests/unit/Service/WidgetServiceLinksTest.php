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
use OCA\Tables\Service\WidgetColumnGuard;
use OCA\Tables\Service\WidgetService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class WidgetServiceLinksTest extends TestCase {
	private static function widget(array $settings): Widget {
		$widget = new Widget();
		$widget->setSettingsArray($settings);
		$widget->resetUpdatedFields();
		return $widget;
	}

	private function service(WidgetMapper $mapper): WidgetService {
		return new WidgetService(
			$mapper,
			$this->createMock(ApplicationNodeRelationMapper::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(WidgetColumnGuard::class),
		);
	}

	public function testOnlyTheLinksToTheTargetAreMarkedBroken(): void {
		$toPage = self::widget(['label' => 'Open', 'link' => ['kind' => 'page', 'target' => 'overview']]);
		$toTable = self::widget(['label' => 'Open', 'link' => ['kind' => 'table', 'target' => '3']]);
		$text = self::widget(['text' => 'overview']);
		$mapper = $this->createMock(WidgetMapper::class);
		$mapper->method('findByPageIds')->with([1, 2], true)->willReturn([$toPage, $toTable, $text]);
		$mapper->expects($this->once())->method('update')->with($toPage);

		$this->service($mapper)
			->markLinksBroken([1, 2], 'page', 'overview');

		$this->assertSame(['label' => 'Open', 'link' => ['kind' => 'page', 'target' => 'overview', 'broken' => true]], $toPage->getSettingsArray());
		$this->assertSame(['kind' => 'table', 'target' => '3'], $toTable->getSettingsArray()['link']);
	}

	public function testAnItemOfALinksWidgetToTheTargetIsMarkedBrokenAndTheOthersStay(): void {
		$list = self::widget(['heading' => 'Go to', 'items' => [
			['label' => 'Tasks', 'link' => ['kind' => 'table', 'target' => '3']],
			['label' => 'Done', 'link' => ['kind' => 'table', 'target' => '4']],
		]]);
		$mapper = $this->createMock(WidgetMapper::class);
		$mapper->method('findByPageIds')->willReturn([$list]);
		$mapper->expects($this->once())->method('update')->with($list);

		$this->service($mapper)
			->markLinksBroken([1], 'table', '3');

		$this->assertSame(['heading' => 'Go to', 'items' => [
			['label' => 'Tasks', 'link' => ['kind' => 'table', 'target' => '3', 'broken' => true]],
			['label' => 'Done', 'link' => ['kind' => 'table', 'target' => '4']],
		]], $list->getSettingsArray());
	}

	public function testALinkAlreadyMarkedBrokenIsNotWrittenAgain(): void {
		$toPage = self::widget(['label' => 'Open', 'link' => ['kind' => 'page', 'target' => 'overview', 'broken' => true]]);
		$mapper = $this->createMock(WidgetMapper::class);
		$mapper->method('findByPageIds')->willReturn([$toPage]);
		$mapper->expects($this->never())->method('update');

		$this->service($mapper)
			->markLinksBroken([1], 'page', 'overview');

		$this->assertSame(['kind' => 'page', 'target' => 'overview', 'broken' => true], $toPage->getSettingsArray()['link']);
	}

	public function testALinkWhoseTargetIsStoredAsAnIntegerIsMarkedBroken(): void {
		$toTable = self::widget(['label' => 'Open', 'link' => ['kind' => 'table', 'target' => 3]]);
		$list = self::widget(['heading' => 'Go to', 'items' => [['label' => 'Tasks', 'link' => ['kind' => 'table', 'target' => 3]]]]);
		$mapper = $this->createMock(WidgetMapper::class);
		$mapper->method('findByPageIds')->willReturn([$toTable, $list]);
		$mapper->expects($this->exactly(2))->method('update');

		$this->service($mapper)
			->markLinksBroken([1], 'table', '3');

		$this->assertTrue($toTable->getSettingsArray()['link']['broken'] ?? false);
		$this->assertTrue($list->getSettingsArray()['items'][0]['link']['broken'] ?? false);
	}
}
