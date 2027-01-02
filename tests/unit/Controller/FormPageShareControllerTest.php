<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\FormPageShareController;
use OCA\Tables\Db\Share;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\PublicFormService;
use OCP\AppFramework\Http;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FormPageShareControllerTest extends TestCase {
	private PublicFormService&MockObject $publicFormService;
	private IEventDispatcher&MockObject $eventDispatcher;
	private IURLGenerator&MockObject $urlGenerator;
	private FormPageShareController $controller;

	protected function setUp(): void {
		$this->publicFormService = $this->createMock(PublicFormService::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->controller = new FormPageShareController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$l10n,
			'owner',
			$this->publicFormService,
			$this->eventDispatcher,
			$this->urlGenerator,
		);
	}

	public function testTheLinkTokenAndItsPageAreAnswered(): void {
		$share = new Share();
		$share->setToken('formLinkToken123');
		$this->publicFormService->expects($this->once())->method('share')->with(4, 12, null)->willReturn($share);
		$this->urlGenerator->expects($this->once())->method('linkToRouteAbsolute')
			->with('tables.publicSharePage.showShare', ['token' => 'formLinkToken123'])
			->willReturn('https://cloud.example/index.php/apps/tables/s/formLinkToken123');

		$response = $this->controller->create(4, 12);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([
			'shareToken' => 'formLinkToken123',
			'url' => 'https://cloud.example/index.php/apps/tables/s/formLinkToken123',
		], $response->getData());
	}

	public function testNoFormPageOrPublicFormsOffIsNotFound(): void {
		$this->publicFormService->method('share')->willThrowException(new NotFoundError('Public forms are turned off'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->create(4, 12)->getStatus());
	}

	public function testAPasswordAgainstThePolicyIsRefusedBeforeSharing(): void {
		$this->eventDispatcher->method('dispatchTyped')->willThrowException(new \Exception('Too short'));
		$this->publicFormService->expects($this->never())->method('share');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->create(4, 12, 'a')->getStatus());
	}

	public function testTheLinksOfAFormPageAreListedWithoutTheirPassword(): void {
		$share = new Share();
		$share->setId(7);
		$share->setToken('formLinkToken123');
		$share->setPassword('hashed');
		$share->setCreatedAt('2026-12-28 06:00:00');
		$this->publicFormService->expects($this->once())->method('links')->with(4, 12)->willReturn([$share]);
		$this->urlGenerator->method('linkToRouteAbsolute')
			->with('tables.publicSharePage.showShare', ['token' => 'formLinkToken123'])
			->willReturn('https://cloud.example/index.php/apps/tables/s/formLinkToken123');

		$response = $this->controller->index(4, 12);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([[
			'id' => 7,
			'url' => 'https://cloud.example/index.php/apps/tables/s/formLinkToken123',
			'hasPassword' => true,
			'createdAt' => '2026-12-28 06:00:00',
		]], $response->getData());
	}

	public function testALinkOfAnotherPageIsNotFound(): void {
		$this->publicFormService->expects($this->once())->method('deleteLink')->with(4, 12, 99)
			->willThrowException(new NotFoundError('Share 99 is no link of page 12'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->destroy(4, 12, 99)->getStatus());
	}

	public function testALinkIsDeleted(): void {
		$this->publicFormService->expects($this->once())->method('deleteLink')->with(4, 12, 7);

		$response = $this->controller->destroy(4, 12, 7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([], $response->getData());
	}
}
