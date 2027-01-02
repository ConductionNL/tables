<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Model;

use InvalidArgumentException;
use OCA\Tables\Model\WidgetStyle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WidgetStyleTest extends TestCase {
	public function testThemeColoursAreKept(): void {
		$style = WidgetStyle::createFromInputArray(['background' => 'primary', 'border' => 'error']);

		$this->assertSame(['background' => 'primary', 'border' => 'error'], $style->jsonSerialize());
		$this->assertFalse($style->isEmpty());
	}

	public function testNoInputAndEmptyPartsAreNoStyle(): void {
		$this->assertTrue(WidgetStyle::createFromInputArray(null)->isEmpty());
		$this->assertTrue(WidgetStyle::createFromInputArray([])->isEmpty());
		$this->assertSame(['background' => null, 'border' => 'warning'], WidgetStyle::createFromInputArray(['background' => '', 'border' => 'warning'])->jsonSerialize());
	}

	public static function refusedInput(): array {
		return [
			'free colour' => [['background' => '#ff0000']],
			'unknown theme name' => [['border' => 'purple']],
			'not a string' => [['background' => 3]],
			'unknown part' => [['padding' => 'primary']],
			'a list' => [['primary']],
			'a string' => ['primary'],
		];
	}

	#[DataProvider('refusedInput')]
	public function testAnythingButThemeColoursIsRefused(mixed $input): void {
		$this->expectException(InvalidArgumentException::class);

		WidgetStyle::createFromInputArray($input);
	}

	public function testAStoredStyleIsReadBackAndAnInvalidOneReadsAsNone(): void {
		$this->assertSame('success', WidgetStyle::fromStored('{"background":"success","border":null}')->background);
		$this->assertTrue(WidgetStyle::fromStored('{"background":"#000"}')->isEmpty());
		$this->assertTrue(WidgetStyle::fromStored('not json')->isEmpty());
		$this->assertTrue(WidgetStyle::fromStored(null)->isEmpty());
	}
}
