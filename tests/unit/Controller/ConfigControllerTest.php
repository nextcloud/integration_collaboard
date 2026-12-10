<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collaboard\Tests\Controller;

use OCA\Collaboard\AuditLog\Operation;
use OCA\Collaboard\Controller\ConfigController;
use OCA\Collaboard\Service\CollaboardAPIService;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ConfigControllerTest extends TestCase {
	private IConfig&MockObject $config;
	private CollaboardAPIService&MockObject $apiService;
	private ConfigController $controller;
	/** @var list<CriticalActionPerformedEvent> */
	private array $events = [];

	protected function setUp(): void {
		parent::setUp();
		$this->config = $this->createMock(IConfig::class);
		$this->apiService = $this->createMock(CollaboardAPIService::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/settings');
		$eventDispatcher = $this->createMock(IEventDispatcher::class);
		$eventDispatcher->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			$this->events[] = $event;
		});
		$this->controller = new ConfigController(
			'integration_collaboard',
			$this->createMock(IRequest::class),
			$this->config,
			$urlGenerator,
			$this->createMock(IL10N::class),
			$this->createMock(IInitialState::class),
			$this->apiService,
			'alice',
			$this->createMock(LoggerInterface::class),
			$eventDispatcher,
		);
	}

	public function testSetAdminConfigLogsChangedKeyNames(): void {
		$this->controller->setAdminConfig(['client_id' => 'id', 'client_secret' => 'secret']);

		$this->assertEvent(Operation::AdminConfigUpdated, 'Collaboard admin settings were changed: %s', ['changedKeys' => 'client_id, client_secret']);
	}

	public function testDisconnectIsLogged(): void {
		$this->controller->setConfig(['token' => '']);

		$this->assertEvent(Operation::AccountDisconnected, 'Collaboard account of user %s was disconnected', ['userId' => 'alice']);
	}

	public function testOtherUserSettingsAreNotLogged(): void {
		$this->controller->setConfig(['search_enabled' => '1']);

		$this->assertSame([], $this->events);
	}

	public function testOauthConnectionIsLogged(): void {
		$this->config->method('getAppValue')->willReturnMap([
			['integration_collaboard', 'client_id', '', 'id'],
			['integration_collaboard', 'client_secret', '', 'secret'],
			['integration_collaboard', 'use_popup', '0', '0'],
		]);
		$this->config->method('getUserValue')->willReturn('settings');
		$this->apiService->method('requestOAuthAccessToken')->willReturn(['access_token' => 'token']);
		$this->apiService->method('getUserInfo')->willReturn(['Result' => ['UserId' => 7, 'UserName' => 'alice@example.com', 'FirstName' => 'A', 'LastName' => 'B']]);

		$this->controller->oauthRedirect('code', 'state');

		$this->assertEvent(Operation::AccountConnected, 'Collaboard account %s was connected for user %s', ['externalUserName' => 'alice@example.com', 'userId' => 'alice']);
	}

	public function testFailedOauthIsNotLogged(): void {
		$this->config->method('getAppValue')->willReturn('');

		$this->controller->oauthRedirect('code', 'state');

		$this->assertSame([], $this->events);
	}

	/**
	 * @param array<string, string|int> $parameters
	 */
	private function assertEvent(Operation $operation, string $message, array $parameters): void {
		$this->assertCount(1, $this->events);
		$event = $this->events[0];
		$this->assertSame($message, $event->getLogMessage());
		$this->assertSame($parameters, $event->getParameters());
		if (method_exists($event, 'getOperation')) {
			$this->assertSame($operation->value, $event->getOperation());
		}
	}
}
