<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\TooManyRequestsError;
use OCA\Tables\Service\AddressSearchService;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IMemcache;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AddressSearchServiceTest extends TestCase {
	private IAppConfig&MockObject $appConfig;
	private IClient&MockObject $client;
	private IMemcache&MockObject $throttle;
	private AddressSearchService $service;

	protected function setUp(): void {
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->client = $this->createMock(IClient::class);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);
		$this->throttle = $this->createMock(IMemcache::class);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->throttle);
		$this->service = new AddressSearchService($this->appConfig, $clientService, $cacheFactory, $this->createMock(LoggerInterface::class));
	}

	private function enable(bool $enabled = true): void {
		$this->appConfig->method('getValueBool')->willReturn($enabled);
	}

	private function answer(string $body): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn($body);
		$this->client->method('get')->willReturn($response);
	}

	public function testTurnedOffSendsNothing(): void {
		$this->enable(false);
		$this->client->expects($this->never())->method('get');
		$this->expectException(NotFoundError::class);
		$this->service->search('Damrak 1, Amsterdam');
	}

	public function testEmptyAddressIsRefused(): void {
		$this->enable();
		$this->client->expects($this->never())->method('get');
		$this->expectException(BadRequestError::class);
		$this->service->search('   ');
	}

	public function testTooLongAddressIsRefused(): void {
		$this->enable();
		$this->client->expects($this->never())->method('get');
		$this->expectException(BadRequestError::class);
		$this->service->search(str_repeat('a', AddressSearchService::MAX_QUERY_LENGTH + 1));
	}

	public function testSecondRequestInTheSameSecondIsRefused(): void {
		$this->enable();
		$this->throttle->method('add')->willReturn(false);
		$this->client->expects($this->never())->method('get');
		$this->expectException(TooManyRequestsError::class);
		$this->service->search('Damrak 1, Amsterdam');
	}

	public function testWithoutAtomicCacheASecondAlreadyTakenIsRefused(): void {
		$this->enable();
		$plainCache = $this->createMock(ICache::class);
		$plainCache->method('get')->willReturn(1);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($plainCache);
		$service = new AddressSearchService($this->appConfig, $this->createMock(IClientService::class), $cacheFactory, $this->createMock(LoggerInterface::class));
		$this->expectException(TooManyRequestsError::class);
		$service->search('Damrak 1, Amsterdam');
	}

	public function testPlacesBecomePoints(): void {
		$this->enable();
		$this->throttle->method('add')->willReturn(true);
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn(json_encode([
			['lat' => '52.3747', 'lon' => '4.8962', 'display_name' => 'Damrak 1, Amsterdam'],
			['lat' => 'north', 'lon' => '4.9'],
			['lat' => '95', 'lon' => '4.9', 'display_name' => 'Out of range'],
			['lat' => '51.9225', 'lon' => '4.47917'],
		]));
		$this->client->expects($this->once())->method('get')
			->with(AddressSearchService::ENDPOINT, $this->callback(fn (array $options) => $options['query']['q'] === 'Damrak 1, Amsterdam'
				&& $options['query']['limit'] === AddressSearchService::MAX_RESULTS
				&& $options['headers']['User-Agent'] === 'Nextcloud Tables'))
			->willReturn($response);

		$this->assertSame([
			['label' => 'Damrak 1, Amsterdam', 'latitude' => 52.3747, 'longitude' => 4.8962],
			['label' => '', 'latitude' => 51.9225, 'longitude' => 4.47917],
		], $this->service->search('  Damrak 1, Amsterdam '));
	}

	public function testAnswerThatIsNoListIsAnError(): void {
		$this->enable();
		$this->throttle->method('add')->willReturn(true);
		$this->answer('"busy"');
		$this->expectException(InternalError::class);
		$this->service->search('Damrak 1, Amsterdam');
	}

	public function testUnreachableServiceIsAnError(): void {
		$this->enable();
		$this->throttle->method('add')->willReturn(true);
		$this->client->method('get')->willThrowException(new \RuntimeException('timeout'));
		$this->expectException(InternalError::class);
		$this->service->search('Damrak 1, Amsterdam');
	}
}
