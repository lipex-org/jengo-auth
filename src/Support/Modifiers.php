<?php

declare(strict_types=1);

namespace Jengo\Auth\Support;

use Jengo\Auth\Modifiers\InertiaModifier;
use Jengo\Auth\Modifiers\JsonModifier;
use Jengo\Auth\Modifiers\StandardViewModifier;
use Jengo\Auth\Modifiers\UniversalModifier;

/**
 * Reads response modifier settings from the Auth config and merges them with package defaults.
 */
class Modifiers
{
    /**
     * Package defaults.
     */
    public const DEFAULTS = [
        'default' => 'universal',
        'universal' => [
            'class' => UniversalModifier::class,
            'renderer' => 'standard',
        ],
        'inertia'  => InertiaModifier::class,
        'json'     => JsonModifier::class,
        'standard' => StandardViewModifier::class,
    ];

    /**
     * Deprecated Auth config properties mapped to their replacement key.
     *
     * @var array<string, string>
     */
    public const LEGACY_PROPERTIES = [
        'default'  => 'responseModifier',
        'renderer' => 'viewRenderer',
        'inertia'  => 'inertiaModifier',
        'json'     => 'jsonModifier',
        'standard' => 'standardModifier',
    ];

    /**
     * @var array<string, mixed>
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
     * @param array<string, mixed>|null $defaults
     * @param array<string, mixed>|null $legacy
     */
    public function __construct(?array $configured = null, ?array $defaults = null, ?array $legacy = null)
    {
        $config = config('Auth');

        $this->defaults   = $defaults ?? self::DEFAULTS;
        $this->configured = $configured ?? (array) ($config->modifiers ?? []);
        $this->legacy     = $legacy ?? self::legacyFromConfig($config);
    }

    /**
     * Build a modifier reader from the active Auth config.
     */
    public static function fromConfig(): self
    {
        return new self();
    }

    /**
     * Get a modifier setting.
     */
    public function get(string $key): mixed
    {
        if ($key === 'renderer') {
            return $this->renderer();
        }

        if ($key === 'universal') {
            return $this->universal();
        }

        $default    = $this->defaults[$key] ?? null;
        $configured = $this->configured[$key] ?? null;
        $legacy     = $this->legacy[$key] ?? null;

        if ($configured !== null && $configured !== $default) {
            return $configured;
        }

        if ($legacy !== null && $legacy !== $default) {
            return $legacy;
        }

        return $configured ?? $default;
    }

    /**
     * Get the main response modifier class.
     */
    public function default(): string
    {
        $value = $this->get('default');

        if (is_array($value)) {
            $value = $value['class'] ?? null;
        }

        if (! is_string($value) || $value === '') {
            return (string) self::DEFAULTS['universal']['class'];
        }

        $isKey = array_key_exists($value, $this->defaults) || array_key_exists($value, $this->configured);

        if ($value !== 'default' && $value !== 'renderer' && $isKey) {
            $resolved = $this->get($value);

            if (is_array($resolved)) {
                $resolved = $resolved['class'] ?? null;
            }

            if (is_string($resolved) && $resolved !== '') {
                return $resolved;
            }
        }

        return $value;
    }

    /**
     * Get the universal modifier configuration.
     *
     * @return array{class: string, renderer: string}
     */
    public function universal(): array
    {
        $default = self::DEFAULTS['universal'];
        $configured = $this->configured['universal'] ?? [];

        if (! is_array($configured)) {
            $configured = [];
        }

        $class = isset($configured['class']) && is_string($configured['class']) && $configured['class'] !== ''
            ? $configured['class']
            : $default['class'];

        $renderer = $default['renderer'];

        $legacy = $this->legacy['renderer'] ?? null;
        if (is_string($legacy) && $legacy !== '' && $legacy !== $default['renderer']) {
            $renderer = $legacy;
        }

        $flatConfigured = $this->configured['renderer'] ?? null;
        if (is_string($flatConfigured) && $flatConfigured !== '' && $flatConfigured !== $default['renderer']) {
            $renderer = $flatConfigured;
        }

        $nestedConfigured = $configured['renderer'] ?? null;
        if (is_string($nestedConfigured) && $nestedConfigured !== '' && $nestedConfigured !== $default['renderer']) {
            $renderer = $nestedConfigured;
        }

        return [
            'class'    => $class,
            'renderer' => $renderer,
        ];
    }

    /**
     * Get the full-page view renderer used by the universal modifier.
     */
    public function renderer(): string
    {
        return $this->universal()['renderer'];
    }

    /**
     * Get all modifier settings with defaults applied.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return [
            'default'   => $this->get('default'),
            'universal' => $this->universal(),
            'inertia'   => $this->get('inertia'),
            'json'      => $this->get('json'),
            'standard'  => $this->get('standard'),
        ];
    }

    /**
     * Read the deprecated modifier properties from the Auth config.
     *
     * @return array<string, mixed>
     */
    protected static function legacyFromConfig(object $config): array
    {
        $legacyDefaults = [
            'default'  => self::DEFAULTS['universal']['class'],
            'renderer' => self::DEFAULTS['universal']['renderer'],
            'inertia'  => self::DEFAULTS['inertia'],
            'json'     => self::DEFAULTS['json'],
            'standard' => self::DEFAULTS['standard'],
        ];

        $legacy = [];

        foreach (self::LEGACY_PROPERTIES as $key => $property) {
            $value = $config->{$property} ?? null;

            if ($value !== null && $value !== $legacyDefaults[$key]) {
                $legacy[$key] = $value;
            }
        }

        return $legacy;
    }
}
