<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OC\AppFramework\Utility\TimeFactory;
use OCA\Tables\Db\Format;
use OCA\Tables\Db\FormatMapper;
use OCA\Tables\Migration\SeedCoreFormats;
use OCA\Tables\Service\FailingValuesCounter;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;

class SeedCoreFormatsTest extends DatabaseTestCase {
	private const CORE_FORMATS = ['color', 'duration', 'email', 'iban', 'semver', 'uri', 'url', 'uuid'];

	private FormatMapper $mapper;
	private SeedCoreFormats $seeder;
	private FailingValuesCounter&MockObject $failingValuesCounter;
	/** @var list<string> */
	private array $recounted = [];

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = new FormatMapper($this->connectionAdapter);
		$this->failingValuesCounter = $this->createMock(FailingValuesCounter::class);
		$this->failingValuesCounter->method('recountColumnsUsingFormat')->willReturnCallback(function (string $type, string $technicalName): void {
			$this->recounted[] = $technicalName;
		});
		$this->seeder = new SeedCoreFormats($this->mapper, new TimeFactory(), $this->failingValuesCounter);
		$this->deleteAllFormats();
	}

	protected function tearDown(): void {
		$this->deleteAllFormats();
		$this->runSeeder();
		parent::tearDown();
	}

	public function testInstallsEveryCoreFormatEnabledAndUnowned(): void {
		$this->runSeeder();

		$formats = $this->formatsByName();
		$this->assertSame(self::CORE_FORMATS, array_keys($formats));
		foreach ($formats as $format) {
			$this->assertTrue($format->isEnabled());
			$this->assertNull($format->getCreatedBy());
			$this->assertSame(Format::SOURCE_CORE, $format->getSource());
			$this->assertSame('text', $format->getType());
			$this->assertSame('1.0.0', $format->getVersion());
			$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $format->getCreatedAt());
			$this->assertNotEmpty($format->getRuleAsArray());
		}
	}

	public function testInstallsASynonymWithTheRuleOfTheFormatItNames(): void {
		$this->runSeeder();

		$formats = $this->formatsByName();
		$this->assertSame('URL', $formats['url']->getLabel());
		$this->assertSame($formats['uri']->getRule(), $formats['url']->getRule());
		$this->assertSame($formats['uri']->getType(), $formats['url']->getType());
		$this->assertSame($formats['uri']->getVersion(), $formats['url']->getVersion());
	}

	public function testInstallingACoreFormatCountsTheColumnsUsingIt(): void {
		$this->runSeeder();

		$this->assertEqualsCanonicalizing(self::CORE_FORMATS, $this->recounted);
	}

	public function testInstallingACoreFormatLaterCountsTheColumnsImportedWithIt(): void {
		$this->runSeeder();
		$this->mapper->delete($this->formatsByName()['iban']);
		$this->recounted = [];

		$this->runSeeder();

		$this->assertSame(['iban'], $this->recounted);
	}

	public function testRunningTwiceDoesNotDuplicateFormats(): void {
		$this->runSeeder();
		$this->recounted = [];
		$this->runSeeder();

		$this->assertCount(count(self::CORE_FORMATS), $this->mapper->findAll());
		$this->assertSame([], $this->recounted, 'an unchanged rule needs no new count');
	}

	public function testRefreshesAnUnmodifiedCoreFormatFromAnOlderVersion(): void {
		$this->runSeeder();
		$email = $this->formatsByName()['email'];
		$email->setVersion('0.9.0');
		$email->setRule('{"==":[1,1]}');
		$email->setEnabled(false);
		$this->mapper->update($email);
		$this->recounted = [];

		$this->runSeeder();

		$this->assertSame(['email'], $this->recounted, 'a refreshed rule counts the failing values again');
		$email = $this->formatsByName()['email'];
		$this->assertSame('1.0.0', $email->getVersion());
		$this->assertArrayHasKey('match', $email->getRuleAsArray());
		$this->assertFalse($email->isEnabled(), 'refreshing a definition keeps whether it is enabled');
		$this->assertSame(Format::SOURCE_CORE, $email->getSource());
	}

	public function testMarksCoreFormatsSeededBeforeTheSourceColumnExisted(): void {
		$this->runSeeder();
		$email = $this->formatsByName()['email'];
		$email->setSource(Format::SOURCE_CUSTOM);
		$this->mapper->update($email);

		$this->runSeeder();

		$this->assertSame(Format::SOURCE_CORE, $this->formatsByName()['email']->getSource());
	}

	public function testLeavesFormatsAnAdministratorCreated(): void {
		$custom = new Format();
		$custom->setTechnicalName('postcode');
		$custom->setLabel('Postal code');
		$custom->setType('text');
		$custom->setRule('{"match":[{"var":"value"},"^[0-9]{4}$"]}');
		$custom->setEnabled(true);
		$custom->setSource(Format::SOURCE_CUSTOM);
		$custom->setVersion('1');
		$custom->setCreatedAt('2026-10-01 12:00:00');
		$custom->setCreatedBy('admin');
		$custom->setUpdatedAt('2026-10-01 12:00:00');
		$this->mapper->insert($custom);

		$this->runSeeder();

		$formats = $this->formatsByName();
		$this->assertCount(count(self::CORE_FORMATS) + 1, $formats);
		$this->assertSame('1', $formats['postcode']->getVersion());
	}

	private function runSeeder(): void {
		$this->seeder->run($this->createMock(IOutput::class));
	}

	/**
	 * @return array<string, Format>
	 */
	private function formatsByName(): array {
		$formats = [];
		foreach ($this->mapper->findAll() as $format) {
			$formats[$format->getTechnicalName()] = $format;
		}
		return $formats;
	}

	private function deleteAllFormats(): void {
		$this->connection->getQueryBuilder()->delete('tables_formats')->executeStatement();
	}
}
