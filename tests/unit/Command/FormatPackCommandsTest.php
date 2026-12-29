<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Command;

use OCA\Tables\Command\ImportFormatPack;
use OCA\Tables\Command\RemoveFormatPack;
use OCA\Tables\Errors\FormatImportConflictError;
use OCA\Tables\Errors\FormatInUseError;
use OCA\Tables\Formats\FormatPack;
use OCA\Tables\Formats\FormatPackReader;
use OCA\Tables\Service\FormatPackService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class FormatPackCommandsTest extends TestCase {
	private const IMPORT_RESULT = ['created' => ['nl.bsn'], 'updated' => [], 'replaced' => [], 'kept' => [], 'unchanged' => [], 'skipped' => []];

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function packArguments(): array {
		return [
			'a shipped pack name' => ['nl', false],
			'a relative path' => ['./nl', true],
			'an absolute path' => ['/tmp/nl', true],
			'a file name ending in .json' => ['nl.json', true],
		];
	}

	/**
	 * @dataProvider packArguments
	 */
	public function testReadsAFileOnlyForAnExplicitPath(string $argument, bool $isFile): void {
		$pack = new FormatPack('nl', 'Netherlands', '1.0.0', []);
		$reader = $this->createMock(FormatPackReader::class);
		$reader->expects($isFile ? $this->once() : $this->never())->method('readFile')->with($argument)->willReturn($pack);
		$reader->expects($isFile ? $this->never() : $this->once())->method('readShipped')->with($argument)->willReturn($pack);
		$service = $this->createMock(FormatPackService::class);
		$service->method('import')->willReturn(self::IMPORT_RESULT);

		$tester = new CommandTester(new ImportFormatPack($service, $reader));

		$this->assertSame(0, $tester->execute(['pack' => $argument]));
		$this->assertStringContainsString('Created: nl.bsn', $tester->getDisplay());
	}

	public function testAConflictWithACappedCountSaysThereMayBeMore(): void {
		$reader = $this->createMock(FormatPackReader::class);
		$reader->method('readShipped')->willReturn(new FormatPack('nl', 'Netherlands', '1.0.0', []));
		$service = $this->createMock(FormatPackService::class);
		$service->method('import')->willThrowException(new FormatImportConflictError([[
			'technicalName' => 'nl.bsn', 'label' => 'BSN', 'status' => 'conflict', 'version' => '1.0.0',
			'installedVersion' => '1.0.0', 'installedSource' => 'custom', 'columnsCount' => 2,
			'failingValuesCount' => 1000, 'failingValuesCapped' => true,
		]]));

		$tester = new CommandTester(new ImportFormatPack($service, $reader));

		$this->assertSame(1, $tester->execute(['pack' => 'nl']));
		$this->assertStringContainsString('2 columns use it, at least 1000 stored values would fail', $tester->getDisplay());
	}

	public function testForcedRemovalReportsAFailureOfItsSecondAttempt(): void {
		$service = $this->createMock(FormatPackService::class);
		$service->expects($this->exactly(2))->method('remove')->willReturnCallback(static function (string $name, ?int $confirmed): array {
			throw new FormatInUseError($confirmed === null ? 2 : 3);
		});

		$tester = new CommandTester(new RemoveFormatPack($service));

		$this->assertSame(1, $tester->execute(['pack' => 'nl', '--force' => true]));
		$this->assertStringContainsString('Removing the format breaks 3 columns.', $tester->getDisplay());
	}

	public function testRemovalWithoutForceAsksForIt(): void {
		$service = $this->createMock(FormatPackService::class);
		$service->expects($this->once())->method('remove')->willThrowException(new FormatInUseError(2));

		$tester = new CommandTester(new RemoveFormatPack($service));

		$this->assertSame(1, $tester->execute(['pack' => 'nl']));
		$this->assertStringContainsString('Run again with --force', $tester->getDisplay());
	}
}
