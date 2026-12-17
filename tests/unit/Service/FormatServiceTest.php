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
use OCA\Tables\Errors\FormatInUseError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Formats\FormatLabelTranslator;
use OCA\Tables\Formats\FormatRuleEvaluator;
use OCA\Tables\Formats\PackFormat;
use OCA\Tables\Service\FailingValuesCounter;
use OCA\Tables\Service\FormatService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class FormatServiceTest extends TestCase {
	private const NOW = '2026-10-20 09:00:00';
	private const POSTCODE_RULE = ['match' => [['var' => 'value'], '^[0-9]{4} ?[A-Z]{2}$']];

	private FormatMapper&MockObject $mapper;
	/** @var list<Format> */
	private array $inserted = [];
	private FormatService $service;
	/** @var list<array{string, string}> */
	private array $recounted = [];

	protected function setUp(): void {
		$this->mapper = $this->createMock(FormatMapper::class);
		$this->mapper->method('findAll')->willReturnCallback(fn (): array => [
			self::format(1, 'email', 'text', true, Format::SOURCE_CORE),
			self::format(2, 'iban', 'text', false, Format::SOURCE_CORE),
			self::format(3, 'percentage', 'number', true, Format::SOURCE_CUSTOM),
			...$this->inserted,
		]);
		$this->mapper->method('find')->willReturnCallback(fn (int $id): Format => match ($id) {
			1 => self::format(1, 'email', 'text', true, Format::SOURCE_CORE),
			2 => self::format(2, 'iban', 'text', false, Format::SOURCE_CORE),
			3 => self::format(3, 'percentage', 'number', true, Format::SOURCE_CUSTOM),
			4 => self::format(4, 'nl.kvk', 'text', true, 'pack:nl'),
		});
		$this->mapper->method('insert')->willReturnCallback(function (Format $format): Format {
			$this->inserted[] = $format;
			return $format;
		});
		$this->mapper->method('update')->willReturnArgument(0);
		$this->mapper->method('delete')->willReturnArgument(0);

		$timeFactory = $this->createMock(ITimeFactory::class);
		$timeFactory->method('getDateTime')->willReturnCallback(static fn (): DateTime => new DateTime(self::NOW));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('countUsingFormat')->willReturnCallback(
			static fn (string $type, string $technicalName): int => $technicalName === 'percentage' ? 2 : 0,
		);

		$failingValuesCounter = $this->createMock(FailingValuesCounter::class);
		$failingValuesCounter->method('recountColumnsUsingFormat')->willReturnCallback(function (string $type, string $technicalName): void {
			$this->recounted[] = [$type, $technicalName];
		});

		$this->service = new FormatService($this->mapper, $columnMapper, new FormatRuleEvaluator(), new FormatLabelTranslator($l10n), $timeFactory, $l10n, $failingValuesCounter);
	}

	public function testFindsAnEnabledFormatForItsType(): void {
		$this->assertSame('email', $this->service->findUsableFormat('email', 'text')?->getTechnicalName());
	}

	public function testDoesNotUseAFormatForAnotherType(): void {
		$this->assertNull($this->service->findUsableFormat('email', 'number'));
	}

	public function testDoesNotUseADisabledFormat(): void {
		$this->assertNull($this->service->findUsableFormat('iban', 'text'));
	}

	public function testDoesNotUseAnUnknownFormat(): void {
		$this->assertNull($this->service->findUsableFormat('nl_bsn', 'text'));
	}

	public function testDefinitionsListOnlyEnabledFormatsAndLeaveOutWhoChangedThem(): void {
		$this->assertSame(['email', 'percentage'], array_column($this->service->getEnabledDefinitions(), 'technicalName'));
		$this->assertSame(['technicalName', 'label', 'example', 'type', 'rule', 'version'], array_keys($this->service->getEnabledDefinitions()[0]));
	}

	public function testListsDisabledFormatsOnlyWhenAsked(): void {
		$this->assertCount(2, $this->service->findAll(false));
		$this->assertCount(3, $this->service->findAll(true));
	}

	public function testHidesADisabledFormatWhenAskedForEnabledOnes(): void {
		$this->expectException(NotFoundError::class);

		$this->service->find(2, false);
	}

	public function testCreatesAFormat(): void {
		$format = $this->service->create('nl_postcode', 'Dutch postcode', 'text', self::POSTCODE_RULE, '1234 AB', true, '1.0.0', 'admin');

		$this->assertSame('nl_postcode', $format->getTechnicalName());
		$this->assertSame(Format::SOURCE_CUSTOM, $format->getSource());
		$this->assertSame(self::POSTCODE_RULE, $format->getRuleAsArray());
		$this->assertSame('admin', $format->getCreatedBy());
		$this->assertSame(self::NOW, $format->getCreatedAt());
		$this->assertSame([['text', 'nl_postcode']], $this->recounted, 'columns that already name the format are checked now');
	}

	public function testANamespaceIsSeparatedByDots(): void {
		$this->assertSame('nl.btw-id', $this->service->create('nl.btw-id', 'VAT number (NL)', 'text', self::POSTCODE_RULE, null, true, '1.0.0', 'admin')->getTechnicalName());
	}

	public function testADefinitionFromElsewhereMayNameAnInstalledFormat(): void {
		$this->service->assertValidDefinition(new PackFormat('email', 'Email', null, 'text', '1.0.0', self::POSTCODE_RULE));
		$this->addToAssertionCount(1);
	}

	public function testADefinitionFromElsewhereIsCheckedAsANewFormat(): void {
		foreach ([
			'Bad name' => new PackFormat('Bad name', 'Label', null, 'text', '1.0.0', self::POSTCODE_RULE),
			'long label' => new PackFormat('nl.postcode', str_repeat('l', 256), null, 'text', '1.0.0', self::POSTCODE_RULE),
			'long version' => new PackFormat('nl.postcode', 'Label', null, 'text', str_repeat('1', 33), self::POSTCODE_RULE),
			'failing example' => new PackFormat('nl.postcode', 'Label', 'nope', 'text', '1.0.0', self::POSTCODE_RULE),
		] as $case => $definition) {
			try {
				$this->service->assertValidDefinition($definition);
				$this->fail('Accepted a definition with a ' . $case);
			} catch (BadRequestError) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testForgottenFormatsAreReadAgain(): void {
		$this->assertNotNull($this->service->findUsableFormat('email', 'text'));
		$this->inserted[] = self::format(5, 'nl.kvk', 'text', true, 'pack:nl');
		$this->assertNull($this->service->findUsableFormat('nl.kvk', 'text'));

		$this->service->forgetEnabledFormats();

		$this->assertNotNull($this->service->findUsableFormat('nl.kvk', 'text'));
	}

	public function testCreatedFormatsAreUsableRightAway(): void {
		$this->assertNull($this->service->findUsableFormat('nl_postcode', 'text'));

		$this->service->create('nl_postcode', 'Dutch postcode', 'text', self::POSTCODE_RULE, null, true, '1.0.0', 'admin');

		$this->assertNotNull($this->service->findUsableFormat('nl_postcode', 'text'));
	}

	/**
	 * @dataProvider invalidDefinitions
	 * @param array<string, mixed> $rule
	 */
	public function testRefusesAnInvalidDefinition(string $technicalName, string $type, array $rule, ?string $example, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);

		$this->service->create($technicalName, 'Label', $type, $rule, $example, true, '1.0.0', 'admin');
	}

	/**
	 * @return array<string, array{string, string, array<string, mixed>, ?string, string}>
	 */
	public static function invalidDefinitions(): array {
		return [
			'a name with capitals' => ['NlPostcode', 'text', self::POSTCODE_RULE, null, 'The technical name must start with a letter'],
			'an empty namespace part' => ['nl..postcode', 'text', self::POSTCODE_RULE, null, 'The technical name must start with a letter'],
			'a namespace part starting with a digit' => ['nl.1postcode', 'text', self::POSTCODE_RULE, null, 'The technical name must start with a letter'],
			'a name that is taken' => ['email', 'text', self::POSTCODE_RULE, null, 'A format named email already exists.'],
			'a type without formats' => ['nl_postcode', 'selection', self::POSTCODE_RULE, null, 'Formats can only be made for columns of type text or number.'],
			'a rule that is no operation' => ['nl_postcode', 'text', ['match' => [], 'and' => []], null, 'The rule cannot be used'],
			'a forbidden operation' => ['nl_postcode', 'text', ['log' => [['var' => 'value']]], null, 'The operation log cannot be used in a rule.'],
			'an invalid pattern' => ['nl_postcode', 'text', ['match' => [['var' => 'value'], '(']], null, 'The rule cannot be used'],
			'an example that fails the rule' => ['nl_postcode', 'text', self::POSTCODE_RULE, '12345', 'The example 12345 does not satisfy the rule.'],
			'a number rule matching the value' => ['house_number', 'number', ['match' => [['var' => 'value'], '^[0-9]+$']], null, 'A rule for numbers cannot use match on the value'],
			'a number rule matching the value inside another operation' => ['house_number', 'number', ['and' => [['>' => [['var' => 'value'], 0]], ['match' => [['var' => ['value']], '^[0-9]+$']]]], null, 'A rule for numbers cannot use match on the value'],
		];
	}

	public function testAcceptsANumberRuleWithoutMatch(): void {
		$format = $this->service->create('house_number', 'House number', 'number', ['and' => [['>' => [['var' => 'value'], 0]], ['<' => [['var' => 'value'], 100000]]]], '12', true, '1.0.0', 'admin');

		$this->assertSame('number', $format->getType());
	}

	public function testAcceptsATextRuleMatchingTheValue(): void {
		$format = $this->service->create('nl_postcode', 'Dutch postcode', 'text', ['match' => [['var' => 'value'], '^[0-9]+$']], null, true, '1.0.0', 'admin');

		$this->assertSame('text', $format->getType());
	}

	public function testUpdatesTheDefinitionButKeepsTheNameAndType(): void {
		$format = $this->service->update(3, 'Percent', null, '', false, '2.0.0', 'other_admin');

		$this->assertSame('percentage', $format->getTechnicalName());
		$this->assertSame('number', $format->getType());
		$this->assertSame('Percent', $format->getLabel());
		$this->assertNull($format->getExample());
		$this->assertFalse($format->isEnabled());
		$this->assertSame('2.0.0', $format->getVersion());
		$this->assertSame('other_admin', $format->getUpdatedBy());
	}

	public function testAChangedPackFormatBecomesTheAdministratorsOwn(): void {
		$this->assertSame(Format::SOURCE_CUSTOM, $this->service->update(4, 'KvK number', null, null, null, null, 'admin')->getSource());
	}

	public function testSendingTheSameDefinitionKeepsAPackFormatInThePack(): void {
		$this->assertSame('pack:nl', $this->service->update(4, 'Label of nl.kvk', ['match' => [['var' => 'value'], '@']], null, true, '1.0.0', 'admin')->getSource());
	}

	public function testEnablingAPackFormatKeepsItInThePack(): void {
		$this->assertSame('pack:nl', $this->service->update(4, null, null, null, false, null, 'admin')->getSource());
	}

	public function testOnlyEnablesOrDisablesAFormatShippedWithTables(): void {
		$this->assertFalse($this->service->update(1, null, null, null, false, null, 'admin')->isEnabled());
	}

	public function testAChangedRuleRecountsTheColumnsUsingTheFormat(): void {
		$this->service->update(3, null, ['<=' => [0, ['var' => 'value'], 10]], null, null, null, 'admin');

		$this->assertSame([['number', 'percentage']], $this->recounted);
	}

	public function testEnablingOrDisablingRecountsTheColumnsUsingTheFormat(): void {
		$this->service->update(1, null, null, null, false, null, 'admin');

		$this->assertSame([['text', 'email']], $this->recounted);
	}

	public function testAChangeThatKeepsTheRuleAndStateRecountsNothing(): void {
		$this->service->update(3, 'Percent', null, null, true, '2.0.0', 'admin');

		$this->assertSame([], $this->recounted);
	}

	/**
	 * @return array<string, array{?string, ?array<string, mixed>, ?string, ?string}>
	 */
	public static function definitionChangesProvider(): array {
		return [
			'label' => ['Mail', null, null, null],
			'rule' => [null, self::POSTCODE_RULE, null, null],
			'example' => [null, null, '', null],
			'version' => [null, null, null, '2.0.0'],
		];
	}

	/**
	 * @param array<string, mixed>|null $rule
	 * @dataProvider definitionChangesProvider
	 */
	public function testRefusesToChangeTheDefinitionOfAFormatShippedWithTheApp(?string $label, ?array $rule, ?string $example, ?string $version): void {
		$this->mapper->expects($this->never())->method('update');
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Formats shipped with Tables cannot be changed, but they can be enabled or disabled.');

		$this->service->update(1, $label, $rule, $example, null, $version, 'admin');
	}

	public function testPreviewsAChangeWithoutStoringIt(): void {
		$this->mapper->expects($this->never())->method('update');

		$changed = $this->service->previewUpdate(3, 'Percent', null, null, '2.0.0');

		$this->assertSame('Percent', $changed->getLabel());
		$this->assertSame('Label of percentage', $this->service->find(3, true)->getLabel());
	}

	public function testRefusesToPreviewAChangeToAFormatShippedWithTables(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Formats shipped with Tables cannot be changed, but they can be enabled or disabled.');

		$this->service->previewUpdate(1, 'Mail', null, null, null);
	}

	public function testDeletesAnUnusedFormat(): void {
		$this->mapper->expects($this->once())->method('delete');

		$this->service->delete(4, null);
	}

	public function testRefusesToDeleteAFormatInUseWithoutConfirmingTheBrokenColumns(): void {
		$this->mapper->expects($this->never())->method('delete');

		try {
			$this->service->delete(3, null);
			$this->fail('The format was deleted although two columns use it.');
		} catch (FormatInUseError $e) {
			$this->assertSame(2, $e->brokenColumnsCount);
		}
	}

	public function testRefusesAConfirmationOfAnotherNumberOfColumns(): void {
		$this->expectException(FormatInUseError::class);

		$this->service->delete(3, 1);
	}

	public function testDeletesAFormatInUseOnceTheBrokenColumnsAreConfirmed(): void {
		$this->mapper->expects($this->once())->method('delete');

		$this->assertSame('percentage', $this->service->delete(3, 2)->getTechnicalName());
		$this->assertSame([['number', 'percentage']], $this->recounted);
	}

	public function testRefusesToDeleteAFormatShippedWithTheApp(): void {
		$this->mapper->expects($this->never())->method('delete');
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Formats shipped with Tables cannot be deleted, but they can be disabled.');

		$this->service->delete(1, null);
	}

	private static function format(int $id, string $technicalName, string $type, bool $enabled, string $source): Format {
		$format = new Format();
		$format->setId($id);
		$format->setTechnicalName($technicalName);
		$format->setLabel('Label of ' . $technicalName);
		$format->setType($type);
		$format->setRule($type === 'number' ? '{"<=":[0,{"var":"value"},100]}' : '{"match":[{"var":"value"},"@"]}');
		$format->setEnabled($enabled);
		$format->setVersion('1.0.0');
		$format->setSource($source);
		return $format;
	}
}
