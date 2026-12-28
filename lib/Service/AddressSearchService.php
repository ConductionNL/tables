<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Config\ConfigLexicon;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\TooManyRequestsError;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IMemcache;
use Psr\Log\LoggerInterface;

/**
 * Turns a typed address into points, through Nominatim. It is off until an admin turns it on,
 * because the address leaves the server, and it sends at most one request per second for the
 * whole instance, as Nominatim's usage policy asks.
 */
class AddressSearchService {
	public const ENDPOINT = 'https://nominatim.openstreetmap.org/search';
	public const MAX_QUERY_LENGTH = 200;
	public const MAX_RESULTS = 5;

	private ICache $throttle;

	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly IClientService $clientService,
		ICacheFactory $cacheFactory,
		private readonly LoggerInterface $logger,
	) {
		$this->throttle = $cacheFactory->createDistributed('tables-address-search');
	}

	public function isEnabled(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, ConfigLexicon::ADDRESS_SEARCH_ENABLED, false);
	}

	/**
	 * The places that match an address, best match first.
	 *
	 * @return list<array{label: string, latitude: float, longitude: float}>
	 * @throws NotFoundError when an admin has not turned the address search on
	 * @throws BadRequestError when the address is empty or too long
	 * @throws TooManyRequestsError when this instance already sent a request in this second
	 * @throws InternalError when the search service cannot be reached or answers nonsense
	 */
	public function search(string $address): array {
		if (!$this->isEnabled()) {
			throw new NotFoundError('The address search is turned off');
		}
		$address = trim($address);
		if ($address === '' || mb_strlen($address) > self::MAX_QUERY_LENGTH) {
			throw new BadRequestError('An address has 1 to ' . self::MAX_QUERY_LENGTH . ' characters');
		}
		if (!$this->takeThisSecond()) {
			throw new TooManyRequestsError('One address search per second, try again');
		}

		try {
			$response = $this->clientService->newClient()->get(self::ENDPOINT, [
				'query' => ['q' => $address, 'format' => 'jsonv2', 'limit' => self::MAX_RESULTS],
				'headers' => ['User-Agent' => 'Nextcloud Tables', 'Accept' => 'application/json'],
				'timeout' => 10,
			]);
			$places = json_decode((string)$response->getBody(), true, 8, JSON_THROW_ON_ERROR);
		} catch (\Exception $e) {
			$this->logger->warning('Address search failed: ' . $e->getMessage(), ['exception' => $e]);
			throw new InternalError('The address search is not available');
		}
		if (!is_array($places)) {
			throw new InternalError('The address search answered something unexpected');
		}

		return $this->toPoints($places);
	}

	/**
	 * Claims the current second for one request of the whole instance; false when it is taken.
	 */
	private function takeThisSecond(): bool {
		$key = 'second-' . time();
		if ($this->throttle instanceof IMemcache) {
			return $this->throttle->add($key, 1, 2);
		}
		if ($this->throttle->get($key) !== null) {
			return false;
		}
		return $this->throttle->set($key, 1, 2);
	}

	/**
	 * @param array<array-key, mixed> $places
	 * @return list<array{label: string, latitude: float, longitude: float}>
	 */
	private function toPoints(array $places): array {
		$points = [];
		foreach ($places as $place) {
			if (!is_array($place) || !is_numeric($place['lat'] ?? null) || !is_numeric($place['lon'] ?? null)) {
				continue;
			}
			$latitude = (float)$place['lat'];
			$longitude = (float)$place['lon'];
			if (abs($latitude) > 90 || abs($longitude) > 180) {
				continue;
			}
			$label = is_string($place['display_name'] ?? null) ? $place['display_name'] : '';
			$points[] = ['label' => $label, 'latitude' => $latitude, 'longitude' => $longitude];
			if (count($points) === self::MAX_RESULTS) {
				break;
			}
		}
		return $points;
	}
}
