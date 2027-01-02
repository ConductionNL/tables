<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Model;

use InvalidArgumentException;
use JsonException;
use OCA\Tables\Model\FormConfig;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class FormConfigTest extends TestCase {

	public function testStepsKeepTheirOrderAndDefaultsAreFilledIn(): void {
		$form = FormConfig::createFromInputArray(['steps' => [['title' => ' About you ', 'columns' => [5, 2]], ['columns' => [9]]]]);

		$this->assertSame([5, 2, 9], $form->getColumnIds());
		$this->assertSame([
			'steps' => [['title' => 'About you', 'columns' => [5, 2]], ['title' => null, 'columns' => [9]]],
			'afterSubmit' => FormConfig::AFTER_SUBMIT_CONFIRM,
			'confirmation' => null,
		], $form->jsonSerialize());
	}

	public function testTheStoredTextReadsBackTheSame(): void {
		$form = FormConfig::createFromInputArray(['steps' => [['columns' => [1]]], 'afterSubmit' => 'open', 'confirmation' => 'Thanks']);

		$this->assertSame($form->jsonSerialize(), FormConfig::fromJson($form->toJson())->jsonSerialize());
	}

	public static function invalidInputs(): array {
		return [
			'not an object' => ['steps'],
			'no steps' => [['steps' => []]],
			'steps as a map' => [['steps' => ['a' => ['columns' => [1]]]]],
			'an empty step' => [['steps' => [['columns' => []]]]],
			'a column that is no id' => [['steps' => [['columns' => ['1']]]]],
			'a column of zero' => [['steps' => [['columns' => [0]]]]],
			'a column twice' => [['steps' => [['columns' => [1]], ['columns' => [1]]]]],
			'an unknown after-submit' => [['steps' => [['columns' => [1]]], 'afterSubmit' => 'redirect']],
			'a title that is no text' => [['steps' => [['title' => 3, 'columns' => [1]]]]],
			'too many columns' => [['steps' => [['columns' => range(1, FormConfig::MAX_COLUMNS + 1)]]]],
			'a step title that is too long' => [['steps' => [['title' => str_repeat('a', FormConfig::STEP_TITLE_MAX_LENGTH + 1), 'columns' => [1]]]]],
			'a confirmation that is too long' => [['steps' => [['columns' => [1]]], 'confirmation' => str_repeat('a', FormConfig::CONFIRMATION_MAX_LENGTH + 1)]],
			'too many steps' => [['steps' => array_map(static fn (int $id): array => ['columns' => [$id]], range(1, FormConfig::MAX_STEPS + 1))]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidInputs')]
	public function testInvalidInputIsRefused(mixed $input): void {
		$this->expectException(InvalidArgumentException::class);
		FormConfig::createFromInputArray($input);
	}

	public function testTheLimitsThemselvesAreAccepted(): void {
		$form = FormConfig::createFromInputArray([
			'steps' => [['title' => str_repeat('a', FormConfig::STEP_TITLE_MAX_LENGTH), 'columns' => range(1, FormConfig::MAX_COLUMNS)]],
			'confirmation' => str_repeat('b', FormConfig::CONFIRMATION_MAX_LENGTH),
		]);

		$this->assertCount(FormConfig::MAX_COLUMNS, $form->getColumnIds());
	}

	public function testAWhitespaceTitleIsNoTitle(): void {
		$form = FormConfig::createFromInputArray(['steps' => [['title' => '   ', 'columns' => [1]]], 'confirmation' => ' ']);

		$this->assertNull($form->jsonSerialize()['steps'][0]['title']);
		$this->assertNull($form->jsonSerialize()['confirmation']);
	}

	public function testMessagesCountStepsFromOne(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Step 1 lists at least one column.');
		FormConfig::createFromInputArray(['steps' => [['columns' => []]]]);
	}

	public function testAConfirmationThatIsTooLongIsNamedAsTheConfirmation(): void {
		$this->expectExceptionMessage('The confirmation is text of at most ' . FormConfig::CONFIRMATION_MAX_LENGTH . ' characters.');
		FormConfig::createFromInputArray(['steps' => [['columns' => [1]]], 'confirmation' => str_repeat('a', FormConfig::CONFIRMATION_MAX_LENGTH + 1)]);
	}

	public function testBrokenStoredTextThrowsFromFromJson(): void {
		$this->expectException(JsonException::class);
		FormConfig::fromJson('{"steps":');
	}

	public function testStoredTextThatNoLongerValidatesThrowsFromFromJson(): void {
		$this->expectException(InvalidArgumentException::class);
		FormConfig::fromJson('{"steps":[]}');
	}

	public function testStoredTextThatNoLongerValidatesIsLoggedWithItsPage(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with($this->stringContains('no longer reads'), $this->callback(static fn (array $context): bool => $context['pageId'] === 12));
		$this->overwriteService(LoggerInterface::class, $logger);
		try {
			$this->assertNull(FormConfig::decode('{"steps":[]}', 12));
		} finally {
			$this->restoreService(LoggerInterface::class);
		}
	}

	public function testStoredTextThatNoLongerValidatesDecodesToNothing(): void {
		$this->assertNull(FormConfig::decode(null));
		$this->assertNull(FormConfig::decode(''));
		$this->assertNull(FormConfig::decode('{"steps":'));
		$this->assertNull(FormConfig::decode('{"steps":[]}'));
		$this->assertNull(FormConfig::decode(json_encode(['steps' => [['columns' => [7, 7]]]])));
		$form = FormConfig::createFromInputArray(['steps' => [['columns' => [7]]]]);
		$this->assertEquals($form, FormConfig::decode($form->toJson()));
	}

	public function testRemovingColumnsDropsStepsLeftEmpty(): void {
		$form = FormConfig::createFromInputArray(['steps' => [['title' => 'One', 'columns' => [1, 2]], ['title' => 'Two', 'columns' => [3]]]]);

		$this->assertSame([['title' => 'One', 'columns' => [2]]], $form->withoutColumns([1, 3])?->jsonSerialize()['steps']);
		$this->assertNull($form->withoutColumns([1, 2, 3]));
	}
}
