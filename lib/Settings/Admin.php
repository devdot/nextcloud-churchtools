<?php

namespace OCA\ChurchToolsIntegration\Settings;

use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use OCP\Settings\IDelegatedSettings;

/**
 * @psalm-api
 */
class Admin implements IDelegatedSettings {

	public function __construct(
		private string $appName,
		private IAppConfig $config,
		private IInitialState $state,
		private IURLGenerator $urlGenerator,
	) {
	}

	#[\Override]
	public function getForm(): TemplateResponse {
		$this->provideInitialStateFromConfigString('url', 'https://deine-gemeinde.church.tools');
		$this->provideInitialStateFromConfigString('user_prefix');
		$this->provideInitialStateFromConfigString('group_prefix');

		$this->provideInitialStateFromConfigBool('oauth2_enabled');
		$this->provideInitialStateFromConfigBool('oauth2_hide_default');
		$this->provideInitialStateFromConfigBool('oauth2_use_username');
		$this->provideInitialStateFromConfigBool('oauth2_sync_groups');
		$this->provideInitialStateFromConfigBool('oauth2_sync_role_groups');
		$this->provideInitialStateFromConfigBool('oauth2_create_groups');
		// $this->provideInitialStateFromConfigString('oauth2_client_id'); // dont send the secret
		$this->provideInitialStateFromConfigString('oauth2_login_label', 'Login with ChurchTools');
		$this->state->provideInitialState('oauth2_redirect_uri', $this->urlGenerator->linkToRouteAbsolute($this->appName . '.oauth2.login'));

		$this->provideInitialStateFromConfigBool('api_enabled');
		// $this->provideInitialStateFromConfigString('api_token');

		$this->provideInitialStateFromConfigBool('groupfolders_enabled');
		$this->provideInitialStateFromConfigString('groupfolders_tag', 'Nextcloud');
		$this->provideInitialStateFromConfigString('groupfolders_leader_group_suffix', ' (L)');

		return new TemplateResponse('churchtools_integration', 'settings-admin');
	}

	private function provideInitialStateFromConfigString(string $state, string $default = '', bool $lazy = false): void {
		$this->state->provideInitialState($state, $this->config->getValueString($this->appName, $state, $default, $lazy));
	}

	private function provideInitialStateFromConfigBool(string $state, bool $default = false, bool $lazy = false): void {
		$this->state->provideInitialState($state, $this->config->getValueBool($this->appName, $state, $default, $lazy));
	}

	#[\Override]
	public function getName(): string {
		return $this->appName . '_admin';
	}

	#[\Override]
	public function getAuthorizedAppConfig(): array {
		return [];
	}

	#[\Override]
	public function getSection() {
		return 'churchtools_integration'; // Name of the previously created section.
	}

	#[\Override]
	public function getPriority() {
		return 1;
	}
}
