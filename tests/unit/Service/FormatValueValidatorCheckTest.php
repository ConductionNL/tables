<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Format;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Formats\FormatLabelTranslator;
use OCA\Tables\Formats\FormatRuleEvaluator;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\FormatValueValidator;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * How FormatValueValidator checks values and counts stored ones, with the real rule evaluator.
 */
class FormatValueValidatorCheckTest extends TestCase {
	private const EMAIL_RULE = ['match' => [['var' => 'value'], '^[^@\s]+@[^@\s]+$']];

	private Row2Mapper&MockObject $row2Mapper;
	private ColumnMapper&MockObject $columnMapper;
	private LoggerInterface&MockObject $logger;
	/** @var array<string, Format> */
	private array $formats = [];
	private FormatValueValidator $validator;

	protected function setUp(): void {
		$formatService = $this->createMock(FormatService::class);
		$formatService->method('findUsableFormat')->willReturnCallback(
			fn (string $technicalName, string $columnType): ?Format => ($this->formats[$technicalName] ?? null)?->getType() === $columnType ? $this->formats[$technicalName] : null,
		);
		$this->row2Mapper = $this->createMock(Row2Mapper::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$this->validator = new FormatValueValidator($formatService, new FormatRuleEvaluator(), $this->row2Mapper, $this->columnMapper, new FormatLabelTranslator($l10n), $l10n, $this->logger);
		$this->givenFormat('email', Column::TYPE_TEXT, self::EMAIL_RULE, 'jane@example.org');
	}

	public function testLetsAValueThatSatisfiesTheFormatThrough(): void {
		$this->validator->validate($this->column(Column::TYPE_TEXT, 'email'), 'zed@example.org');

		$this->addToAssertionCount(1);
	}

	public function testRefusesAValueThatFailsTheFormatAndNamesTheExample(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Validation failed: Contact did not match the criteria for Email address, such as jane@example.org');

		$this->validator->validate($this->column(Column::TYPE_TEXT, 'email'), 'not an address');
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function emptyValuesProvider(): array {
		return ['null' => [null], 'empty string' => ['']];
	}

	/**
	 * @dataProvider emptyValuesProvider
	 */
	public function testDoesNotCheckAnEmptyValue(mixed $value): void {
		$this->validator->validate($this->column(Column::TYPE_TEXT, 'email', '^x$'), $value);

		$this->addToAssertionCount(1);
	}

	public function testDoesNotCheckAColumnWithoutAFormatAgainstItsPattern(): void {
		$this->validator->validate($this->column(Column::TYPE_TEXT, null, '^x$'), 'anything');

		$this->addToAssertionCount(1);
	}

	public function testDoesNotCheckABrokenColumn(): void {
		$this->validator->validate($this->column(Column::TYPE_TEXT, 'nl_bsn', '^x$'), 'anything');

		$this->addToAssertionCount(1);
	}

	public function testChecksTheAllowedPatternBeforeTheFormat(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Validation failed: Contact did not match the pattern @example\.org$');

		$this->validator->validate($this->column(Column::TYPE_TEXT, 'email', '@example\.org$'), 'zed@example.com');
	}

	public function testIgnoresTheAllowedPatternOfANumberColumn(): void {
		$this->givenFormat('percentage', Column::TYPE_NUMBER, ['<=' => [0, ['var' => 'value'], 100]], null);

		$this->validator->validate($this->column(Column::TYPE_NUMBER, 'percentage', '^x$'), 42.0);

		$this->addToAssertionCount(1);
	}

	public function testRefusesValuesWhenTheRuleCannotBeEvaluated(): void {
		$this->givenFormat('email', Column::TYPE_TEXT, ['match' => [['var' => 'value'], '(']], null);
		$this->logger->expects($this->once())->method('error');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Validation failed: Contact did not match the criteria for Email address');

		$this->validator->validate($this->column(Column::TYPE_TEXT, 'email'), 'zed@example.org');
	}

	public function testCountsTheStoredValuesThatFail(): void {
		$this->row2Mapper->method('findStoredValues')->willReturnCallback(static function (): \Generator {
			yield 'zed@example.org';
			yield 'not an address';
			yield null;
			yield '';
			yield 'also wrong';
		});

		$this->assertSame(2, $this->validator->countFailingValues($this->column(Column::TYPE_TEXT, 'email')));
	}

	public function testCountsNothingForAColumnWithoutAFormat(): void {
		$this->row2Mapper->expects($this->never())->method('findStoredValues');

		$this->assertNull($this->validator->countFailingValues($this->column(Column::TYPE_TEXT, null)));
	}

	public function testPreviewCountsTheValuesOfEveryColumnThatWouldFailTheChangedFormat(): void {
		$changedFormat = new Format();
		$changedFormat->setTechnicalName('email');
		$changedFormat->setLabel('Email address');
		$changedFormat->setType(Column::TYPE_TEXT);
		$changedFormat->setRule(json_encode(['match' => [['var' => 'value'], '@example\\.org$']], JSON_THROW_ON_ERROR));
		$withPattern = $this->column(Column::TYPE_TEXT, 'email', '^z');
		$withoutPattern = $this->column(Column::TYPE_TEXT, 'email');
		$this->columnMapper->method('findAllUsingFormat')->with(Column::TYPE_TEXT, 'email')->willReturn([$withPattern, $withoutPattern]);
		$this->row2Mapper->method('findStoredValues')->willReturnCallback(static function (Column $column) use ($withPattern): \Generator {
			yield 'zed@example.org';
			yield 'yara@example.org';
			yield $column === $withPattern ? 'zed@example.com' : null;
		});

		$this->assertSame(
			['columnsCount' => 2, 'failingValuesCount' => 2, 'failingValuesCapped' => false],
			$this->validator->previewFormatChange($changedFormat),
		);
	}

	public function testPreviewCountsExactlyBelowTheCap(): void {
		$this->givenColumnsWithFailingValues([600, FormatValueValidator::PREVIEW_FAILING_VALUES_CAP - 601]);

		$this->assertSame(
			['columnsCount' => 2, 'failingValuesCount' => FormatValueValidator::PREVIEW_FAILING_VALUES_CAP - 1, 'failingValuesCapped' => false],
			$this->validator->previewFormatChange($this->changedEmailFormat()),
		);
	}

	public function testPreviewAtTheCapReportsTheCapAsCapped(): void {
		$this->givenColumnsWithFailingValues([FormatValueValidator::PREVIEW_FAILING_VALUES_CAP]);

		$this->assertSame(
			['columnsCount' => 1, 'failingValuesCount' => FormatValueValidator::PREVIEW_FAILING_VALUES_CAP, 'failingValuesCapped' => true],
			$this->validator->previewFormatChange($this->changedEmailFormat()),
		);
	}

	public function testPreviewStopsReadingValuesOnceTheCapIsReached(): void {
		$read = $this->givenColumnsWithFailingValues([600, 600, 600]);

		$this->assertSame(
			['columnsCount' => 3, 'failingValuesCount' => FormatValueValidator::PREVIEW_FAILING_VALUES_CAP, 'failingValuesCapped' => true],
			$this->validator->previewFormatChange($this->changedEmailFormat()),
		);
		$this->assertSame([600, FormatValueValidator::PREVIEW_FAILING_VALUES_CAP - 600, 0], $read->getArrayCopy());
	}

	public function testRefusesAPatternThatCannotBeCompiled(): void {
		$this->expectException(BadRequestError::class);

		$this->validator->assertPatternIsUsable('(');
	}

	public function testAcceptsAPatternThatCompiles(): void {
		$this->validator->assertPatternIsUsable('^[a-z]+$');

		$this->addToAssertionCount(1);
	}

	/**
	 * Columns using the email format, each with the given number of failing values.
	 *
	 * @param list<int> $failingValuesPerColumn
	 * @return \ArrayObject<int, int> how many values of each column were read
	 */
	private function givenColumnsWithFailingValues(array $failingValuesPerColumn): \ArrayObject {
		$columns = [];
		foreach (array_keys($failingValuesPerColumn) as $index) {
			$column = $this->column(Column::TYPE_TEXT, 'email');
			$column->setId($index + 1);
			$columns[] = $column;
		}
		$read = new \ArrayObject(array_fill(0, count($columns), 0));
		$this->columnMapper->method('findAllUsingFormat')->with(Column::TYPE_TEXT, 'email')->willReturn($columns);
		$this->row2Mapper->method('findStoredValues')->willReturnCallback(static function (Column $column) use ($failingValuesPerColumn, $read): \Generator {
			$index = $column->getId() - 1;
			for ($i = 0; $i < $failingValuesPerColumn[$index]; $i++) {
				$read[$index]++;
				yield 'not an address';
			}
		});
		return $read;
	}

	private function changedEmailFormat(): Format {
		$changedFormat = new Format();
		$changedFormat->setTechnicalName('email');
		$changedFormat->setLabel('Email address');
		$changedFormat->setType(Column::TYPE_TEXT);
		$changedFormat->setRule(json_encode(self::EMAIL_RULE, JSON_THROW_ON_ERROR));
		return $changedFormat;
	}

	/**
	 * @param array<string, mixed> $rule
	 */
	private function givenFormat(string $technicalName, string $type, array $rule, ?string $example): void {
		$format = new Format();
		$format->setTechnicalName($technicalName);
		$format->setLabel($technicalName === 'email' ? 'Email address' : 'Percentage');
		$format->setType($type);
		$format->setRule(json_encode($rule, JSON_THROW_ON_ERROR));
		$format->setExample($example);
		$this->formats[$technicalName] = $format;
	}

	private function column(string $type, ?string $format, ?string $allowedPattern = null): Column {
		$column = new Column();
		$column->setId(4);
		$column->setTitle('Contact');
		$column->setType($type);
		$column->setFormat($format);
		$column->setTextAllowedPattern($allowedPattern);
		return $column;
	}
}
