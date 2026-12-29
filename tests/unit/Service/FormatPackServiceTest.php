<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use DateTime;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Format;
use OCA\Tables\Db\FormatMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\FormatImportConflictError;
use OCA\Tables\Errors\FormatInUseError;
use OCA\Tables\Formats\FormatLabelTranslator;
use OCA\Tables\Formats\FormatPack;
use OCA\Tables\Formats\FormatPackReader;
use OCA\Tables\Formats\PackFormat;
use OCA\Tables\Service\FailingValuesCounter;
use OCA\Tables\Service\FormatPackService;
use OCA\Tables\Service\FormatValueValidator;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class FormatPackServiceTest extends TestCase {
	private const RULE = ['match' => [['var' => 'value'], '^[0-9]{4}$']];
	private const OTHER_RULE = ['match' => [['var' => 'value'], '^[0-9]{5}$']];

	private FormatMapper&MockObject $formatMapper;
	private FormatPackReader&MockObject $reader;
	private IDBConnection&MockObject $db;
	/** @var list<Format> */
	private array $installed = [];
	/** @var array<string, int> columns using a format, by technical name */
	private array $columnsUsing = [];
	private FormatPackService $service;
	/** @var list<string> technical names of the formats whose columns are counted again */
	private array $recounted = [];

	protected function setUp(): void {
		$this->formatMapper = $this->createMock(FormatMapper::class);
		$this->formatMapper->method('findAll')->willReturnCallback(fn (): array => $this->installed);
		$this->formatMapper->method('insert')->willReturnArgument(0);
		$this->formatMapper->method('update')->willReturnArgument(0);
		$this->formatMapper->method('delete')->willReturnArgument(0);
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('countUsingFormat')->willReturnCallback(
			fn (string $type, string $technicalName): int => $this->columnsUsing[$technicalName] ?? 0,
		);
		$columnMapper->expects($this->never())->method('findAllUsingFormat');
		$validator = $this->createMock(FormatValueValidator::class);
		$validator->method('previewFormatChange')->willReturn(['columnsCount' => 2, 'failingValuesCount' => FormatValueValidator::PREVIEW_FAILING_VALUES_CAP, 'failingValuesCapped' => true]);
		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getDateTime')->willReturnCallback(static fn (): DateTime => new DateTime('2026-10-21 10:00:00'));

		$this->reader = $this->createMock(FormatPackReader::class);
		$this->db = $this->createMock(IDBConnection::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$failingValuesCounter = $this->createMock(FailingValuesCounter::class);
		$failingValuesCounter->method('recountColumnsUsingFormat')->willReturnCallback(function (string $type, string $technicalName): void {
			$this->recounted[] = $technicalName;
		});

		$this->service = new FormatPackService(
			$this->reader,
			$this->formatMapper,
			$columnMapper,
			$validator,
			new FormatLabelTranslator($this->createMock(IL10N::class)),
			$timeFactory,
			$this->db,
			$l10n,
			$failingValuesCounter,
		);
	}

	public function testPreviewsEveryKindOfChange(): void {
		$this->installed = [
			self::installed('xx.same', 'pack:xx', '1.0.0', self::RULE),
			self::installed('xx.newer', 'pack:xx', '1.0.0', self::OTHER_RULE),
			self::installed('xx.other', 'custom', '3.0.0', self::OTHER_RULE),
			self::installed('xx.core', 'core', '1.0.0', self::OTHER_RULE),
		];

		$statuses = array_column($this->service->preview(self::pack()), 'status', 'technicalName');

		$this->assertSame([
			'xx.new' => 'new',
			'xx.same' => 'unchanged',
			'xx.newer' => 'update',
			'xx.other' => 'conflict',
			'xx.core' => 'core',
		], $statuses);
	}

	public function testShowsWhatReplacingAFormatInUseDoes(): void {
		$this->installed = [self::installed('xx.newer', 'pack:xx', '1.0.0', self::OTHER_RULE)];

		$items = array_column($this->service->preview(self::pack()), null, 'technicalName');

		$this->assertSame(2, $items['xx.newer']['columnsCount']);
		$this->assertSame(FormatValueValidator::PREVIEW_FAILING_VALUES_CAP, $items['xx.newer']['failingValuesCount']);
		$this->assertTrue($items['xx.newer']['failingValuesCapped']);
		$this->assertSame(0, $items['xx.new']['columnsCount']);
		$this->assertFalse($items['xx.new']['failingValuesCapped']);
	}

	public function testCreatesTheFormatsOfThePackWithItsSource(): void {
		$inserted = [];
		$this->formatMapper->method('insert')->willReturnCallback(static function (Format $format) use (&$inserted): Format {
			$inserted[] = $format;
			return $format;
		});

		$result = $this->service->import(self::pack(), [], 'admin');

		$this->assertSame(['xx.new', 'xx.same', 'xx.newer', 'xx.other', 'xx.core'], $result['created']);
		$this->assertSame(['pack:xx'], array_values(array_unique(array_map(static fn (Format $format): string => $format->getSource(), $inserted))));
		$this->assertSame('2.0.0', $inserted[2]->getVersion());
		$this->assertSame($result['created'], $this->recounted, 'columns that already name a new format are checked now');
	}

	public function testRefusesAnImportThatChangesFormatsWithoutAChoice(): void {
		$this->installed = [self::installed('xx.newer', 'pack:xx', '1.0.0', self::OTHER_RULE), self::installed('xx.other', 'custom', '3.0.0', self::OTHER_RULE)];
		$this->formatMapper->expects($this->never())->method('insert');

		try {
			$this->service->import(self::pack(), ['xx.newer' => 'keep'], 'admin');
			$this->fail('The import changed formats without a choice.');
		} catch (FormatImportConflictError $e) {
			$this->assertSame(['xx.other'], array_column($e->conflicts, 'technicalName'));
		}
	}

	public function testKeepsOrReplacesEachFormatAsChosen(): void {
		$this->installed = [
			self::installed('xx.newer', 'pack:xx', '1.0.0', self::OTHER_RULE),
			self::installed('xx.other', 'custom', '3.0.0', self::OTHER_RULE),
		];
		$updated = [];
		$this->formatMapper->method('update')->willReturnCallback(static function (Format $format) use (&$updated): Format {
			$updated[] = $format;
			return $format;
		});

		$result = $this->service->import(self::pack(), ['xx.newer' => 'replace', 'xx.other' => 'keep'], 'admin');

		$this->assertSame(['xx.newer'], $result['replaced']);
		$this->assertSame(['xx.other'], $result['kept']);
		$this->assertSame(self::RULE, $updated[0]->getRuleAsArray());
		$this->assertSame('2.0.0', $updated[0]->getVersion());
		$this->assertContains('xx.newer', $this->recounted, 'a replaced rule counts the failing values again');
		$this->assertNotContains('xx.other', $this->recounted);
	}

	public function testTakesOverANewerLabelAndVersionWithTheSameRuleWithoutAChoice(): void {
		$this->installed = [self::installed('xx.newer', 'pack:xx', '1.0.0', self::RULE)];
		$updated = [];
		$this->formatMapper->method('update')->willReturnCallback(static function (Format $format) use (&$updated): Format {
			$updated[] = $format;
			return $format;
		});

		$item = array_column($this->service->preview(self::pack()), null, 'technicalName')['xx.newer'];
		$this->assertSame('refresh', $item['status']);
		$this->assertSame(0, $item['columnsCount']);
		$result = $this->service->import(self::pack(), [], 'admin');

		$this->assertSame(['xx.newer'], $result['updated']);
		$this->assertSame('2.0.0', $updated[0]->getVersion());
		$this->assertSame('Label', $updated[0]->getLabel());
		$this->assertNotContains('xx.newer', $this->recounted, 'the same rule needs no new count');
	}

	public function testLeavesTheSameRuleFromAnotherSourceAlone(): void {
		$this->installed = [self::installed('xx.newer', 'custom', '1.0.0', self::RULE)];
		$this->formatMapper->expects($this->never())->method('update');

		$this->assertSame(['xx.newer'], $this->service->import(self::pack(), [], 'admin')['unchanged']);
	}

	public function testReportsAnUpdateOnlyUntilItIsTakenOver(): void {
		$this->reader->method('shippedPackNames')->willReturn(['xx']);
		$this->reader->method('readShipped')->willReturn(self::pack());

		$this->installed = [self::installed('xx.newer', 'pack:xx', '1.0.0', self::RULE)];
		$this->assertTrue($this->service->listShippedPacks()[0]['updateAvailable']);

		$this->installed = [self::installed('xx.newer', 'pack:xx', '2.0.0', self::RULE)];
		$pack = $this->service->listShippedPacks()[0];
		$this->assertFalse($pack['updateAvailable']);
		$this->assertSame(1, $pack['installedCount']);
	}

	public function testOnlyKeepsAFormatOfAnotherType(): void {
		$other = self::installed('xx.newer', 'pack:xx', '1.0.0', self::OTHER_RULE);
		$other->setType('number');
		$this->installed = [$other];

		$this->assertSame('conflict', array_column($this->service->preview(self::pack()), 'status', 'technicalName')['xx.newer']);
		$this->assertSame(['xx.newer'], $this->service->import(self::pack(), ['xx.newer' => 'keep'], 'admin')['kept']);

		$this->formatMapper->expects($this->never())->method('update');
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The installed format xx.newer has another type; remove the installed format first.');
		$this->service->import(self::pack(), ['xx.newer' => 'replace'], 'admin');
	}

	public function testRefusesAResolutionOtherThanKeepOrReplace(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The resolution for xx.newer has to be keep or replace.');

		$this->service->import(self::pack(), ['xx.newer' => 'merge'], 'admin');
	}

	public function testImportsInOneTransaction(): void {
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->never())->method('commit');
		$this->db->expects($this->once())->method('rollBack');
		$this->formatMapper->method('insert')->willThrowException(new RuntimeException('insert failed'));

		$this->expectException(RuntimeException::class);
		$this->service->import(self::pack(), [], 'admin');
	}

	public function testRemovesInOneTransaction(): void {
		$this->installed = [self::installed('xx.one', 'pack:xx', '1.0.0', self::RULE)];
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');

		$this->service->remove('xx', null);
	}

	public function testNeverReplacesAFormatShippedWithTables(): void {
		$this->installed = [self::installed('xx.core', 'core', '1.0.0', self::OTHER_RULE)];
		$this->formatMapper->expects($this->never())->method('update');

		$this->assertSame(['xx.core'], $this->service->import(self::pack(), ['xx.core' => 'replace'], 'admin')['skipped']);
	}

	public function testRemovesExactlyTheFormatsOfThePack(): void {
		$this->installed = [
			self::installed('xx.one', 'pack:xx', '1.0.0', self::RULE),
			self::installed('xx.two', 'pack:xx', '1.0.0', self::RULE),
			self::installed('xx.mine', 'custom', '1.0.0', self::RULE),
			self::installed('yy.one', 'pack:yy', '1.0.0', self::RULE),
		];

		$this->assertSame(['xx.one', 'xx.two'], $this->service->remove('xx', null));
		$this->assertSame(['xx.one', 'xx.two'], $this->recounted);
	}

	public function testRemovingAPackInUseNeedsTheBrokenColumnsConfirmed(): void {
		$this->installed = [self::installed('xx.one', 'pack:xx', '1.0.0', self::RULE), self::installed('xx.two', 'pack:xx', '1.0.0', self::RULE)];
		$this->columnsUsing = ['xx.one' => 2, 'xx.two' => 1];
		$this->formatMapper->expects($this->exactly(2))->method('delete');

		try {
			$this->service->remove('xx', null);
			$this->fail('The pack was removed although columns use it.');
		} catch (FormatInUseError $e) {
			$this->assertSame(3, $e->brokenColumnsCount);
		}
		$this->service->remove('xx', 3);
	}

	private static function pack(): FormatPack {
		$formats = [];
		foreach (['xx.new' => '1.0.0', 'xx.same' => '1.0.0', 'xx.newer' => '2.0.0', 'xx.other' => '1.0.0', 'xx.core' => '1.0.0'] as $technicalName => $version) {
			$formats[$technicalName] = new PackFormat($technicalName, 'Label', '1234', 'text', $version, self::RULE);
		}
		return new FormatPack('xx', 'Test', '1.0.0', $formats);
	}

	/**
	 * @param array<string, mixed> $rule
	 */
	private static function installed(string $technicalName, string $source, string $version, array $rule): Format {
		$format = new Format();
		$format->setTechnicalName($technicalName);
		$format->setLabel('Installed');
		$format->setType('text');
		$format->setRule(json_encode($rule));
		$format->setSource($source);
		$format->setVersion($version);
		$format->setEnabled(true);
		return $format;
	}
}
