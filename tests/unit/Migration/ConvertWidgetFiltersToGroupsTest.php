<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Widget;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Migration\ConvertWidgetFiltersToGroups;
use OCA\Tables\Service\WidgetFilterConverter;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class ConvertWidgetFiltersToGroupsTest extends TestCase {
	private static function widget(int $id, array $settings, ?int $nodeRelId): Widget {
		$widget = new Widget();
		$widget->setId($id);
		$widget->setSettingsArray($settings);
		$widget->setNodeRelId($nodeRelId);
		return $widget;
	}

	public function testAFlatFilterBecomesOneGroupAndTheRestIsLeftAlone(): void {
		$status = new Column();
		$status->setId(11);
		$status->setTechnicalName('status');
		$status->setType(Column::TYPE_TEXT);
		$flat = self::widget(1, ['aggregate' => 'count', 'filter' => [['field' => 'status', 'operator' => 'is-equal', 'value' => 'open']]], 5);
		$groups = self::widget(2, ['filter' => [[['columnId' => 11, 'operator' => 'is-equal', 'value' => 'x']]]], 5);
		$unknown = self::widget(3, ['filter' => [['field' => 'gone', 'operator' => 'is-equal', 'value' => 'x']]], 5);
		$widgetMapper = $this->createMock(WidgetMapper::class);
		$widgetMapper->method('findByTypes')->willReturn([$flat, $groups, $unknown]);
		$widgetMapper->expects($this->once())->method('update')->with($flat)->willReturnArgument(0);
		$converter = $this->createMock(WidgetFilterConverter::class);
		$converter->expects($this->once())->method('columnsOf')->with(5)->willReturn([$status]);
		$done = false;
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(static function () use (&$done): bool {
			return $done;
		});
		$appConfig->method('setValueBool')->willReturnCallback(static function () use (&$done): bool {
			$done = true;
			return true;
		});
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains('gone'));

		$step = new ConvertWidgetFiltersToGroups($widgetMapper, $converter, $appConfig);
		$step->run($output);
		$step->run($output);

		$this->assertSame([[['columnId' => 11, 'operator' => 'is-equal', 'value' => 'open']]], $flat->getSettingsArray()['filter']);
		$this->assertSame('count', $flat->getSettingsArray()['aggregate']);
	}

	public function testAWidgetWithoutASourceOrWithAListValueIsLeftAsItIsWithAWarning(): void {
		$tags = new Column();
		$tags->setId(12);
		$tags->setTechnicalName('tags');
		$tags->setType(Column::TYPE_SELECTION);
		$tags->setSubtype('multi');
		$noSource = self::widget(4, ['filter' => [['field' => 'status', 'operator' => 'is-equal', 'value' => 'open']]], null);
		$listValue = self::widget(5, ['filter' => [['field' => 'tags', 'operator' => 'contains-item', 'value' => ['a', 'b']]]], 6);
		$widgetMapper = $this->createMock(WidgetMapper::class);
		$widgetMapper->method('findByTypes')->willReturn([$noSource, $listValue]);
		$widgetMapper->expects($this->never())->method('update');
		$converter = $this->createMock(WidgetFilterConverter::class);
		$converter->method('columnsOf')->with(6)->willReturn([$tags]);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn(false);
		$warnings = [];
		$output = $this->createMock(IOutput::class);
		$output->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});

		(new ConvertWidgetFiltersToGroups($widgetMapper, $converter, $appConfig))->run($output);

		$this->assertCount(2, $warnings);
		$this->assertStringContainsString('Widget 4 has a filter but no table or view', $warnings[0]);
		$this->assertStringContainsString('Widget 5', $warnings[1]);
		$this->assertSame(['a', 'b'], $listValue->getSettingsArray()['filter'][0]['value']);
	}
}
