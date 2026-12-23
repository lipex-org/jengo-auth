<?php

declare(strict_types=1);

namespace Jengo\Auth\Support;

use CodeIgniter\Router\RouteCollection;
use Config\Services;
use DateTimeInterface;
use InvalidArgumentException;
use RuntimeException;
use Jengo\Auth\Authentication\Authenticators\SessionGuard;
use Jengo\Auth\Authentication\Authenticators\TokenGuard;
use Jengo\Auth\Authentication\Authenticators\UniversalGuard;
use Jengo\Auth\Authentication\Contracts\GuardInterface;
use Jengo\Auth\Authentication\DTOs\AuthResult;
use Jengo\Auth\Authentication\DTOs\TokenResult;
use Jengo\Auth\Authentication\Password\PasswordHasher;
use Jengo\Auth\Authentication\Throttling\RateLimiter;
use Jengo\Auth\DTOs\AuthResponseData;
use Jengo\Auth\Entities\User;
use Jengo\Auth\Models\UserIdentityModel;
use Jengo\Auth\Models\UserModel;
use Jengo\Auth\Models\UserTokenModel;
use Vima\Core\Permission\Fluent\PermissionResource;
use Vima\Core\Permission\Services\PermissionService;
use Vima\Core\Policy\Services\PolicyRegistry;
use Vima\Core\Role\Fluent\RoleResource;
use Vima\Core\Role\Services\RoleService;
use Vima\Core\Vima;
use Vima\Core\VimaManager;

class AuthManager
{
    protected ?string $defaultGuard = null;
    protected array $guards = [];
    protected array $customCreators = [];
    protected PasswordHasher $hasher;
    protected RateLimiter $rateLimiter;
    protected UserModel $userModel;
    protected UserIdentityModel $identityModel;
    protected UserTokenModel $tokenModel;

    public function __construct(
        ?GuardInterface $defaultGuardInstance = null,
        ?PasswordHasher $hasher = null,
        ?RateLimiter $rateLimiter = null,
        ?UserModel $userModel = null,
        ?UserIdentityModel $identityModel = null,
        ?UserTokenModel $tokenModel = null
    ) {
        $this->userModel      = $userModel ?? new UserModel();
        $this->identityModel  = $identityModel ?? new UserIdentityModel();
        $this->tokenModel     = $tokenModel ?? new UserTokenModel();
        $this->hasher         = $hasher ?? new PasswordHasher();
        $this->rateLimiter    = $rateLimiter ?? new RateLimiter();

        if ($defaultGuardInstance !== null) {
            $this->guards['universal'] = $defaultGuardInstance;
        }
    }

    /**
     * Register a custom guard creator closure.
     */
    public function extend(string $name, callable $callback): self
    {
        $this->customCreators[$name] = $callback;
        unset($this->guards[$name]);

        return $this;
    }

    /**
     * Explicitly set a guard instance for a given name.
     */
    public function setGuard(string $name, GuardInterface $guard): self
    {
        $this->guards[$name] = $guard;

        return $this;
    }

    /**
     * Get the default guard name.
     */
    public function getDefaultDriver(): string
    {
        $config = config('Auth');
        $guards = (array) ($config->guards ?? []);

        // A runtime default set via setDefaultDriver() always wins.
        if ($this->defaultGuard !== null && $this->defaultGuard !== '') {
            return $this->defaultGuard;
        }

        // New style: guards['default'] names the default guard.
        if ($this->isGuardSelector($guards)) {
            $default = $guards['default'];
            if (is_string($default) && $default !== '') {
                return $default;
            }
        }

        $default = $config->defaultGuard ?? null;

        if ($default !== null && $default !== '') {
            return $default;
        }

        foreach ($guards as $name => $definition) {
            if ($name === 'default' && $this->isGuardSelector($guards)) {
                continue;
            }
            return (string) $name;
        }

        throw new RuntimeException("No default authentication guard is configured in the Auth configuration.");
    }

    /**
     * Tell if guards['default'] is a selector instead of a guard definition.
     */
    protected function isGuardSelector(array $guards): bool
    {
        if (! isset($guards['default']) || ! is_string($guards['default']) || $guards['default'] === '') {
            return false;
        }

        $selected = $guards['default'];

        return $selected !== 'default' && array_key_exists($selected, $guards);
    }

    /**
     * Set the default guard name.
     */
    public function setDefaultDriver(string $name): self
    {
        $this->defaultGuard = $name;

        return $this;
    }

    /**
     * Switch or resolve a specific guard driver based strictly on Auth configuration and registered extensions.
     */
    public function guard(?string $name = null): GuardInterface
    {
        $configGuards = (array) (config('Auth')->guards ?? []);

        if ($this->isGuardSelector($configGuards)) {
            unset($configGuards['default']);
        }

        // 1. Check custom instances and extensions if explicit name is provided
        if ($name !== null) {
            if (isset($this->guards[$name])) {
                return $this->guards[$name];
            }

            if (isset($this->customCreators[$name])) {
                return $this->guards[$name] = ($this->customCreators[$name])($this);
            }
        }

        // 2. Resolve default name if none given
        $name = $name ?? $this->getDefaultDriver();

        if (isset($this->guards[$name])) {
            return $this->guards[$name];
        }

        if (isset($this->customCreators[$name])) {
            return $this->guards[$name] = ($this->customCreators[$name])($this);
        }

        // 3. Verify guards exist in configuration
        if (empty($configGuards)) {
            throw new RuntimeException("No authentication guards are defined in the Auth configuration.");
        }

        if (! isset($configGuards[$name])) {
            throw new InvalidArgumentException("Authentication guard [{$name}] is not defined in the Auth configuration.");
        }

        // 4. Resolve from config definition
        $guardDefinition = $configGuards[$name];

        if ($guardDefinition instanceof GuardInterface) {
            return $this->guards[$name] = $guardDefinition;
        }

        if (is_callable($guardDefinition)) {
            $instance = $guardDefinition($this);
            if (! ($instance instanceof GuardInterface)) {
                throw new InvalidArgumentException("Guard creator for [{$name}] must return an instance of " . GuardInterface::class);
            }
            return $this->guards[$name] = $instance;
        }

        if (is_string($guardDefinition)) {
            if (! class_exists($guardDefinition)) {
                throw new InvalidArgumentException("Guard class [{$guardDefinition}] defined for guard [{$name}] does not exist.");
            }

            if ($guardDefinition === SessionGuard::class || is_subclass_of($guardDefinition, SessionGuard::class)) {
                $instance = new $guardDefinition($this->userModel, $this->identityModel, $this->hasher);
            } elseif ($guardDefinition === TokenGuard::class || is_subclass_of($guardDefinition, TokenGuard::class)) {
                $instance = new $guardDefinition($this->userModel);
            } else {
                $instance = new $guardDefinition();
            }

            if (! ($instance instanceof GuardInterface)) {
                throw new InvalidArgumentException("Guard class [{$guardDefinition}] must implement " . GuardInterface::class);
            }

            return $this->guards[$name] = $instance;
        }

        throw new InvalidArgumentException("Invalid guard definition for [{$name}] in Auth configuration.");
    }

    /**
     * Access the underlying Vima Access Manager.
     */
    public function vima(): VimaManager
    {
        return Services::vima();
    }

    /**
     * Determine if current request user is authenticated.
     */
    public function check(): bool
    {
        return $this->guard()->check();
    }

    /**
     * Determine if current request user is guest.
     */
    public function guest(): bool
    {
        return $this->guard()->guest();
    }

    /**
     * Get the authenticated user entity.
     */
    public function currentUser(): ?User
    {
        return $this->guard()->user();
    }

    /**
     * Get the authenticated user ID.
     */
    public function id(): ?int
    {
        return $this->guard()->id();
    }

    /**
     * Attempt login with credentials.
     */
    public function attempt(array $credentials = [], bool $remember = false): AuthResult
    {
        return $this->guard()->attempt($credentials, $remember);
    }

    /**
     * Manually log in a user.
     */
    public function login(User $user, bool $remember = false): void
    {
        $this->guard()->login($user, $remember);
    }

    /**
     * Log out current user and clear any pending action state.
     */
    public function logout(bool $regenerate = true): void
    {
        $this->cancelPendingActions();
        if (method_exists($this->guard(), 'logout')) {
            $this->guard()->logout($regenerate);
        } else {
            $this->guard()->logout();
        }
    }

    /**
     * Determine if there are pending authentication actions (MFA/pipeline) for the current session.
     */
    public function hasPendingActions(): bool
    {
        $session = Services::session();
        $sessionKey = config('Auth')->session['pendingUserKey'] ?? 'auth_pending_user_id';
        $userId = $session->get($sessionKey);

        $actions = $session->get('auth_pending_actions');
        if (! is_array($actions) || empty($actions)) {
            $single = $session->get('auth_pending_action');
            $actions = $single ? [$single] : [];
        }

        return $userId !== null && ! empty($actions);
    }

    /**
     * Get the pending user undergoing an authentication action pipeline, if any.
     */
    public function getPendingUser(): ?User
    {
        $session = Services::session();
        $sessionKey = config('Auth')->session['pendingUserKey'] ?? 'auth_pending_user_id';
        $userId = $session->get($sessionKey);

        if (! $userId) {
            return null;
        }

        return $this->getUserModel()->find((int) $userId);
    }

    /**
     * Cancel and wipe any ongoing authentication action pipeline.
     */
    public function cancelPendingActions(): void
    {
        $session = Services::session();
        $sessionKey = config('Auth')->session['pendingUserKey'] ?? 'auth_pending_user_id';
        $session->remove([$sessionKey, 'auth_pending_actions', 'auth_pending_action']);
    }

    /**
     * Set the active user on the current guard.
     */
    public function setUser(User $user): self
    {
        $guard = $this->guard();
        if (method_exists($guard, 'setUser')) {
            $guard->setUser($user);
        }

        return $this;
    }

    /**
     * Check permission or policy on resource.
     */
    public function can(string $permission, mixed ...$arguments): bool
    {
        $user = null;

        if (! empty($arguments) && $arguments[count($arguments) - 1] instanceof User) {
            $user = array_pop($arguments);
        } else {
            $user = $this->currentUser();
        }

        if ($user === null) {
            return false;
        }

        return $this->vima()->can($user, $permission, ...$arguments);
    }

    /**
     * Check inverse of can().
     */
    public function cannot(string $permission, mixed ...$arguments): bool
    {
        return ! $this->can($permission, ...$arguments);
    }

    /**
     * Authorize an action or throw AccessDeniedException.
     */
    public function authorize(string $permission, mixed ...$arguments): void
    {
        $user = null;
        if (! empty($arguments) && $arguments[count($arguments) - 1] instanceof User) {
            $user = array_pop($arguments);
        } else {
            $user = $this->currentUser();
        }

        if ($user === null) {
            throw new \Jengo\Auth\Exceptions\AccessDeniedException("Unauthenticated user cannot perform [{$permission}].", 401, null, $permission);
        }

        $this->vima()->authorize($user, $permission, ...$arguments);
    }

    /**
     * User access / Fluent resource manager.
     */
    public function user(mixed $user = null): mixed
    {
        if ($user === null) {
            return $this->currentUser();
        }

        if (is_int($user) || is_string($user)) {
            $userObj = is_numeric($user)
                ? $this->userModel->find((int) $user)
                : $this->userModel->where('username', $user)->first();

            if ($userObj) {
                return $this->vima()->user($userObj);
            }

            return $this->vima()->user(new User(['id' => $user]));
        }

        return $this->vima()->user($user);
    }

    /**
     * Contextual fluent Vima Role resource.
     */
    public function role(mixed $role): RoleResource
    {
        return $this->vima()->role($role);
    }

    /**
     * Contextual fluent Vima Permission resource.
     */
    public function permission(mixed $permission): PermissionResource
    {
        return $this->vima()->permission($permission);
    }

    /**
     * Global Vima Role Service.
     */
    public function roles(): RoleService
    {
        return Vima::roles();
    }

    /**
     * Global Vima Permission Service.
     */
    public function permissions(): PermissionService
    {
        return Vima::permissions();
    }

    /**
     * Global Vima Policy Registry.
     */
    public function policies(): PolicyRegistry
    {
        return Vima::policies();
    }

    /**
     * Check if user has role.
     */
    public function hasRole(mixed $user, string $role): bool
    {
        return $this->vima()->user($user)->has()->role($role);
    }

    /**
     * Check if user is superadmin.
     */
    public function isSuperAdmin(mixed $user): bool
    {
        return $this->vima()->user($user)->is()->superAdmin();
    }

    /**
     * Create personal access token for user.
     */
    public function createTokenFor(
        User $user,
        string $name,
        array $abilities = ['*'],
        ?DateTimeInterface $expiresAt = null,
        ?string $prefix = null
    ): TokenResult {
        $tokenGuard = $this->guard('token');
        if ($tokenGuard instanceof TokenGuard) {
            return $tokenGuard->createToken($user, $name, $abilities, $expiresAt, $prefix);
        }

        throw new RuntimeException("Current token guard does not support personal access token generation.");
    }

    /**
     * Publish standard auth routes to a CodeIgniter route collection.
     */
    public function routes(RouteCollection $routes, array $options = []): void
    {
        RouteRegistrar::routes($routes, $options);
    }

    /**
     * Publish core authentication routes (login, register, password reset).
     */
    public function coreRoutes(RouteCollection $routes, array $options = []): void
    {
        RouteRegistrar::core($routes, $options);
    }

    /**
     * Publish magic link authentication routes.
     */
    public function magicLinkRoutes(RouteCollection $routes, array $options = []): void
    {
        RouteRegistrar::magicLink($routes, $options);
    }

    /**
     * Publish post-auth action pipeline routes.
     */
    public function actionRoutes(RouteCollection $routes, array $options = []): void
    {
        RouteRegistrar::action($routes, $options);
    }

    /**
     * Publish Sudo Mode routes.
     */
    public function sudoRoutes(RouteCollection $routes, array $options = []): void
    {
        RouteRegistrar::sudo($routes, $options);
    }

    /**
     * Publish Two-Factor Authentication routes.
     */
    public function twoFactorRoutes(RouteCollection $routes, array $options = []): void
    {
        RouteRegistrar::twoFactor($routes, $options);
    }

    /**
     * Publish Personal Access Tokens API routes.
     */
    public function tokenRoutes(RouteCollection $routes, array $options = []): void
    {
        RouteRegistrar::tokens($routes, $options);
    }

    /**
     * Publish Social / OAuth authentication routes (redirect & callback).
     */
    public function socialRoutes(RouteCollection $routes, array $options = []): void
    {
        RouteRegistrar::social($routes, $options);
    }

    /**
     * Publish password provisioning / set password routes.
     */
    public function setPasswordRoutes(RouteCollection $routes, array $options = []): void
    {
        RouteRegistrar::setPassword($routes, $options);
    }

    /**
     * Publish user identity management & unlinking routes.
     */
    public function identityRoutes(RouteCollection $routes, array $options = []): void
    {
        RouteRegistrar::identities($routes, $options);
    }


    protected ?ResponseHandler $responseHandler = null;

    /**
     * Get the ResponseHandler instance.
     */
    public function getResponseHandler(): ResponseHandler
    {
        return $this->responseHandler ??= new ResponseHandler();
    }

    /**
     * Set a custom ResponseHandler instance.
     */
    public function setResponseHandler(ResponseHandler $responseHandler): self
    {
        $this->responseHandler = $responseHandler;

        return $this;
    }

    /**
     * Render an auth action response through the configured ResponseHandler.
     */
    public function renderResponse(string $action, AuthResponseData $data, ?\CodeIgniter\HTTP\RequestInterface $request = null): \CodeIgniter\HTTP\ResponseInterface
    {
        return $this->getResponseHandler()->render($action, $data, $request);
    }

    protected ?\Jengo\Auth\Contracts\NotificationSenderInterface $notifier = null;

    /**
     * Get the configured notification sender instance.
     */
    public function getNotifier(): \Jengo\Auth\Contracts\NotificationSenderInterface
    {
        if ($this->notifier !== null) {
            return $this->notifier;
        }

        $notifierClass = config('Auth')->notifier ?? \Jengo\Auth\Notifications\DefaultEmailNotifier::class;
        return $this->notifier = new $notifierClass();
    }

    /**
     * Set a custom notification sender instance (useful for testing or dynamic swapping).
     */
    public function setNotifier(\Jengo\Auth\Contracts\NotificationSenderInterface $notifier): self
    {
        $this->notifier = $notifier;
        return $this;
    }

    // Models & Services getters
    public function getUserModel(): UserModel
    {
        return $this->userModel;
    }

    public function getUserIdentityModel(): UserIdentityModel
    {
        return $this->identityModel;
    }

    public function getUserTokenModel(): UserTokenModel
    {
        return $this->tokenModel;
    }

    public function getHasher(): PasswordHasher
    {
        return $this->hasher;
    }

    public function getRateLimiter(): RateLimiter
    {
        return $this->rateLimiter;
    }

    public function twoFactor(): \Jengo\Auth\TwoFactor\TwoFactorManager
    {
        return Services::twoFactor();
    }

    public function sudo(): \Jengo\Auth\Sudo\SudoManager
    {
        return Services::sudo();
    }

    public function social(): \Jengo\Auth\Social\SocialManager
    {
        return Services::social();
    }

    /**
     * Access the opt-out feature switches from the Auth config.
     */
    public function features(): Features
    {
        return Features::fromConfig();
    }

    /**
     * Access the response modifier settings from the Auth config.
     */
    public function modifiers(): Modifiers
    {
        return Modifiers::fromConfig();
    }
}

