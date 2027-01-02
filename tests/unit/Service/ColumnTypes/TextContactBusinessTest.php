<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\ColumnTypes\TextContactBusiness;
use OCA\Tables\Service\ContactService;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TextContactBusinessTest extends TestCase {
	/** A vCard UID from another system: free text with spaces and angle brackets. */
	private const FREE_FORM_UID = '<crm contact 42>@example.com';

	private ContactService&MockObject $contacts;
	private TextContactBusiness $business;
	private Column $column;

	protected function setUp(): void {
		$this->contacts = $this->createMock(ContactService::class);
		$this->contacts->method('find')->willReturnCallback(fn (string $userId, string $uid): array => [
			'uid' => $uid,
			'available' => $userId === 'alice' && in_array($uid, ['c-1', self::FREE_FORM_UID], true),
			'displayName' => null,
			'organisation' => null,
			'email' => null,
		]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->business = new TextContactBusiness($this->createMock(LoggerInterface::class), $this->contacts, $l10n);
		$this->column = new Column();
		$this->column->setTitle('Applicant');
		$this->column->setType(Column::TYPE_TEXT);
		$this->column->setSubtype(Column::SUBTYPE_TEXT_CONTACT);
	}

	public function testTheUidIsStoredAsText(): void {
		$this->assertSame('"c-1"', $this->business->parseValue('c-1', $this->column));
		$this->assertSame('""', $this->business->parseValue(null, $this->column));
		$this->assertSame('""', $this->business->parseValue(str_repeat('x', 256), $this->column));
	}

	public function testAUidOfAnyShapeIsWrittenThroughTheApi(): void {
		$this->business->validateValue(self::FREE_FORM_UID, $this->column, 'alice', 3, 7);
		$this->assertSame(json_encode(self::FREE_FORM_UID), $this->business->parseValue(self::FREE_FORM_UID, $this->column));
	}

	public function testAUidOfAnyShapeIsKeptOnARowImport(): void {
		$this->assertTrue($this->business->canBeParsedDisplayValue(self::FREE_FORM_UID, $this->column));
		$this->assertSame(json_encode(self::FREE_FORM_UID), $this->business->parseDisplayValue(self::FREE_FORM_UID, $this->column));
	}

	public function testATooLongUidIsRefusedWithTheLimit(): void {
		$this->contacts->expects($this->never())->method('find');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('must be a UID of at most 255 characters');
		$this->business->validateValue(str_repeat('x', 256), $this->column, 'alice', 3, 7);
	}

	public function testAReadableContactIsAccepted(): void {
		$this->business->validateValue('c-1', $this->column, 'alice', 3, 7);
		$this->business->validateValue('', $this->column, 'bob', 3, 7);
		$this->addToAssertionCount(1);
	}

	public function testAContactTheWriterCannotReadIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('can only hold a contact you can read');
		$this->business->validateValue('c-1', $this->column, 'bob', 3, 7);
	}

	public function testACellAsItReadsIsWrittenBackAsItsUid(): void {
		$asItReads = ['uid' => 'c-1', 'available' => true, 'title' => 'Shown'];

		$this->assertSame('"c-1"', $this->business->parseValue($asItReads, $this->column));
		$this->assertTrue($this->business->canBeParsed($asItReads, $this->column));
		$this->business->validateValue($asItReads, $this->column, 'alice', 3, 7);
	}

	public function testAnArrayWithoutAUidIsRefused(): void {
		$this->contacts->expects($this->never())->method('find');

		$this->assertFalse($this->business->canBeParsed(['title' => 'x'], $this->column));
		$this->expectException(BadRequestError::class);
		$this->business->validateValue(['uid' => 42], $this->column, 'alice', 3, 7);
	}

	public function testCanBeParsed(): void {
		$this->assertTrue($this->business->canBeParsed('c-1', $this->column));
		$this->assertTrue($this->business->canBeParsed(null, $this->column));
		$this->assertFalse($this->business->canBeParsed(str_repeat('x', 300), $this->column));
	}
}
