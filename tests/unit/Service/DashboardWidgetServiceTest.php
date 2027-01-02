<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\DashboardWidgetService;
use OCA\Tables\Service\GridWidgetTypes;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IConditionalWidget;
use OCP\Dashboard\IManager;
use OCP\Dashboard\IWidget;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

interface ConditionalApiWidget extends IAPIWidget, IConditionalWidget {
}

class DashboardWidgetServiceTest extends TestCase {
	private IManager&MockObject $manager;
	private DashboardWidgetService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->manager = $this->createMock(IManager::class);
		$this->service = new DashboardWidgetService($this->manager);
	}

	private function apiWidget(string $id, array $items = []): IAPIWidget&MockObject {
		$widget = $this->createMock(IAPIWidget::class);
		$widget->method('getId')->willReturn($id);
		$widget->method('getTitle')->willReturn('Title of ' . $id);
		$widget->method('getIconClass')->willReturn('icon-' . $id);
		$widget->method('getUrl')->willReturn('/apps/' . $id);
		$widget->method('getItems')->willReturn($items);
		return $widget;
	}

	public function testOnlyWidgetsThatListItemsAreOffered(): void {
		$plain = $this->createMock(IWidget::class);
		$plain->method('getId')->willReturn('plain');
		$disabled = $this->createMock(ConditionalApiWidget::class);
		$disabled->method('getId')->willReturn('off');
		$disabled->method('isEnabled')->willReturn(false);
		$this->manager->method('getWidgets')->willReturn(['plain' => $plain, 'off' => $disabled, 'activity' => $this->apiWidget('activity')]);

		$this->assertSame(
			[['id' => 'activity', 'title' => 'Title of activity', 'iconClass' => 'icon-activity', 'url' => '/apps/activity']],
			$this->service->findAll(),
		);
	}

	public function testItemsAreReadForTheGivenUserWithTheLimit(): void {
		$widget = $this->createMock(IAPIWidget::class);
		$widget->method('getId')->willReturn('activity');
		$widget->expects($this->once())->method('getItems')->with('anna', null, 3)->willReturn([
			new WidgetItem('Uploaded a file', 'Today', '/f/1', '/icon.svg', '11'),
			new WidgetItem('Shared a folder', 'Yesterday', '/f/2', '/icon.svg', '10'),
		]);
		$this->manager->method('getWidgets')->willReturn(['activity' => $widget]);

		$this->assertSame([
			['title' => 'Uploaded a file', 'subtitle' => 'Today', 'link' => '/f/1', 'iconUrl' => '/icon.svg', 'sinceId' => '11'],
			['title' => 'Shared a folder', 'subtitle' => 'Yesterday', 'link' => '/f/2', 'iconUrl' => '/icon.svg', 'sinceId' => '10'],
		], $this->service->findItems('activity', 'anna', 3));
	}

	public function testAV2WidgetAnswersItsItemsThroughTheV2Call(): void {
		$widget = $this->createMock(IAPIWidgetV2::class);
		$widget->method('getId')->willReturn('mail');
		$widget->expects($this->once())->method('getItemsV2')->with('anna', null, 7)->willReturn(
			new WidgetItems([new WidgetItem('A mail', 'Now', '/m/1', '', '5')], 'Nothing new'),
		);
		$this->manager->method('getWidgets')->willReturn(['mail' => $widget]);

		$this->assertSame('A mail', $this->service->findItems('mail', 'anna', 7)[0]['title']);
	}

	public function testTheLimitIsKeptInRangeAndCutsWhatTheWidgetReturnsTooMuch(): void {
		$many = array_map(static fn (int $i): WidgetItem => new WidgetItem('Item ' . $i, '', '', '', (string)$i), range(1, 30));
		$widget = $this->createMock(IAPIWidget::class);
		$widget->method('getId')->willReturn('activity');
		$widget->expects($this->exactly(2))->method('getItems')
			->willReturnCallback(function (string $userId, ?string $since, int $limit) use ($many): array {
				$this->assertContains($limit, [DashboardWidgetService::MIN_LIMIT, DashboardWidgetService::MAX_LIMIT]);
				return $many;
			});
		$this->manager->method('getWidgets')->willReturn(['activity' => $widget]);

		$this->assertCount(DashboardWidgetService::MAX_LIMIT, $this->service->findItems('activity', 'anna', 500));
		$this->assertCount(DashboardWidgetService::MIN_LIMIT, $this->service->findItems('activity', 'anna', -4));
	}

	public function testAnUnknownDisabledOrItemlessWidgetIsNotFound(): void {
		$plain = $this->createMock(IWidget::class);
		$disabled = $this->createMock(ConditionalApiWidget::class);
		$disabled->method('isEnabled')->willReturn(false);
		$this->manager->method('getWidgets')->willReturn(['plain' => $plain, 'off' => $disabled]);

		foreach (['plain', 'off', 'missing'] as $id) {
			try {
				$this->service->findItems($id, 'anna', 7);
				$this->fail('Expected NotFoundError for ' . $id);
			} catch (NotFoundError) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testThePageWidgetTypeKeepsItsSettingsAndNeedsAWidgetId(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$types = new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class));

		$this->assertSame(['widgetId' => 'activity', 'limit' => '5'], $types->sanitizeSettings('dashboard', ['widgetId' => 'activity', 'limit' => '5', 'script' => 'x']));
		$this->assertSame(['widgetId' => 'activity', 'limit' => '7'], $types->sanitizeSettings('dashboard', ['widgetId' => 'activity']));
		$this->expectException(BadRequestError::class);
		$types->sanitizeSettings('dashboard', null);
	}
}
