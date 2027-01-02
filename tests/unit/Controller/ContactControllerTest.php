<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\ContactController;
use OCA\Tables\Service\ContactService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ContactControllerTest extends TestCase {
	private ContactService&MockObject $service;
	private ContactController $controller;

	protected function setUp(): void {
		$this->service = $this->createMock(ContactService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->controller = new ContactController($this->createMock(IRequest::class), $this->createMock(LoggerInterface::class), $l10n, 'alice', $this->service);
	}

	public function testALimitBelowOneIsABadRequest(): void {
		$this->service->expects($this->never())->method('search');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->search('jan', 0)->getStatus());
	}

	public function testTheLimitIsCappedAndTheSearchIsForTheSignedInUser(): void {
		$this->service->expects($this->once())->method('search')->with('alice', 'jan', ContactController::MAX_LIMIT)->willReturn([]);

		$this->assertSame(Http::STATUS_OK, $this->controller->search('jan', 500)->getStatus());
	}

	public function testAContactIsLookedUpForTheSignedInUser(): void {
		$contact = ['uid' => 'c-1', 'available' => false, 'displayName' => null, 'organisation' => null, 'email' => null];
		$this->service->expects($this->once())->method('find')->with('alice', 'c-1')->willReturn($contact);

		$this->assertSame($contact, $this->controller->show('c-1')->getData());
	}
}
