<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Service\CalendarItemService;
use OCA\Tables\Service\ContactService;
use OCP\Contacts\IManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ContactServiceTest extends TestCase {
	private IManager&MockObject $manager;
	private ContactService $service;
	/** @var list<array<string, mixed>> */
	private array $contacts = [];

	protected function setUp(): void {
		$this->manager = $this->createMock(IManager::class);
		$this->manager->method('isEnabled')->willReturn(true);
		$this->manager->method('search')->willReturnCallback(
			fn (string $pattern, array $properties, array $options): array => array_values(array_filter(
				$this->contacts,
				function (array $contact) use ($pattern, $properties, $options): bool {
					foreach ($properties as $property) {
						$values = (array)($contact[$property] ?? []);
						foreach ($values as $value) {
							// like the server, which matches a part of the value unless the search is strict
							if (($options['strict_search'] ?? false) ? $value === $pattern : str_contains(strtolower((string)$value), strtolower($pattern))) {
								return true;
							}
						}
					}
					return false;
				},
			)),
		);
		$this->service = new ContactService($this->manager, $this->sessionOf('alice'), $this->createMock(LoggerInterface::class));
	}

	public function testAContactIsFoundByItsUid(): void {
		$this->contacts = [
			['UID' => 'c-1', 'FN' => 'Jan Jansen', 'ORG' => 'Gemeente', 'EMAIL' => ['jan@example.com', 'j@example.com']],
			['UID' => 'c-10', 'FN' => 'Piet'],
		];

		$this->assertSame([
			'uid' => 'c-1',
			'available' => true,
			'displayName' => 'Jan Jansen',
			'organisation' => 'Gemeente',
			'email' => 'jan@example.com',
		], $this->service->find('alice', 'c-1'));
	}

	public function testTheLookupIsExactAndCached(): void {
		$this->contacts = [['UID' => 'c-10', 'FN' => 'Piet']];
		$this->manager->expects($this->once())->method('search')->with('c-1', ['UID'], $this->callback(fn (array $options): bool => ($options['strict_search'] ?? false) === true));

		$this->assertFalse($this->service->find('alice', 'c-1')['available']);
		$this->assertFalse($this->service->find('alice', 'c-1')['available']);
	}

	public function testTheExactContactIsFoundAmongManyWhoseUidContainsIt(): void {
		$this->contacts = array_map(fn (int $i): array => ['UID' => 'crm-1' . $i, 'FN' => 'Other ' . $i], range(0, 9));
		$this->contacts[] = ['UID' => 'crm-1', 'FN' => 'Jan'];

		$this->assertSame('Jan', $this->service->find('alice', 'crm-1')['displayName']);
	}

	public function testALookupForAnotherUserThanTheSignedInOneIsUnavailable(): void {
		$this->contacts = [['UID' => 'c-1', 'FN' => 'Jan']];
		$this->manager->expects($this->never())->method('search');

		$this->assertFalse($this->service->find('bob', 'c-1')['available']);
		$this->assertSame([], $this->service->search('bob', 'Jan', 10));
	}

	public function testALookupWithoutASignedInUserIsUnavailable(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('isEnabled')->willReturn(true);
		$manager->expects($this->never())->method('search');
		$service = new ContactService($manager, $this->sessionOf(null), $this->createMock(LoggerInterface::class));

		$this->assertFalse($service->find('alice', 'c-1')['available']);
	}

	public function testAnAccountOfTheSystemAddressBookIsUnavailable(): void {
		$this->contacts = [['UID' => 'bob', 'FN' => 'Bob', 'isLocalSystemBook' => true]];

		$this->assertFalse($this->service->find('alice', 'bob')['available']);
	}

	public function testAContactTheUserCannotSeeIsUnavailable(): void {
		$contact = $this->service->find('alice', 'c-404');

		$this->assertSame(['uid' => 'c-404', 'available' => false, 'displayName' => null, 'organisation' => null, 'email' => null], $contact);
	}

	public function testAPublicReaderSeesNothing(): void {
		$this->contacts = [['UID' => 'c-1', 'FN' => 'Jan']];
		$this->manager->expects($this->never())->method('search');

		$this->assertFalse($this->service->find('', 'c-1')['available']);
		$this->assertSame([], $this->service->search('', 'Jan', 10));
	}

	public function testDisabledContactsReadAsUnavailable(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('isEnabled')->willReturn(false);
		$manager->expects($this->never())->method('search');
		$service = new ContactService($manager, $this->sessionOf('alice'), $this->createMock(LoggerInterface::class));

		$this->assertFalse($service->find('alice', 'c-1')['available']);
	}

	public function testAFailingSearchDoesNotFailTheLookup(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('isEnabled')->willReturn(true);
		$manager->method('search')->willThrowException(new \RuntimeException('down'));
		$service = new ContactService($manager, $this->sessionOf('alice'), $this->createMock(LoggerInterface::class));

		$this->assertFalse($service->find('alice', 'c-1')['available']);
		$this->assertSame([], $service->search('alice', 'Jan', 5));
	}

	public function testSearchMatchesNameOrganisationAndEmailUpToTheLimitWithoutAccounts(): void {
		$this->contacts = [
			['UID' => 'c-1', 'FN' => 'Jan Jansen'],
			['UID' => 'c-2', 'FN' => 'Anna', 'ORG' => 'Jansen BV'],
			['UID' => 'c-3', 'FN' => 'Kees', 'EMAIL' => ['kees@jansen.example']],
			['UID' => 'jan', 'FN' => 'Jan (account)', 'isLocalSystemBook' => true],
			['UID' => 'c-4', 'FN' => 'Someone else'],
		];

		$this->assertSame(['c-1', 'c-2', 'c-3'], array_column($this->service->search('alice', 'jans', 10), 'uid'));
		$this->assertSame(['c-1', 'c-2'], array_column($this->service->search('alice', 'jans', 2), 'uid'));
	}

	public function testResolveCellsReplacesOnlyContactCells(): void {
		$this->contacts = [['UID' => 'c-1', 'FN' => 'Jan']];
		$row = ['id' => 1, 'data' => [['columnId' => 5, 'value' => 'c-1'], ['columnId' => 6, 'value' => 'text'], ['columnId' => 5, 'value' => '']]];

		$resolved = $this->service->resolveCells($row, [5], 'alice');

		$this->assertSame('Jan', $resolved['data'][0]['value']['displayName']);
		$this->assertSame('text', $resolved['data'][1]['value']);
		$this->assertSame('', $resolved['data'][2]['value']);
	}

	/**
	 * @return list<array{0: mixed, 1: bool}>
	 */
	public static function uids(): array {
		return [['4f1c-aa@example.com', true], ['', false], [str_repeat('a', 256), false], [str_repeat('a', 255), true], ["a\nb", true], [42, false], [null, false], ['urn:uuid:0f2c4a1e-9b1d-4c6e-8a3f-5d7e9b1c2a4f', true], ['uid with spaces <x>', true], ['<abc>', true], ['https://crm.example.com/people/42?v=1', true]];
	}

	#[DataProvider('uids')]
	public function testWellFormedUids(mixed $uid, bool $expected): void {
		$this->assertSame($expected, ContactService::isWellFormedUid($uid));
	}

	#[DataProvider('uids')]
	public function testAContactUidFollowsTheCalendarUidRule(mixed $uid): void {
		$this->assertSame(CalendarItemService::isWellFormedUid($uid), ContactService::isWellFormedUid($uid));
	}

	private function sessionOf(?string $uid): IUserSession {
		$session = $this->createMock(IUserSession::class);
		$user = null;
		if ($uid !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
		}
		$session->method('getUser')->willReturn($user);
		return $session;
	}
}
