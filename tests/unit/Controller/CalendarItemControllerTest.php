<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\CalendarItemController;
use OCA\Tables\Service\CalendarItemService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CalendarItemControllerTest extends TestCase {
	private CalendarItemService&MockObject $service;
	private CalendarItemController $controller;

	protected function setUp(): void {
		$this->service = $this->createMock(CalendarItemService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->controller = new CalendarItemController($this->createMock(IRequest::class), $this->createMock(LoggerInterface::class), $l10n, 'alice', $this->service);
	}

	public function testALimitBelowOneIsABadRequest(): void {
		$this->service->expects($this->never())->method('search');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->search('x', 0)->getStatus());
	}

	/** @return array<string, array{0: string}> */
	public static function badKinds(): array {
		return ['trailing comma' => ['event,'], 'unknown' => ['meeting'], 'empty' => ['']];
	}

	#[DataProvider('badKinds')]
	public function testKindsThatAreNoEventOrTaskAreABadRequest(string $kinds): void {
		$this->service->expects($this->never())->method('search');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->search('x', 5, $kinds)->getStatus());
	}

	public function testTheLimitIsCappedAndTheSearchIsForTheSignedInUser(): void {
		$this->service->expects($this->once())->method('search')->with('alice', 'hear', CalendarItemController::MAX_LIMIT, ['task'])->willReturn([]);

		$this->assertSame(Http::STATUS_OK, $this->controller->search('hear', 500, 'task')->getStatus());
	}

	public function testAnItemIsLookedUpForTheSignedInUser(): void {
		$item = ['uid' => 'h-1', 'available' => false, 'type' => null, 'title' => null, 'start' => null, 'end' => null, 'calendar' => null];
		$this->service->expects($this->once())->method('find')->with('alice', 'h-1')->willReturn($item);

		$this->assertSame($item, $this->controller->show('h-1')->getData());
	}
}
