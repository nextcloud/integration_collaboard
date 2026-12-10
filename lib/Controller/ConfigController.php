<?php
/**
 * Nextcloud - Collaboard
 *
 * This file is licensed under the Affero General Public License version 3 or
 * later. See the COPYING file.
 *
 * @author Julien Veyssier <eneiluj@posteo.net>
 * @author Sami Finnilä <sami.finnila@gmail.com>
 * @copyright Julien Veyssier 2020
 */

namespace OCA\Collaboard\Controller;

use DateTime;
use OCA\Collaboard\AppInfo\Application;
use OCA\Collaboard\AuditLog\Operation;
use OCA\Collaboard\Service\CollaboardAPIService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\PreConditionNotMetException;
use Psr\Log\LoggerInterface;

class ConfigController extends Controller {

	private IConfig $config;
	private CollaboardAPIService $collaboardAPIService;
	private ?string $userId;
	private $initialStateService;
	private LoggerInterface $logger;

	public function __construct(
		string $appName,
		IRequest $request,
		IConfig $config,
		private IURLGenerator $urlGenerator,
		private IL10N $l,
		IInitialState $initialStateService,
		CollaboardAPIService $collaboardAPIService,
		?string $userId,
		LoggerInterface $logger,
		private IEventDispatcher $eventDispatcher,
	) {
		parent::__construct($appName, $request);
		$this->config = $config;
		$this->l = $l;
		$this->collaboardAPIService = $collaboardAPIService;
		$this->userId = $userId;
		$this->initialStateService = $initialStateService;
		$this->logger = $logger;
	}

	/**
	 * @NoAdminRequired
	 *
	 * @return DataResponse
	 */
	public function isUserConnected(): DataResponse {
		$token = $this->config->getUserValue($this->userId, Application::APP_ID, 'token');

		$clientID = $this->config->getAppValue(Application::APP_ID, 'client_id');
		$clientSecret = $this->config->getAppValue(Application::APP_ID, 'client_secret');
		$oauthPossible = $clientID !== '' && $clientSecret !== '';
		$usePopup = $this->config->getAppValue(Application::APP_ID, 'use_popup', '0');

		return new DataResponse([
			'connected' => $token !== '',
			'oauth_possible' => $oauthPossible,
			'use_popup' => ($usePopup === '1'),
			'client_id' => $clientID,
		]);
	}

	/**
	 * set config values
	 * @NoAdminRequired
	 *
	 * @param array $values
	 * @return DataResponse
	 * @throws PreConditionNotMetException
	 */
	public function setConfig(array $values): DataResponse {
		// revoke the token
		if (isset($values['token']) && $values['token'] === '') {
			$this->collaboardAPIService->revokeToken($this->userId);
		}

		foreach ($values as $key => $value) {
			$this->config->setUserValue($this->userId, Application::APP_ID, $key, $value);
		}
		$result = [];

		if (isset($values['token'])) {
			if ($values['token'] && $values['token'] !== '') {
				$result = $this->storeUserInfo();
			} else {
				$this->config->deleteUserValue($this->userId, Application::APP_ID, 'token');
				$this->config->deleteUserValue($this->userId, Application::APP_ID, 'user_id');
				$this->config->deleteUserValue($this->userId, Application::APP_ID, 'user_name');
				$this->config->deleteUserValue($this->userId, Application::APP_ID, 'user_displayname');
				$result['user_id'] = '';
				$result['user_name'] = '';
				$this->eventDispatcher->dispatchTyped(Operation::AccountDisconnected->event(
					'Collaboard account of user %s was disconnected',
					['userId' => $this->userId],
				));
			}
			// if the token is set, cleanup refresh token and expiration date
			$this->config->deleteUserValue($this->userId, Application::APP_ID, 'refresh_token');
			$this->config->deleteUserValue($this->userId, Application::APP_ID, 'token_expires_at');
		}

		$this->logger->info('setConfig', [
			'app' => Application::APP_ID,
			'values' => $values,
			'result' => $result,
		]);

		return new DataResponse($result);
	}

	/**
	 * set admin config values
	 *
	 * @param array $values
	 * @return DataResponse
	 */
	public function setAdminConfig(array $values): DataResponse {
		$this->logger->info('setAdminConfig', [
			'values' => $values,
		]);

		foreach ($values as $key => $value) {
			$this->config->setAppValue(Application::APP_ID, $key, $value);
		}
		if ($values !== []) {
			$this->eventDispatcher->dispatchTyped(Operation::AdminConfigUpdated->event(
				'Collaboard admin settings were changed: %s',
				['changedKeys' => implode(', ', array_keys($values))],
			));
		}
		return new DataResponse(1);
	}

	/**
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @param string $user_name
	 * @param string $user_id
	 * @return TemplateResponse
	 */
	public function popupSuccessPage(string $user_name, string $user_id): TemplateResponse {
		$this->initialStateService->provideInitialState('popup-data', ['user_name' => $user_name, 'user_id' => $user_id]);
		return new TemplateResponse(Application::APP_ID, 'popupSuccess', [], TemplateResponse::RENDER_AS_GUEST);
	}

	/**
	 * receive oauth code and get oauth access token
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @param string $code
	 * @param string $state
	 * @return RedirectResponse
	 */
	public function oauthRedirect(string $code = '', string $state = ''): RedirectResponse {
		$configState = $this->config->getUserValue($this->userId, Application::APP_ID, 'oauth_state');
		$clientID = $this->config->getAppValue(Application::APP_ID, 'client_id');
		$clientSecret = $this->config->getAppValue(Application::APP_ID, 'client_secret');

		$this->logger->info('oauthRedirect', [
			'code' => $code,
			'clientID' => $clientID,
			'clientSecret' => $clientSecret,
		]);

		// anyway, reset state
		$this->config->deleteUserValue($this->userId, Application::APP_ID, 'oauth_state');

		if ($clientID && $clientSecret) {
			$redirect_uri = $this->config->getUserValue($this->userId, Application::APP_ID, 'redirect_uri');
			$result = $this->collaboardAPIService->requestOAuthAccessToken([
				'client_id' => $clientID,
				'client_secret' => $clientSecret,
				'code' => $code,
				'redirect_uri' => $redirect_uri,
				'grant_type' => 'authorization_code'
			], 'POST');

			$this->logger->info('requestOAuthAccessToken', [
				'app' => Application::APP_ID,
				'result' => $result,
			]);

			if (isset($result['access_token'])) {
				$accessToken = $result['access_token'];
				$refreshToken = $result['refresh_token'] ?? '';
				if (isset($result['expires_in'])) {
					$nowTs = (new Datetime())->getTimestamp();
					$expiresAt = $nowTs + (int) $result['expires_in'];
					$this->config->setUserValue($this->userId, Application::APP_ID, 'token_expires_at', (string)$expiresAt);
				}
				$this->config->setUserValue($this->userId, Application::APP_ID, 'token', $accessToken);
				$this->config->setUserValue($this->userId, Application::APP_ID, 'refresh_token', $refreshToken);

				$userInfo = $this->storeUserInfo();
				$this->eventDispatcher->dispatchTyped(Operation::AccountConnected->event(
					'Collaboard account %s was connected for user %s',
					['externalUserName' => $userInfo['user_name'], 'userId' => $this->userId],
				));
				$usePopup = $this->config->getAppValue(Application::APP_ID, 'use_popup', '0') === '1';
				if ($usePopup) {
					return new RedirectResponse(
						$this->urlGenerator->linkToRoute('integration_collaboard.config.popupSuccessPage', [
							'user_name' => $userInfo['user_name'] ?? '',
							'user_id' => $userInfo['user_id'] ?? '',
						])
					);
				} else {
					$oauthOrigin = $this->config->getUserValue($this->userId, Application::APP_ID, 'oauth_origin');
					$this->config->deleteUserValue($this->userId, Application::APP_ID, 'oauth_origin');
					if ($oauthOrigin === 'settings') {
						return new RedirectResponse(
							$this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => 'connected-accounts']) .
							'?collaboardToken=success'
						);
					} elseif ($oauthOrigin === 'app') {
						return new RedirectResponse(
							$this->urlGenerator->linkToRoute(Application::APP_ID . '.page.index')
						);
					}
				}
			}
			$result = $this->l->t('Error getting OAuth access token. ' . $result['error']);
		} else {
			$result = $this->l->t('Error during OAuth exchanges');
		}
		return new RedirectResponse(
			$this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => 'connected-accounts']) .
			'?collaboardToken=error&message=' . urlencode($result)
		);
	}

	/**
	 * @return array
	 */
	private function storeUserInfo(): array {
		$info = $this->collaboardAPIService->getUserInfo($this->userId);
		$this->logger->info('storeUserInfo', [
			'info' => $info,
		]);

		if (isset($info["Result"])) {
			$result = $info["Result"];

			$this->config->setUserValue($this->userId, Application::APP_ID, 'user_id', $result['UserId'] ?? '');
			$this->config->setUserValue($this->userId, Application::APP_ID, 'user_name', $result['UserName'] ?? '');
			$displayName = $result['FirstName'] . ' ' . $result['LastName'];
			$this->config->setUserValue($this->userId, Application::APP_ID, 'user_displayname', $displayName);

			return [
				'user_id' => $result['UserId'] ?? '',
				'user_name' => $result['UserName'] ?? '',
			];
		} else {
			$this->config->setUserValue($this->userId, Application::APP_ID, 'user_id', '');
			$this->config->setUserValue($this->userId, Application::APP_ID, 'user_name', '');
			return [
				'user_id' => '',
				'user_name' => '',
			];
		}
	}
}
