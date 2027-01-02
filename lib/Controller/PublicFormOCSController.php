<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowCellTagMapper;
use OCA\Tables\Db\Share;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\AssertShareAccessIsAccessible;
use OCA\Tables\Service\PublicFormService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\ValueObject\ShareToken;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\Server;
use Psr\Log\LoggerInterface;

class PublicFormOCSController extends AOCSController {

	public function __construct(
		protected ShareService $shareService,
		protected PublicFormService $publicFormService,
		RowService $rowService,
		protected Row2Mapper $row2Mapper,
		IRequest $request,
		LoggerInterface $logger,
		IL10N $l,
	) {
		parent::__construct($request, $logger, $l, '');
		$rowService->setPublicContext();
		Server::get(RowCellTagMapper::class)->setPublicContext();
	}

	/**
	 * [api v2] Submit a form page shared by link
	 *
	 * The answer says only that the row was created; it carries no row data.
	 *
	 * @param string $token The share token of the form page
	 * @param mixed $data The cell values keyed by column id, only columns the form lists
	 * @return DataResponse<Http::STATUS_OK, array{submitted: bool}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: The row was created
	 * 400: The data names a column the form does not list, or the form lists a column a visitor may not fill
	 * 403: The link does not allow submitting
	 * 404: No public form for this link, or public forms are turned off
	 */
	#[PublicPage]
	#[AssertShareAccessIsAccessible]
	#[ApiRoute(verb: 'POST', url: '/api/2/public/{token}/form', requirements: ['token' => '[a-zA-Z0-9]{16}'])]
	#[OpenAPI]
	#[AnonRateLimit(limit: 10, period: 60)]
	public function submit(string $token, mixed $data): DataResponse {
		try {
			$share = $this->shareService->findByToken(new ShareToken($token));
			$this->row2Mapper->setUserId(Share::ROW_AUTHOR_FORM);

			if (is_string($data)) {
				$data = json_decode($data, true);
			}
			if (!is_array($data)) {
				return $this->handleBadRequestError(new BadRequestError('Invalid data input'));
			}

			$this->publicFormService->submit($share, $data);
			return new DataResponse(['submitted' => true]);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}
}
