<?php

declare(strict_types=1);

namespace Jengo\Auth\Config;

use CodeIgniter\Config\BaseConfig;
use Jengo\Auth\Modifiers\InertiaModifier;
use Jengo\Auth\Modifiers\JsonModifier;
use Jengo\Auth\Modifiers\StandardViewModifier;
use Jengo\Auth\Modifiers\UniversalModifier;
use Jengo\Auth\Notifications\DefaultEmailNotifier;
use Jengo\Auth\Authentication\Authenticators\{
    UniversalGuard,
    SessionGuard,
    TokenGuard,
};
use Jengo\Auth\Social\Providers\GitHubProvider;
use Jengo\Auth\Social\Providers\GoogleProvider;
use Jengo\Auth\TwoFactor\Drivers\EmailOtpDriver;
use Jengo\Auth\TwoFactor\Drivers\PasskeyDriver;
use Jengo\Auth\TwoFactor\Drivers\PasswordDriver;
use Jengo\Auth\TwoFactor\Drivers\RecoveryCodeDriver;
use Jengo\Auth\TwoFactor\Drivers\TotpDriver;

class Auth extends BaseConfig
{
    /**
     * Default authentication guard ('universal', 'session', 'token', or custom guard name).
     */
    /**
     * @deprecated Use $guards['default'] instead.
     */
    public string $defaultGuard = "universal";

    /**
     * Available guard drivers mapping.
     * The `default` key names the default guard. Other keys map a guard name to its class.
     * Developers can register their own custom Guard classes here or dynamically via auth()->extend().
     */
    public array $guards = [
        'default'   => 'universal',
        'universal' => UniversalGuard::class,
        'session'   => SessionGuard::class,
        'token'     => TokenGuard::class,
    ];

    /**
     * Branding settings for emails, default HTML views, and frontend/Inertia props.
     */
    public array $branding = [
        'name'        => 'Jengo',
        'logo'        => null,
        'companyName' => null,
    ];

    /**
     * @deprecated Use $features['tokens']['prefix'] instead.
     */
    public string $tokenPrefix = 'jengo_pat_';

    /**
     * Opt-out feature switches.
     * Each feature is an array whose first key is `enabled` (true/false).
     */
    public array $features = [
        'case_insensitive_emails' => [
            'enabled' => true,
        ],
        'login' => [
            'enabled' => true,
        ],
        'registration' => [
            'enabled' => true,
        ],
        'password_reset' => [
            'enabled' => true,
        ],
        'magic_link' => [
            'enabled' => true,
        ],
        'remembering' => [
            'enabled' => true,
        ],
        'tokens' => [
            'enabled' => true,
            'prefix'  => 'jengo_pat_',
        ],
        'social' => [
            'enabled'                  => true,
            'auto_link_verified_email' => true,
            'providers' => [
                'google' => [
                    'enabled'       => false,
                    'driver'        => GoogleProvider::class,
                    'client_id'     => '',
                    'client_secret' => '',
                    'scopes'        => ['openid', 'profile', 'email'],
                ],
                'github' => [
                    'enabled'       => false,
                    'driver'        => GitHubProvider::class,
                    'client_id'     => '',
                    'client_secret' => '',
                    'scopes'        => ['user:email', 'read:user'],
                ],
            ],
        ],
        'sudo' => [
            'enabled'  => true,
            'lifetime' => 7200, // 2 hours
            'factors'  => ['passkey', 'totp', 'password', 'email_otp', 'recovery_code'],
        ],
        'two_factor' => [
            'enabled' => true,
            'drivers' => [
                'passkey'       => PasskeyDriver::class,
                'totp'          => TotpDriver::class,
                'email_otp'     => EmailOtpDriver::class,
                'recovery_code' => RecoveryCodeDriver::class,
                'password'      => PasswordDriver::class,
            ],
            'default' => 'passkey',
        ],
    ];

    /**
     * @deprecated Use $features['login']['enabled'] instead.
     */
    public bool $allowLogin = true;

    /**
     * @deprecated Use $features['registration']['enabled'] instead.
     */
    public bool $allowRegistration = true;

    /**
     * @deprecated Use $features['magic_link']['enabled'] instead.
     */
    public bool $allowMagicLink = true;

    /**
     * @deprecated Use $features['password_reset']['enabled'] instead.
     */
    public bool $allowPasswordReset = true;

    /**
     * @deprecated Use $features['remembering']['enabled'] instead.
     */
    public bool $allowRemembering = true;

    /**
     * @deprecated Use $features['tokens']['enabled'] instead.
     */
    public bool $allowTokens = true;

    /**
     * @deprecated Use $features['social']['enabled'] instead.
     */
    public bool $allowSocial = true;

    /**
     * Response modifiers configuration.
     * - default: key of the main modifier that formats controller responses ('universal' by default)
     * - universal: class and options for the universal modifier
     * - inertia, json, standard: modifiers used by the universal modifier for each request type
     */
    public array $modifiers = [
        'default' => 'universal',
        'universal' => [
            'class'    => UniversalModifier::class,
            'renderer' => 'standard',
        ],
        'inertia'  => InertiaModifier::class,
        'json'     => JsonModifier::class,
        'standard' => StandardViewModifier::class,
    ];

    /**
     * @deprecated Use $modifiers['default'] instead.
     */
    public string $responseModifier = UniversalModifier::class;

    /**
     * @deprecated Use $modifiers['universal']['renderer'] instead.
     */
    public string $viewRenderer = 'standard';

    /**
     * @deprecated Use $modifiers['inertia'] instead.
     */
    public string $inertiaModifier = InertiaModifier::class;

    /**
     * @deprecated Use $modifiers['json'] instead.
     */
    public string $jsonModifier = JsonModifier::class;

    /**
     * @deprecated Use $modifiers['standard'] instead.
     */
    public string $standardModifier = StandardViewModifier::class;

    /**
     * The notification sender class for sending emails, SMS, or queued notifications.
     * Developers can replace this with their own queued dispatcher (e.g. RabbitMQ, Redis, Queue).
     */
    public string $notifier = DefaultEmailNotifier::class;

    /**
     * Post-Auth Actions Pipeline (e.g. Email 2FA, SMS MFA, Terms Agreement).
     * Supports a single action class or an array of sequential action classes per endpoint.
     * Set to null or empty array by default (MFA not enabled by default).
     *
     * Example:
     *   'login'    => [\Jengo\Auth\Actions\Email2FA::class, \App\Actions\TermsOfService::class],
     *   'register' => \Jengo\Auth\Actions\Email2FA::class,
     */
    public array $actions = [
        "login" => null,
        "register" => null,
    ];

    /**
     * Multi-Factor / Two-Factor Authentication configuration.
     *
     * @deprecated Use $features['two_factor'] instead.
     */
    public array $twoFactor = [
        "enabled" => true,
        "drivers" => [
            "passkey"       => PasskeyDriver::class,
            "totp"          => TotpDriver::class,
            "email_otp"     => EmailOtpDriver::class,
            "recovery_code" => RecoveryCodeDriver::class,
            "password"      => PasswordDriver::class,
        ],
        "default" => "passkey",
    ];

    /**
     * Sudo Mode (Step-up privileged action re-verification) configuration.
     *
     * @deprecated Use $features['sudo'] instead.
     */
    public array $sudo = [
        "enabled"  => true,
        "lifetime" => 7200, // 2 hours
        "factors"  => ["passkey", "totp", "password", "email_otp", "recovery_code"],
    ];

    /**
     * Social / OAuth2 Providers configuration.
     * Values can be set directly or populated dynamically via CI4 environment variables.
     *
     * @deprecated Use $features['social'] instead.
     */
    public array $social = [
        'enabled'                  => true,
        'auto_link_verified_email' => true,
        'providers' => [
            'google' => [
                'enabled'       => false,
                'driver'        => GoogleProvider::class,
                'client_id'     => '',
                'client_secret' => '',
                'scopes'        => ['openid', 'profile', 'email'],
            ],
            'github' => [
                'enabled'       => false,
                'driver'        => GitHubProvider::class,
                'client_id'     => '',
                'client_secret' => '',
                'scopes'        => ['user:email', 'read:user'],
            ],
        ],
    ];

    /**
     * View or Component templates for auth screens.
     * This is the single source of truth for both traditional HTML views (StandardViewModifier)
     * and SPA component identifiers (InertiaModifier).
     *
     * Default CI4 standard views: 'Jengo\Auth\Views\login', etc.
     * Default Inertia components (when a kit is installed): 'auth/login', 'auth/register', etc.
     */
    public array $views = [
        "login"               => "Jengo\Auth\Views\login",
        "register"            => 'Jengo\Auth\Views\register',
        "forgotPassword"      => 'Jengo\Auth\Views\forgot_password',
        "resetPassword"       => 'Jengo\Auth\Views\reset_password',
        "magicLink"           => "Jengo\Auth\Views\magic_link",
        "action_mfa"          => "Jengo\Auth\Views\mfa_challenge",
        "sudo"                => "Jengo\Auth\Views\sudo_challenge",
        'two_factor_settings' => 'Jengo\\Auth\\Views\\two_factor_settings',
        'tokens'              => 'Jengo\\Auth\\Views\\tokens_index',
        'set_password'        => 'Jengo\\Auth\\Views\\set_password',
        'identities'          => 'Jengo\\Auth\\Views\\identities',
    ];

    /**
     * View templates for emails and notifications.
     */
    public array $emailViews = [
        "magicLink" => "Jengo\Auth\Views\Email\magic_link",
        "passwordReset" => "Jengo\Auth\Views\Email\password_reset",
        "mfaCode" => "Jengo\Auth\Views\Email\mfa_code",
        "activation" => "Jengo\Auth\Views\Email\activation",
    ];

    /**
     * Session configuration.
     */
    public array $session = [
        "sessionKey" => "auth_user_id",
        "pendingUserKey" => "auth_pending_user_id",
        "pendingAction" => "auth_pending_action",
        "rememberCookie" => "remember_token",
        "rememberTTL" => 2592000, // 30 days
    ];

    /**
     * Throttling settings.
     */
    public array $throttling = [
        "maxAttempts" => 5,
        "decayMinutes" => 1,
    ];

    /**
     * Redirect destinations.
     * Use URL paths (e.g. '/', '/dashboard') for landing pages or route names (e.g. 'login') for authentication targets.
     */
    public array $redirects = [
        "login"          => "/",
        "register"       => "/",
        "logout"         => "login",
        "password_reset" => "login",
        "magic_link"     => "/",
        "sudo"           => "/",
        "action"         => "/",
        "denied"         => "login",
    ];
}
