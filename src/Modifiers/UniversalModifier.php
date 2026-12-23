<?php

declare(strict_types=1);

namespace Jengo\Auth\Modifiers;

use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Jengo\Auth\Contracts\ResponseModifierInterface;
use Jengo\Auth\DTOs\AuthResponseData;
use Jengo\Auth\Support\Modifiers;

class UniversalModifier implements ResponseModifierInterface
{
    /**
     * @param ResponseModifierInterface|class-string<ResponseModifierInterface>|null $inertiaModifier
     * @param ResponseModifierInterface|class-string<ResponseModifierInterface>|null $jsonModifier
     * @param ResponseModifierInterface|class-string<ResponseModifierInterface>|null $standardModifier
     * @param string|null $viewRenderer 'standard', 'inertia', or class-string
     */
    public function __construct(
        protected ResponseModifierInterface|string|null $inertiaModifier = null,
        protected ResponseModifierInterface|string|null $jsonModifier = null,
        protected ResponseModifierInterface|string|null $standardModifier = null,
        protected ?string $viewRenderer = null,
    ) {
    }

    public function modify(string $action, AuthResponseData $data, RequestInterface $request): ResponseInterface
    {
        $modifier = $this->resolveModifier($request);

        return $modifier->modify($action, $data, $request);
    }

    public function modifyValidationFailed(array $errors, RequestInterface $request, array $options = []): ResponseInterface
    {
        $modifier = $this->resolveModifier($request);

        return $modifier->modifyValidationFailed($errors, $request, $options);
    }

    /**
     * Resolve the target modifier based on incoming request headers / state and configured view renderer.
     */
    public function resolveModifier(RequestInterface $request): ResponseModifierInterface
    {
        // 1. Inertia client-side SPA transition (X-Inertia header present)
        if ($this->isInertiaRequest($request)) {
            return $this->getInertiaModifier();
        }
        
        // 2. JSON / API / AJAX request detection (always wins when request explicitly requests JSON or is AJAX)
        if ($this->isJsonRequest($request)) {
            return $this->getJsonModifier();
        }

        // 3. Full-page browser requests (Accept: text/html or standard navigation)
        // Lean on the configured viewRenderer ('inertia' or 'standard')
        $renderer = $this->getViewRenderer();
        if ($renderer === 'inertia' || $renderer === InertiaModifier::class) {
            return $this->getInertiaModifier();
        }

        return $this->getStandardModifier();
    }

    protected function isInertiaRequest(RequestInterface $request): bool
    {
        if (!$request->hasHeader('X-Inertia')) {
            return false;
        }

        $line = trim((string) $request->getHeaderLine('X-Inertia'));

        return $line !== '' && strtolower($line) !== 'false';
    }

    protected function isJsonRequest(RequestInterface $request): bool
    {
        if (method_exists($request, 'isAJAX') && $request->isAJAX()) {
            return true;
        }

        $accept = (string) $request->getHeaderLine('Accept');
        $contentType = (string) $request->getHeaderLine('Content-Type');

        return str_contains($accept, 'application/json') || str_contains($contentType, 'application/json');
    }

    public function getViewRenderer(): string
    {
        $renderer = $this->viewRenderer ?? Modifiers::fromConfig()->renderer();

        return is_string($renderer) && $renderer !== '' ? $renderer : 'standard';
    }

    public function setViewRenderer(?string $viewRenderer): self
    {
        $this->viewRenderer = $viewRenderer;

        return $this;
    }

    public function getInertiaModifier(): ResponseModifierInterface
    {
        if ($this->inertiaModifier instanceof ResponseModifierInterface) {
            return $this->inertiaModifier;
        }

        $configuredClass = $this->inertiaModifier
            ?? Modifiers::fromConfig()->get('inertia')
            ?? InertiaModifier::class;

        return $this->inertiaModifier = new $configuredClass();
    }

    public function getJsonModifier(): ResponseModifierInterface
    {
        if ($this->jsonModifier instanceof ResponseModifierInterface) {
            return $this->jsonModifier;
        }

        $configuredClass = $this->jsonModifier
            ?? Modifiers::fromConfig()->get('json')
            ?? JsonModifier::class;

        return $this->jsonModifier = new $configuredClass();
    }

    public function getStandardModifier(): ResponseModifierInterface
    {
        if ($this->standardModifier instanceof ResponseModifierInterface) {
            return $this->standardModifier;
        }

        $configuredClass = $this->standardModifier
            ?? Modifiers::fromConfig()->get('standard')
            ?? StandardViewModifier::class;

        return $this->standardModifier = new $configuredClass();
    }

    public function setInertiaModifier(ResponseModifierInterface|string $modifier): self
    {
        $this->inertiaModifier = $modifier;

        return $this;
    }

    public function setJsonModifier(ResponseModifierInterface|string $modifier): self
    {
        $this->jsonModifier = $modifier;

        return $this;
    }

    public function setStandardModifier(ResponseModifierInterface|string $modifier): self
    {
        $this->standardModifier = $modifier;

        return $this;
    }
}
