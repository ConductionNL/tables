<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Model;

use InvalidArgumentException;
use OCA\Tables\Model\FormConfig;
use PHPUnit\Framework\TestCase;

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
			'too many steps' => [['steps' => array_map(static fn (int $id): array => ['columns' => [$id]], range(1, FormConfig::MAX_STEPS + 1))]],
		];
	}

	/**
	 * @dataProvider invalidInputs
	 */
	public function testInvalidInputIsRefused(mixed $input): void {
		$this->expectException(InvalidArgumentException::class);
		FormConfig::createFromInputArray($input);
	}

	public function testRemovingColumnsDropsStepsLeftEmpty(): void {
		$form = FormConfig::createFromInputArray(['steps' => [['title' => 'One', 'columns' => [1, 2]], ['title' => 'Two', 'columns' => [3]]]]);

		$this->assertSame([['title' => 'One', 'columns' => [2]]], $form->withoutColumns([1, 3])?->jsonSerialize()['steps']);
		$this->assertNull($form->withoutColumns([1, 2, 3]));
	}

	public function testMappingColumnsSwapsTheIdsAndDropsWhatDidNotComeAlong(): void {
		$form = FormConfig::createFromInputArray(['steps' => [['title' => 'One', 'columns' => [1, 2]], ['title' => 'Two', 'columns' => [3]]], 'afterSubmit' => 'open', 'confirmation' => 'Thanks']);

		$this->assertSame(
			['steps' => [['title' => 'One', 'columns' => [12, 11]]], 'afterSubmit' => 'open', 'confirmation' => 'Thanks'],
			$form->withColumnsMapped([2 => 11, 1 => 12])?->jsonSerialize(),
		);
		$this->assertNull($form->withColumnsMapped([7 => 70]));
	}
}
