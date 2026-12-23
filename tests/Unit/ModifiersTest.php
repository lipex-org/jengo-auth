<?php

declare(strict_types=1);

namespace Tests\Unit;

use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\URI;
use CodeIgniter\HTTP\UserAgent;
use Config\App;
use Jengo\Auth\Modifiers\InertiaModifier;
use Jengo\Auth\Modifiers\JsonModifier;
use Jengo\Auth\Modifiers\StandardViewModifier;
use Jengo\Auth\Modifiers\UniversalModifier;
use Jengo\Auth\Support\Modifiers;
use Jengo\Auth\Support\ResponseHandler;
use Tests\TestCase;

class ModifiersTest extends TestCase
{
    protected function createRequest(array $headers = []): IncomingRequest
    {
        $request = new IncomingRequest(new App(), new URI('http://example.com/login'), 'php://input', new UserAgent());

        foreach ($headers as $name => $value) {
            $request->setHeader($name, $value);
        }

        return $request;
    }

    public function testDefaultsAreExposedThroughAuthManager(): void
    {
        $modifiers = auth()->modifiers();

        $this->assertSame(UniversalModifier::class, $modifiers->default());
        $this->assertSame('universal', $modifiers->get('default'));
        $this->assertSame('standard', $modifiers->renderer());
        $this->assertSame([
            'class'    => UniversalModifier::class,
            'renderer' => 'standard',
        ], $modifiers->get('universal'));
        $this->assertSame(InertiaModifier::class, $modifiers->get('inertia'));
        $this->assertSame(JsonModifier::class, $modifiers->get('json'));
        $this->assertSame(StandardViewModifier::class, $modifiers->get('standard'));
    }

    public function testConfiguredModifiersOverrideDefaults(): void
    {
        $modifiers = new Modifiers([
            'default'   => 'json',
            'universal' => [
                'class'    => UniversalModifier::class,
                'renderer' => 'inertia',
            ],
            'inertia'  => InertiaModifier::class,
            'json'     => JsonModifier::class,
            'standard' => StandardViewModifier::class,
        ]);

        $this->assertSame(JsonModifier::class, $modifiers->default());
        $this->assertSame('inertia', $modifiers->renderer());
        $this->assertSame('inertia', $modifiers->get('universal')['renderer']);
    }

    public function testDefaultKeyResolvesToUniversalClass(): void
    {
        $modifiers = new Modifiers([
            'default'   => 'universal',
            'universal' => [
                'class'    => 'App\\Modifiers\\CustomUniversal',
                'renderer' => 'standard',
            ],
        ]);

        $this->assertSame('App\\Modifiers\\CustomUniversal', $modifiers->default());
    }

    public function testDefaultKeyResolvesToCustomConfiguredKey(): void
    {
        $modifiers = new Modifiers([
            'default' => 'mobile',
            'mobile'  => 'App\\Modifiers\\MobileModifier',
        ]);

        $this->assertSame('App\\Modifiers\\MobileModifier', $modifiers->default());
    }

    public function testDeprecatedPropertiesStillWorkAsFallback(): void
    {
        $config = config('Auth');
        $originalResponse = $config->responseModifier;
        $originalRenderer = $config->viewRenderer;
        $originalJson = $config->jsonModifier;

        $config->responseModifier = JsonModifier::class;
        $config->viewRenderer = 'inertia';
        $config->jsonModifier = 'App\\Modifiers\\CustomJson';

        try {
            $modifiers = Modifiers::fromConfig();

            $this->assertSame(JsonModifier::class, $modifiers->default());
            $this->assertSame('inertia', $modifiers->renderer());
            $this->assertSame('App\\Modifiers\\CustomJson', $modifiers->get('json'));
        } finally {
            $config->responseModifier = $originalResponse;
            $config->viewRenderer = $originalRenderer;
            $config->jsonModifier = $originalJson;
        }
    }

    public function testConfiguredModifierWinsOverDeprecatedProperty(): void
    {
        $config = config('Auth');
        $originalResponse = $config->responseModifier;
        $originalModifiers = $config->modifiers;

        $config->responseModifier = InertiaModifier::class;
        $config->modifiers['default'] = 'json';

        try {
            $this->assertSame(JsonModifier::class, Modifiers::fromConfig()->default());
        } finally {
            $config->responseModifier = $originalResponse;
            $config->modifiers = $originalModifiers;
        }
    }

    public function testResponseHandlerUsesConfiguredDefaultModifier(): void
    {
        $config = config('Auth');
        $originalModifiers = $config->modifiers;

        $config->modifiers['default'] = 'json';

        try {
            $handler = new ResponseHandler();

            $this->assertInstanceOf(JsonModifier::class, $handler->getModifier());
        } finally {
            $config->modifiers = $originalModifiers;
        }
    }

    public function testUniversalModifierUsesConfiguredRenderer(): void
    {
        $config = config('Auth');
        $originalModifiers = $config->modifiers;

        $config->modifiers['universal']['renderer'] = 'inertia';

        try {
            $modifier = new UniversalModifier();
            $request = $this->createRequest(['Accept' => 'text/html,application/xhtml+xml']);

            $this->assertInstanceOf(InertiaModifier::class, $modifier->resolveModifier($request));
        } finally {
            $config->modifiers = $originalModifiers;
        }
    }
}
