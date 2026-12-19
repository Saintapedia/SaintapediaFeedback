<?php

namespace MediaWiki\Extension\SaintapediaFeedback;

use Config;
use ExtensionRegistry;
use MediaWiki\Extension\ConfirmEdit\hCaptcha\HCaptcha;
use MediaWiki\Extension\ConfirmEdit\Hooks as ConfirmEditHooks;
use MediaWiki\MediaWikiServices;
use OutputPage;
use ReflectionMethod;
use User;
use WebRequest;

/**
 * Multi-wiki captcha policy for open (mostly anonymous) feedback submit.
 *
 * Public mode: captcha required by default (almost all submitters have no account).
 * Enterprise mode: captcha off by default (more logged-in staff).
 * Set via $wgSaintapediaFeedbackRequireCaptcha — LocalSettings.php only.
 * A MediaWiki:-namespace override existed here before the 2026-09-10 review
 * (F-08): removed because it let anyone holding editinterface disable this
 * anti-abuse control with a wiki edit and no deploy or code review.
 *
 * Uses ConfirmEdit + hCaptcha when available; fails closed when captcha is required
 * but ConfirmEdit/hCaptcha is not configured.
 */
class CaptchaGate {

	/** @var string Result of last decision for diagnostics in API errors */
	private static string $lastFailReason = '';

	public static function getLastFailReason(): string {
		return self::$lastFailReason;
	}

	/**
	 * Effective "require captcha for this request" policy (before skip-rights).
	 * null config value = auto from mode.
	 */
	public static function isCaptchaEnabled( Config $config ): bool {
		$flag = $config->get( 'SaintapediaFeedbackRequireCaptcha' );
		return $flag === null
			? $config->get( 'SaintapediaFeedbackMode' ) !== 'enterprise'
			: (bool)$flag;
	}

	/**
	 * ConfirmEdit's Hooks::getInstance() is deprecated since MW 1.47 in favour of
	 * the ConfirmEditCaptchaFactory service.
	 */
	private static function getCaptcha() {
		$services = MediaWikiServices::getInstance();
		if ( $services->has( 'ConfirmEditCaptchaFactory' ) ) {
			return $services->get( 'ConfirmEditCaptchaFactory' )->getGlobalInstance();
		}
		return ConfirmEditHooks::getInstance();
	}

	/**
	 * Whether this user must solve captcha for this submit.
	 */
	public static function mustSolveCaptcha( Config $config, User $user ): bool {
		if ( !self::isCaptchaEnabled( $config ) ) {
			return false;
		}
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'ConfirmEdit' ) ) {
			// Still "must" — API will fail closed.
			return true;
		}
		return !self::canSkipCaptcha( self::getCaptcha(), $user, $config );
	}

	/**
	 * ConfirmEdit's canSkipCaptcha() takes ( $user, Config $config ) on MW 1.43
	 * and ( User $user ) on 1.47. Pass the config only where it is declared.
	 */
	private static function canSkipCaptcha( $captcha, User $user, Config $config ): bool {
		$method = new ReflectionMethod( $captcha, 'canSkipCaptcha' );
		if ( $method->getNumberOfParameters() >= 2 ) {
			return (bool)$captcha->canSkipCaptcha( $user, $config );
		}
		return (bool)$captcha->canSkipCaptcha( $user );
	}

	/**
	 * Verify captcha for a submit request. Returns true if allowed to proceed.
	 */
	public static function pass( Config $config, WebRequest $request, User $user ): bool {
		self::$lastFailReason = '';

		if ( !self::mustSolveCaptcha( $config, $user ) ) {
			return true;
		}

		if ( !ExtensionRegistry::getInstance()->isLoaded( 'ConfirmEdit' ) ) {
			self::$lastFailReason = 'unavailable';
			return false;
		}

		// Prefer hCaptcha site key presence so misconfigured wikis fail closed clearly.
		if ( self::getHCaptchaSiteKey() === '' ) {
			self::$lastFailReason = 'unavailable';
			return false;
		}

		$captcha = self::getCaptcha();
		$captcha->setAction( 'saintapediafeedback' );
		$captcha->setTrigger( 'saintapediafeedback-submit' );

		if ( !$captcha->passCaptchaLimitedFromRequest( $request, $user ) ) {
			self::$lastFailReason = 'failed';
			return false;
		}

		return true;
	}

	public static function getHCaptchaSiteKey(): string {
		$services = MediaWikiServices::getInstance();

		try {
			$key = $services->getConfigFactory()
				->makeConfig( 'hcaptcha' )
				->get( 'HCaptchaSiteKey' );
			if ( is_string( $key ) && $key !== '' ) {
				return $key;
			}
		} catch ( \Throwable $e ) {
			// hCaptcha submodule may not be loaded
		}

		try {
			$key = $services->getMainConfig()->get( 'HCaptchaSiteKey' );
			if ( is_string( $key ) && $key !== '' ) {
				return $key;
			}
		} catch ( \Throwable $e ) {
			// not set
		}

		return '';
	}

	/**
	 * Expose captcha UI config and CSP when the widget may need hCaptcha.
	 */
	public static function prepareOutput( OutputPage $out, Config $config ): array {
		$user = $out->getUser();
		$require = self::mustSolveCaptcha( $config, $user );
		$siteKey = $require ? self::getHCaptchaSiteKey() : '';

		if ( $require && $siteKey !== '' && class_exists( HCaptcha::class ) ) {
			HCaptcha::addCSPSources( $out->getCSP() );
		}

		return [
			'requireCaptcha' => $require && $siteKey !== '',
			// If policy requires captcha but key missing, widget should show config error.
			'captchaMisconfigured' => $require && $siteKey === '',
			'hCaptchaSiteKey' => $siteKey,
		];
	}
}
