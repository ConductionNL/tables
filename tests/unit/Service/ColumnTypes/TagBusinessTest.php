<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\RowCellTag;
use OCA\Tables\Db\RowCellTagMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\ColumnTypes\TagBusiness;
use OCA\Tables\Service\TagService;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TagBusinessTest extends TestCase {
	private TagService&MockObject $tagService;
	private RowCellTagMapper&MockObject $cellMapper;
	private TagBusiness $business;
	private Column $column;

	protected function setUp(): void {
		$this->tagService = $this->createMock(TagService::class);
		$this->cellMapper = $this->createMock(RowCellTagMapper::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$this->business = new TagBusiness($this->createMock(LoggerInterface::class), $this->tagService, $this->cellMapper, $session);
		$this->column = new Column();
		$this->column->setId(3);
		$this->column->setType(Column::TYPE_TAG);
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function invalidValuesProvider(): array {
		return [
			'a single id' => [7],
			'a name' => ['Urgent'],
			'a list of names' => [['Urgent']],
			'an object' => [['id' => 7]],
			'a zero id' => [[0]],
			'a negative id' => [[-3]],
		];
	}

	#[DataProvider('invalidValuesProvider')]
	public function testRefusesValuesThatAreNoListOfTagIds(mixed $value): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Expected a list of tag ids.');

		$this->business->validateValue($value, $this->column, 'alice', 1, null);
	}

	public function testANewRowChecksEveryTag(): void {
		$this->tagService->expects($this->once())->method('assertAssignable')->with([7, 8], 'alice');

		$this->business->validateValue([7, 8, 7], $this->column, 'alice', 1, null);
	}

	public function testAnUpdateChecksOnlyTheTagsThatAreAddedOrRemoved(): void {
		$this->cellMapper->method('findAllByRowIdsAndColumnIds')->with([12], [3])->willReturn([$this->cell(7), $this->cell(9)]);
		$this->tagService->expects($this->once())->method('assertAssignable')->with([8, 9], 'alice');

		$this->business->validateValue([7, 8], $this->column, 'alice', 1, 12);
	}

	public function testATagTheUserMayNotAssignIsRefused(): void {
		$this->tagService->method('assertAssignable')->willThrowException(new BadRequestError('The tag Secret cannot be assigned.'));

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The tag Secret cannot be assigned.');

		$this->business->validateValue([8], $this->column, 'alice', 1, null);
	}

	public function testEmptyValuesClearTheCell(): void {
		$this->tagService->expects($this->once())->method('assertAssignable')->with([], 'alice');

		$this->business->validateValue(null, $this->column, 'alice', 1, null);
		$this->assertSame('[]', $this->business->parseValue(null, $this->column));
		$this->assertSame('[]', $this->business->parseValue('', $this->column));
	}

	public function testParsesIdsAndJson(): void {
		$this->assertSame('[7,8]', $this->business->parseValue([7, '8', 7], $this->column));
		$this->assertSame('[7]', $this->business->parseValue('[7]', $this->column));
		$this->assertSame('[7,9]', $this->business->parseValue([['id' => 7, 'name' => 'Urgent'], ['id' => 9]], $this->column), 'tags as cells read them can be written back');
		$this->assertTrue($this->business->canBeParsed('[7, 8]', $this->column));
		$this->assertFalse($this->business->canBeParsed('Urgent', $this->column));
	}

	public function testImportsTagNamesSeparatedByCommas(): void {
		$this->tagService->method('idsForNames')->with(['Urgent', 'Backlog'], 'alice', true)->willReturn([7, 9]);

		$this->assertSame('[7,9]', $this->business->parseDisplayValue('Urgent, Backlog ', $this->column));
	}

	public function testImportsTagNamesAsAJsonList(): void {
		$this->tagService->method('idsForNames')->with(['Urgent, really'], 'alice', true)->willReturn([7]);

		$this->assertSame('[7]', $this->business->parseDisplayValue('["Urgent, really"]', $this->column));
	}

	public function testNamesCanOnlyBeImportedWhenEachCanBeUsed(): void {
		$this->tagService->method('canUseNames')->willReturnCallback(static fn (array $names): bool => $names === ['Urgent']);

		$this->assertTrue($this->business->canBeParsedDisplayValue('Urgent', $this->column));
		$this->assertFalse($this->business->canBeParsedDisplayValue('Urgent, Secret', $this->column), 'one name that cannot be used refuses the cell instead of emptying it');
	}

	public function testANameThatCannotBeResolvedIsNotParsedAsAnEmptyCell(): void {
		$this->tagService->method('idsForNames')->willReturn(null);

		$this->assertFalse($this->business->parseDisplayValue('Secret', $this->column));
	}

	public function testTagsTheUserCannotSeeAreLeftOutOfTheComparison(): void {
		$this->cellMapper->method('findAllByRowIdsAndColumnIds')->willReturn([$this->cell(7), $this->cell(8)]);
		$this->tagService->method('hiddenIds')->with([7, 8], 'alice')->willReturn([8]);
		$this->tagService->expects($this->once())->method('assertAssignable')->with([9, 7], 'alice');

		$this->business->validateValue([9], $this->column, 'alice', 1, 5);
	}

	private function cell(int $tagId): RowCellTag {
		$cell = new RowCellTag();
		$cell->setValue($tagId);
		return $cell;
	}
}
