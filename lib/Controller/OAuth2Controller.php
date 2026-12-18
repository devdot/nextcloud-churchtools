<?php

declare(strict_types=1);

namespace OCA\ChurchToolsIntegration\Controller;

use Devdot\ChurchTools\OAuth2\Client\Provider\ChurchTools;
use Exception;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\Authentication\Token\IProvider;
use OCP\Authentication\Token\IToken;
use OCP\Common\Exception\NotFoundException;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\IAvatarManager;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * @psalm-api
 */
class OAuth2Controller extends Controller {
	private bool $enabled;
	private ChurchTools $provider;

	public function __construct(
		string $AppName,
		IRequest $request,
		private IAppConfig $config,
		private IUserConfig $userConfig,
		private IURLGenerator $urlGenerator,
		private IUserManager $userManager,
		private IGroupManager $groupManager,
		private IAvatarManager $avatarManager,
		private ISession $session,
		private IUserSession $userSession,
		private IProvider $tokenProvider,
		private LoggerInterface $logger,
	) {
		parent::__construct($AppName, $request);

		$this->enabled = $this->config->getValueBool($this->appName, 'oauth2_enabled');

		$this->provider = new ChurchTools([
			'url' => $this->config->getValueString($this->appName, 'url'),
			'clientId' => $this->config->getValueString($this->appName, 'oauth2_client_id'),
			'redirectUri' => $this->urlGenerator->linkToRouteAbsolute($this->appName . '.oauth2.login'),
		]);
	}

	#[FrontpageRoute('GET', '/oauth2/redirect')]
	#[PublicPage]
	#[NoCSRFRequired]
	#[UseSession]
	public function redirect(): RedirectResponse {
		$this->checkEnabledMiddleware();
		return new RedirectResponse($this->provider->getAuthorizationUrl());
	}

	#[FrontpageRoute('GET', '/oauth2/login')]
	#[PublicPage]
	#[NoCSRFRequired]
	#[UseSession]
	public function login(string $code): RedirectResponse {
		$this->checkEnabledMiddleware();
		try {
			// attempt to get access tokens
			$tokens = $this->provider->getAccessTokenFromCode($code);

			// get the user that was authenticated
			/** @psalm-suppress ArgumentTypeCoercion */
			$oauthUser = $this->provider->getResourceOwner($tokens);

			// inspired by https://github.com/zorn-v/nextcloud-social-login/blob/master/lib/Service/ProviderService.php
			$user = $this->findOrCreateUser($oauthUser);
			$this->updateUser($user, $oauthUser);
			$this->updateUserGroups($user, $oauthUser);
			$this->loginUser($user);
			// todo: trigger special event?

			return $this->redirectLoggedInUser();
		} catch (IdentityProviderException $e) {
			if ($e->getMessage() === 'invalid_grant') {
				// code is not valid anymore, try again
				header('Location: ' . $this->provider->getAuthorizationUrl());
				exit;
			}

			throw $e;
		}
	}

	private function checkEnabledMiddleware(): void {
		if (!$this->enabled) {
			throw new NotFoundException('Disabled!');
		}
	}

	private function findOrCreateUser(ResourceOwnerInterface $oauthUser): IUser {
		// build username
		$username = $this->config->getValueString($this->appName, 'user_prefix');
		if ($this->config->getValueBool($this->appName, 'oauth2_use_username')) {
			$username .= $oauthUser->toArray()['userName'];
		} else {
			$username .= $oauthUser->getId();
		}

		$user = $this->userManager->get($username);

		// todo allow create?
		// todo: add filters?

		if ($user === null) {
			$password = '341@$a' . substr(base64_encode(random_bytes(64)), 0, 30);
			$user = $this->userManager->createUser($username, $password) ?: throw new Exception('Could not create user #' . $username);

			// todo: default quota?
			// todo: disable_password_confirmation ?

			$this->logger->info('Created from ChurchTools login: #' . $username);
		}

		return $user;
	}

	private function updateUser(IUser $user, ResourceOwnerInterface $oauthUser): void {
		$oauthData = $oauthUser->toArray();
		$user->setDisplayName($oauthData['displayName']);
		$user->setSystemEMailAddress($oauthData['email']);

		if ($oauthData['photoURL'] && $this->userConfig->getValueString($user->getUID(), $this->appName, 'oauth2_avatar') !== $oauthData['photoURL']) {
			$this->logger->info('Update avatar for #' . $user->getUID());
			// this little avatar changing will cause lots of DB queries!
			try {
				$photo = file_get_contents($oauthData['photoURL']);
				$avatar = $this->avatarManager->getAvatar($user->getUID());
				$avatar->set($photo !== false ? $photo : '');
				$this->userConfig->setValueString($user->getUID(), $this->appName, 'oauth2_avatar', $oauthData['photoURL']);
			} catch (\Throwable $e) {
			}
		}
	}

	private function updateUserGroups(IUser $user, ResourceOwnerInterface $oauthUser): void {
		$data = $oauthUser->toArray();

		$syncGroups = $this->config->getValueBool($this->appName, 'oauth2_sync_groups');
		$syncRoleGroups = $this->config->getValueBool($this->appName, 'oauth2_sync_role_groups');
		$createGroups = $this->config->getValueBool($this->appName, 'oauth2_create_groups');
		$groupPrefix = $this->config->getValueString($this->appName, 'group_prefix');

		if (!$syncGroups && !$syncRoleGroups) {
			return;
		}

		// collect groups
		$groupIds = array_merge(
			$syncGroups ? $data['groups'] ?? [] : [],
			$syncRoleGroups ? $data['roles'] ?? [] : [],
		);

		// add prefix
		$groupIds = array_map(fn (string $group) => $groupPrefix . $group, $groupIds);
		$groupIds = array_unique($groupIds);

		// fetch user groups
		$userGroupIds = $this->groupManager->getUserGroupIds($user);

		// join groups
		$join = array_diff($groupIds, $userGroupIds);
		$join = array_map(fn (string $gid) => $this->groupManager->get($gid) ?? ($createGroups ? $this->groupManager->createGroup($gid) : null), $join);
		$join = array_filter($join);
		array_map(fn (IGroup $group) => $group->addUser($user), $join);

		// leave groups
		$leave = array_diff($userGroupIds, $groupIds);
		$leave = array_filter($leave, fn (string $gid) => str_starts_with($gid, $groupPrefix));
		$leave = array_map(fn (string $gid) => $this->groupManager->get($gid), $leave);
		$leave = array_filter($leave);
		array_map(fn (IGroup $group) => $group->removeUser($user), $leave);
	}

	private function loginUser(IUser $user): void {
		// assuming user session is OC\User\Session https://github.com/nextcloud/server/blob/13210bc7bdc2578d7637ff7339c0db0198bbcef9/lib/private/User/Session.php#L67
		/** @psalm-suppress UndefinedInterfaceMethod */
		$this->userSession->getSession()->regenerateId();
		/** @psalm-suppress UndefinedInterfaceMethod */
		$this->userSession->setTokenProvider($this->tokenProvider);
		/** @psalm-suppress UndefinedInterfaceMethod */
		$this->userSession->createSessionToken($this->request, $user->getUID(), $user->getUID());
		/** @psalm-suppress UndefinedInterfaceMethod */
		$this->userSession->createRememberMeToken($user);

		/** @psalm-suppress UndefinedInterfaceMethod */
		$token = $this->tokenProvider->getToken($this->userSession->getSession()->getId());
		$scope = $token->getScopeAsArray();
		$scope[IToken::SCOPE_SKIP_PASSWORD_VALIDATION] = true;
		$token->setScope($scope);
		/** @psalm-suppress UndefinedInterfaceMethod */
		$this->tokenProvider->updateToken($token);

		/** @psalm-suppress UndefinedInterfaceMethod */
		$this->userSession->completeLogin($user, [
			'loginName' => $user->getUID(),
			'password' => '',
			'token' => $token,
		], false);

		$user->updateLastLoginTimestamp();
		$this->session->set('last-password-confirm', time());

		$this->logger->debug('Logged in with ChurchTools: #' . $user->getUID());
	}

	private function redirectLoggedInUser(): RedirectResponse {
		if ($redirectUrl = $this->session->get('login_redirect_url')) {
			if (strpos($redirectUrl, '/') === 0) {
				// URL relative to the Nextcloud webroot, generate an absolute one
				$redirectUrl = $this->urlGenerator->getAbsoluteURL($redirectUrl);
			} // else, this is an absolute URL, leave it as-is

			return new RedirectResponse($redirectUrl);
		}

		return new RedirectResponse($this->urlGenerator->getAbsoluteURL('/'));
	}
}
