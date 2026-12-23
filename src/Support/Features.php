<?php

declare(strict_types=1);

namespace Jengo\Auth\Support;

use Jengo\Auth\Social\Providers\GitHubProvider;
use Jengo\Auth\Social\Providers\GoogleProvider;
use Jengo\Auth\TwoFactor\Drivers\EmailOtpDriver;
use Jengo\Auth\TwoFactor\Drivers\PasskeyDriver;
use Jengo\Auth\TwoFactor\Drivers\PasswordDriver;
use Jengo\Auth\TwoFactor\Drivers\RecoveryCodeDriver;
use Jengo\Auth\TwoFactor\Drivers\TotpDriver;

/**
 * Reads opt-out feature flags from the Auth config and merges them with package defaults.
 */
class Features
{
    /**
     * Package defaults. Every feature is an array whose first key is `enabled`.
     */
    public const DEFAULTS = [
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
            'lifetime' => 7200,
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
     * Legacy Auth config flags mapped to their replacement feature.
     *
     * @var array<string, string>
     */
    public const LEGACY_FLAGS = [
        'login'          => 'allowLogin',
        'registration'   => 'allowRegistration',
        'password_reset' => 'allowPasswordReset',
        'magic_link'     => 'allowMagicLink',
        'remembering'    => 'allowRemembering',
        'social'         => 'allowSocial',
    ];

    /**
     * @var array<string, array<string, mixed>>
     */
    protected array $defaults;

    /**
     * @var array<string, mixed>
     */
    protected array $configured;

    /**
     * @var array<string, mixed>
     */
    protected array $legacy;

    /**
     * @param array<string, mixed>|null $configured
     * @param array<string, array<string, mixed>>|null $defaults
     * @param array<string, mixed>|null $legacy
     */
    public function __construct(?array $configured = null, ?array $defaults = null, ?array $legacy = null)
    {
        $config = config('Auth');

        $this->defaults   = $defaults ?? self::DEFAULTS;
        $this->configured = $configured ?? (array) ($config->features ?? []);
        $this->legacy     = $legacy ?? self::legacyFromConfig($config);
    }

    /**
     * Build a feature reader from the active Auth config.
     */
    public static function fromConfig(): self
    {
        return new self();
    }

    /**
     * Check if a feature is enabled. Unknown features are treated as disabled.
     */
    public function enabled(string $feature): bool
    {
        return (bool) ($this->get($feature)['enabled'] ?? false);
    }

    /**
     * Get the merged feature definition.
     *
     * @return array<string, mixed>
     */
    public function get(string $feature): array
    {
        $default  = $this->defaults[$feature] ?? ['enabled' => false];
        $override = $this->configured[$feature] ?? null;

        if (is_bool($override)) {
            $override = ['enabled' => $override];
        }

        if (! is_array($override)) {
            $override = [];
        }

        $legacy = $this->legacy[$feature] ?? null;
        $merged = $default;

        // Full legacy config arrays (social, sudo, two_factor) act as a base.
        if (is_array($legacy)) {
            $merged = array_merge($merged, $legacy);
        }

        // A configured feature overrides the defaults. When it still equals the
        // package default, deprecated legacy properties can override it.
        if ($override !== [] && ! (is_array($legacy) && $override == $default)) {
            $merged = array_merge($merged, $override);
        }

        $merged['enabled'] = (bool) ($merged['enabled'] ?? false);

        // Legacy boolean toggles still disable their feature when false.
        if (is_bool($legacy) && ! $legacy) {
            $merged['enabled'] = false;
        }

        return $merged;
    }

    /**
     * Get all feature definitions with defaults applied.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $all = [];

        foreach (array_keys($this->defaults + $this->configured) as $feature) {
            $all[$feature] = $this->get($feature);
        }

        return $all;
    }

    /**
     * Read the deprecated feature configuration from the Auth config.
     *
     * @return array<string, mixed>
     */
    protected static function legacyFromConfig(object $config): array
    {
        $legacy = [];

        foreach (self::LEGACY_FLAGS as $feature => $property) {
            $legacy[$feature] = (bool) ($config->{$property} ?? true);
        }

        $social = (array) ($config->social ?? []);

        if ($social !== []) {
            $social['enabled'] = $legacy['social'] && (bool) ($social['enabled'] ?? true);
            $legacy['social'] = $social;
        }

        $sudo = (array) ($config->sudo ?? []);
        if ($sudo !== []) {
            $legacy['sudo'] = $sudo;
        }

        $twoFactor = (array) ($config->twoFactor ?? []);
        if ($twoFactor !== []) {
            $legacy['two_factor'] = $twoFactor;
        }

        $legacyTokens = [
            'enabled' => (bool) ($config->allowTokens ?? true),
        ];

        $legacyPrefix = (string) ($config->tokenPrefix ?? 'jengo_pat_');
        if ($legacyPrefix !== '' && $legacyPrefix !== 'jengo_pat_') {
            $legacyTokens['prefix'] = $legacyPrefix;
        }

        $legacy['tokens'] = $legacyTokens;

        return $legacy;
    }
}
