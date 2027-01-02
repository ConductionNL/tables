<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\PublicFormOCSController;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\Share;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\PublicFormService;
use OCA\Tables\Share\ShareContext;
use OCP\AppFramework\Http;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * The anonymous submit route of a form link: how it reads the data, the author it stores
 * the row under, and which status each refusal answers.
 */
class PublicFormOCSControllerTest extends TestCase {
	private const TOKEN = 'abcdefgh12345678';

	private Share $share;
	private PublicFormService&MockObject $publicFormService;
	private Row2Mapper&MockObject $row2Mapper;
	private PublicFormOCSController $controller;

	protected function setUp(): void {
		$this->share = new Share();
		$this->share->setId(41);
		$this->share->setNodeType('page');
		$this->share->setNodeId(12);

		// the share the middleware loaded for the token of the request
		$shareContext = new ShareContext();
		$shareContext->setShare($this->share);
		$this->publicFormService = $this->createMock(PublicFormService::class);
		$this->row2Mapper = $this->createMock(Row2Mapper::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$reflection = new ReflectionClass(PublicFormOCSController::class);
		$this->controller = $reflection->newInstanceWithoutConstructor();
		$properties = [
			'shareContext' => $shareContext,
			'publicFormService' => $this->publicFormService,
			'row2Mapper' => $this->row2Mapper,
			'logger' => $this->createMock(LoggerInterface::class),
			'n' => $l10n,
		];
		foreach ($properties as $name => $value) {
			$reflection->getProperty($name)->setValue($this->controller, $value);
		}
	}

	public function testASubmitAnswersThatTheRowWasCreatedWithoutRowData(): void {
		$this->publicFormService->expects($this->once())->method('submit')->with($this->share, ['5' => 'Ann']);

		$response = $this->controller->submit(self::TOKEN, ['5' => 'Ann']);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['submitted' => true], $response->getData());
	}

	public function testDataSentAsAJsonStringIsDecoded(): void {
		$this->publicFormService->expects($this->once())->method('submit')->with($this->share, ['5' => 'Ann', '9' => 3]);

		$this->assertSame(Http::STATUS_OK, $this->controller->submit(self::TOKEN, '{"5":"Ann","9":3}')->getStatus());
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function dataThatIsNoList(): array {
		return [
			'text' => ['x'],
			'a JSON number' => ['12'],
			'a number' => [12],
			'null' => [null],
		];
	}

	#[DataProvider('dataThatIsNoList')]
	public function testDataThatIsNoListIsABadRequest(mixed $data): void {
		$this->publicFormService->expects($this->never())->method('submit');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->submit(self::TOKEN, $data)->getStatus());
	}

	public function testTheRowIsStoredUnderThePublicFormAuthorAndNotTheToken(): void {
		$this->row2Mapper->expects($this->once())->method('setUserId')->with($this->callback(
			static fn (string $author): bool => $author === Share::ROW_AUTHOR_FORM && !str_contains($author, self::TOKEN),
		));

		$this->controller->submit(self::TOKEN, ['5' => 'Ann']);
	}

	/**
	 * @return array<string, array{0: \Exception, 1: int}>
	 */
	public static function refusals(): array {
		return [
			'no create right' => [new PermissionError('This link does not allow submitting'), Http::STATUS_FORBIDDEN],
			'no form' => [new NotFoundError('No public form for this link'), Http::STATUS_NOT_FOUND],
			'a column not on the form' => [new BadRequestError('Column 6 is not part of this form'), Http::STATUS_BAD_REQUEST],
			'an internal error' => [new InternalError('broken'), Http::STATUS_INTERNAL_SERVER_ERROR],
			'any other error' => [new \RuntimeException('broken'), Http::STATUS_INTERNAL_SERVER_ERROR],
		];
	}

	#[DataProvider('refusals')]
	public function testEachRefusalAnswersItsStatus(\Exception $refusal, int $status): void {
		$this->publicFormService->method('submit')->willThrowException($refusal);

		$this->assertSame($status, $this->controller->submit(self::TOKEN, ['5' => 'Ann'])->getStatus());
	}
}
