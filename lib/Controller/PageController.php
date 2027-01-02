<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Service\ConfigService;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\MapTileService;
use OCA\Tables\Service\NodeService;
use OCA\Tables\Service\ShareService;
use OCA\Text\Event\LoadEditor;
use OCA\Viewer\Event\LoadViewer;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\INavigationManager;
use OCP\IRequest;
use OCP\Util;

class PageController extends Controller {

	public function __construct(
		IRequest $request,
		protected IEventDispatcher $eventDispatcher,
		protected INavigationManager $navigationManager,
		protected IInitialState $initialState,
		protected ShareService $shareService,
		protected NodeService $nodeService,
		protected ConfigService $configService,
		protected MapTileService $mapTileService,
		protected FormatService $formatService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Render default template
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	public function index(): TemplateResponse {
		Util::addScript(Application::APP_ID, 'tables-main');
		$this->loadStyles();
		$this->initialState->provideInitialState('rowsPagingThreshold', $this->configService->getRowsPagingThreshold());
		$this->initialState->provideLazyInitialState('formats', fn () => $this->formatService->getEnabledDefinitions());

		if (class_exists(LoadViewer::class)) {
			$this->eventDispatcher->dispatchTyped(new LoadViewer());
		}

		if (class_exists(LoadEditor::class)) {
			$this->eventDispatcher->dispatchTyped(new LoadEditor());
		}

		$this->initialState->provideInitialState('mapTileUrl', $this->mapTileService->tileUrl());
		$response = new TemplateResponse(Application::APP_ID, 'main');
		$policy = new ContentSecurityPolicy();
		$this->mapTileService->addToPolicy($policy);
		$response->setContentSecurityPolicy($policy);
		return $response;
	}

	/**
	 * Render default template
	 *
	 * @psalm-param int<0, max> $appId
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
	public function context(int $contextId): TemplateResponse {
		$navId = Application::APP_ID . '_application_' . $contextId;
		$this->navigationManager->setActiveEntry($navId);

		$this->initialState->provideInitialState('contextId', $contextId);

		return $this->index();
	}

	protected function loadStyles(): void {
		Util::addStyle(Application::APP_ID, 'grid');
		Util::addStyle(Application::APP_ID, 'modal');
		Util::addStyle(Application::APP_ID, 'tiptap');
		Util::addStyle(Application::APP_ID, 'error');
	}
}
