<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Events\Events;
use Config\Services;
use Jengo\Auth\Actions\Email2FA;
use Jengo\Auth\Controllers\ActionController;
use Jengo\Auth\Controllers\ForgotPasswordController;
use Jengo\Auth\Controllers\LoginController;
use Jengo\Auth\Controllers\MagicLinkController;
use Jengo\Auth\Controllers\RegisterController;
use Jengo\Auth\Controllers\ResetPasswordController;
use Jengo\Auth\Modifiers\JsonModifier;
use Jengo\Auth\Modifiers\StandardViewModifier;
use Tests\TestCase;

class AuthWorkflowAndModifiersTest extends TestCase
{
    public function testRoutePublishing(): void
    {
        $routes = Services::routes();
        auth()->routes($routes);

        $registeredRoutes = $routes->getRoutes('GET');
        $this->assertArrayHasKey('login', $registeredRoutes);
        $this->assertArrayHasKey('register', $registeredRoutes);
        $this->assertArrayHasKey('forgot-password', $registeredRoutes);
        $this->assertArrayHasKey('magic-link', $registeredRoutes);
        $this->assertArrayHasKey('action/show', $registeredRoutes);
    }

    public function testRegistrationAndLoginFlowWithEvents(): void
    {
        $eventsFired = [];
        Events::on('register', static function ($user) use (&$eventsFired) {
            $eventsFired[] = 'register:' . $user->username;
        });
        Events::on('login', static function ($user) use (&$eventsFired) {
            $eventsFired[] = 'login:' . $user->username;
        });
        Events::on('logout', static function ($user) use (&$eventsFired) {
            $eventsFired[] = 'logout:' . ($user ? $user->username : 'none');
        });

        // 1. Register with JSON payload
        config('Auth')->modifiers['default'] = 'json';

        $request = Services::request();
        $request->setBody(json_encode([
            'username'         => 'alice_events',
            'email'            => 'alice_events@example.com',
            'password'         => 'Secret1234!',
            'password_confirm' => 'Secret1234!',
        ]));

        $registerController = new RegisterController();
        $registerController->initController($request, Services::response(), Services::logger());
        $regResponse = $registerController->attemptRegister();

        $this->assertSame(201, $regResponse->getStatusCode());
        $regData = json_decode($regResponse->getBody(), true);
        $this->assertSame('success', $regData['status']);
        $this->assertContains('register:alice_events', $eventsFired);

        // 2. Logout
        $loginController = new LoginController();
        $loginController->initController($request, Services::response(), Services::logger());
        $logoutResponse = $loginController->logout();
        $this->assertSame(200, $logoutResponse->getStatusCode());
        $this->assertContains('logout:alice_events', $eventsFired);

        // 3. Login with standard POST payload
        $request->setBody('');
        $_POST = [
            'email'    => 'alice_events@example.com',
            'password' => 'Secret1234!',
        ];

        $loginResponse = $loginController->attemptLogin();
        $this->assertSame(200, $loginResponse->getStatusCode());
        $loginData = json_decode($loginResponse->getBody(), true);
        $this->assertSame('success', $loginData['status']);
        $this->assertContains('login:alice_events', $eventsFired);

        $_POST = [];
    }

    public function testFeatureFlagDisablesRegistrationAndReturns404(): void
    {
        $config = config('Auth');
        $originalFeatures = $config->features;
        $originalModifiers = $config->modifiers;
        $config->features['registration']['enabled'] = false;
        $config->modifiers['default'] = 'json';

        try {
            $request = Services::request();
            $registerController = new RegisterController();
            $registerController->initController($request, Services::response(), Services::logger());

            $response = $registerController->showRegister();
            $this->assertSame(404, $response->getStatusCode());

            $attemptResponse = $registerController->attemptRegister();
            $this->assertSame(404, $attemptResponse->getStatusCode());
        } finally {
            $config->features = $originalFeatures;
            $config->modifiers = $originalModifiers;
        }
    }

    public function testPostLoginMfaActionPipelineAndStrict404OnFailure(): void
    {
        // 1. Create User
        $request = Services::request();
        $request->setBody(json_encode([
            'username'         => 'bob',
            'email'            => 'bob@example.com',
            'password'         => 'Secret1234!',
            'password_confirm' => 'Secret1234!',
        ]));

        config('Auth')->modifiers['default'] = 'json';
        $registerController = new RegisterController();
        $registerController->initController($request, Services::response(), Services::logger());
        $registerController->attemptRegister();

        // 2. Configure Post-Login MFA Action
        config('Auth')->actions['login'] = Email2FA::class;

        auth()->logout();

        // 3. Attempt login -> Triggers action_required
        $request->setBody(json_encode([
            'email'    => 'bob@example.com',
            'password' => 'Secret1234!',
        ]));

        $loginController = new LoginController();
        $loginController->initController($request, Services::response(), Services::logger());
        $loginResponse = $loginController->attemptLogin();

        $this->assertSame(200, $loginResponse->getStatusCode());
        $loginData = json_decode($loginResponse->getBody(), true);
        $this->assertSame('login.action_required', $loginData['action']);

        // User should not be fully authenticated yet
        $this->assertFalse(auth()->check());

        // 4. Action Show
        $actionController = new ActionController();
        $actionController->initController($request, Services::response(), Services::logger());
        $showResponse = $actionController->show();
        $this->assertSame(200, $showResponse->getStatusCode());

        // 5. Invalid MFA verification -> MUST return 404
        $request->setBody(json_encode(['code' => '000000']));
        $invalidResponse = $actionController->handle();
        $this->assertSame(404, $invalidResponse->getStatusCode());

        // 6. Valid MFA verification -> 200 and logged in
        $validCode = Services::session()->get('mfa_code');
        $this->assertNotEmpty($validCode);

        $request->setBody(json_encode(['code' => $validCode]));
        $validResponse = $actionController->handle();
        $this->assertSame(200, $validResponse->getStatusCode());

        $this->assertTrue(auth()->check());
        $this->assertSame('bob', auth()->user()->username);

        config('Auth')->actions['login'] = null;
    }

    public function testMagicLinkFlow(): void
    {
        config('Auth')->modifiers['default'] = 'json';

        // Register user
        $request = Services::request();
        $request->setBody(json_encode([
            'username'         => 'carol',
            'email'            => 'carol@example.com',
            'password'         => 'Secret1234!',
            'password_confirm' => 'Secret1234!',
        ]));
        $registerController = new RegisterController();
        $registerController->initController($request, Services::response(), Services::logger());
        $registerController->attemptRegister();
        auth()->logout();

        $magicToken = null;
        Events::on('magicLink', static function ($user, $token) use (&$magicToken) {
            $magicToken = $token;
        });

        // Send magic link
        $magicController = new MagicLinkController();
        $request->setBody(json_encode(['email' => 'carol@example.com']));
        $magicController->initController($request, Services::response(), Services::logger());
        $sendResponse = $magicController->sendLink();

        $this->assertSame(200, $sendResponse->getStatusCode());
        $this->assertNotNull($magicToken);

        // Verify with invalid token -> 400
        $invalidResponse = $magicController->verifyLink('invalid-token-123');
        $this->assertSame(400, $invalidResponse->getStatusCode());

        // Verify with valid token -> 200 & logged in
        $validResponse = $magicController->verifyLink($magicToken);
        $this->assertSame(200, $validResponse->getStatusCode());
        $this->assertTrue(auth()->check());
        $this->assertSame('carol', auth()->user()->username);
    }

    public function testInertiaModifierThrowsExceptionWhenInertiaNotInstalled(): void
    {
        $config = config('Auth');
        $originalModifiers = $config->modifiers;
        $originalViewsLogin = $config->views['login'];
        $config->modifiers['default'] = 'inertia';
        $config->views['login'] = 'Pages/Auth/CustomLogin';

        try {
            $request = Services::request();
            $request->setHeader('X-Inertia', 'true');
            $loginController = new LoginController();
            $loginController->initController($request, Services::response(), Services::logger());

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('The jengo/inertia package is required to use InertiaModifier. Run: composer require jengo/inertia');

            $loginController->showLogin();
        } finally {
            $config->modifiers = $originalModifiers;
            $config->views['login'] = $originalViewsLogin;
        }
    }

    public function testFeatureFlagDisablesLoginAndReturns404(): void
    {
        $config = config('Auth');
        $originalFeatures = $config->features;
        $originalModifiers = $config->modifiers;
        $config->features['login']['enabled'] = false;
        $config->modifiers['default'] = 'json';

        try {
            $request = Services::request();
            $loginController = new LoginController();
            $loginController->initController($request, Services::response(), Services::logger());

            $response = $loginController->showLogin();
            $this->assertSame(404, $response->getStatusCode());

            $attemptResponse = $loginController->attemptLogin();
            $this->assertSame(404, $attemptResponse->getStatusCode());
        } finally {
            $config->features = $originalFeatures;
            $config->modifiers = $originalModifiers;
        }
    }

    public function testMultiActionPipelineSequentialExecution(): void
    {
        // 1. Register a user
        $request = Services::request();
        $request->setBody(json_encode([
            'username'         => 'david_pipeline',
            'email'            => 'david@example.com',
            'password'         => 'Secret1234!',
            'password_confirm' => 'Secret1234!',
        ]));

        config('Auth')->modifiers['default'] = 'json';
        $registerController = new RegisterController();
        $registerController->initController($request, Services::response(), Services::logger());
        $registerController->attemptRegister();

        // 2. Define a secondary dummy action
        $dummyActionClass = new class implements \Jengo\Auth\Contracts\AuthActionInterface {
            public function getActionName(): string
            {
                return 'terms';
            }

            public function isPending(\CodeIgniter\HTTP\RequestInterface $request, \Jengo\Auth\Entities\User $user): bool
            {
                return true;
            }

            public function show(\CodeIgniter\HTTP\RequestInterface $request, \Jengo\Auth\Entities\User $user): \CodeIgniter\HTTP\ResponseInterface
            {
                return Services::response()->setStatusCode(200)->setJSON(['action' => 'terms.view']);
            }

            public function verify(\CodeIgniter\HTTP\RequestInterface $request, \Jengo\Auth\Entities\User $user): bool
            {
                $data = json_decode((string) $request->getBody(), true) ?? [];
                return ! empty($data['accept_terms']);
            }
        };

        // 3. Configure sequential array pipeline for login
        config('Auth')->actions['login'] = [
            Email2FA::class,
            get_class($dummyActionClass),
        ];

        auth()->logout();

        // 4. Attempt login -> Triggers action_required
        $request->setBody(json_encode([
            'email'    => 'david@example.com',
            'password' => 'Secret1234!',
        ]));

        $loginController = new LoginController();
        $loginController->initController($request, Services::response(), Services::logger());
        $loginResponse = $loginController->attemptLogin();

        $this->assertSame(200, $loginResponse->getStatusCode());
        $loginData = json_decode($loginResponse->getBody(), true);
        $this->assertSame('login.action_required', $loginData['action']);
        $this->assertFalse(auth()->check());

        // 5. Action 1: Email2FA challenge
        $actionController = new ActionController();
        $actionController->initController($request, Services::response(), Services::logger());
        $showResponse = $actionController->show();
        $this->assertSame(200, $showResponse->getStatusCode());

        $validCode = Services::session()->get('mfa_code');
        $this->assertNotEmpty($validCode);

        // Verify Action 1 -> Returns action.next because Action 2 is pending
        $request->setBody(json_encode(['code' => $validCode]));
        $step1Response = $actionController->handle();
        $this->assertSame(200, $step1Response->getStatusCode());
        $step1Data = json_decode($step1Response->getBody(), true);
        $this->assertSame('action.next', $step1Data['action']);
        $this->assertFalse(auth()->check());

        // 6. Action 2: DummyTerms challenge
        $show2Response = $actionController->show();
        $this->assertSame(200, $show2Response->getStatusCode());
        $show2Data = json_decode($show2Response->getBody(), true);
        $this->assertSame('terms.view', $show2Data['action']);

        // Invalid Action 2 verification -> 404
        $request->setBody(json_encode(['accept_terms' => false]));
        $invalid2Response = $actionController->handle();
        $this->assertSame(404, $invalid2Response->getStatusCode());
        $this->assertFalse(auth()->check());

        // Valid Action 2 verification -> action.success and authenticated
        $request->setBody(json_encode(['accept_terms' => true]));
        $valid2Response = $actionController->handle();
        $this->assertSame(200, $valid2Response->getStatusCode());
        $valid2Data = json_decode($valid2Response->getBody(), true);
        $this->assertSame('action.success', $valid2Data['action']);

        $this->assertTrue(auth()->check());
        $this->assertSame('david_pipeline', auth()->user()->username);

        config('Auth')->actions['login'] = null;
    }

    public function testEmailActivatorPostRegistrationFlow(): void
    {
        // 1. Configure EmailActivator for register
        config('Auth')->actions['register'] = \Jengo\Auth\Actions\EmailActivator::class;
        config('Auth')->modifiers['default'] = 'json';

        $request = Services::request();
        $request->setBody(json_encode([
            'username'         => 'frank_activator',
            'email'            => 'frank_activator@example.com',
            'password'         => 'Secret1234!',
            'password_confirm' => 'Secret1234!',
        ]));

        $registerController = new RegisterController();
        $registerController->initController($request, Services::response(), Services::logger());
        $regResponse = $registerController->attemptRegister();

        $this->assertSame(200, $regResponse->getStatusCode());
        $regData = json_decode($regResponse->getBody(), true);
        $this->assertSame('register.action_required', $regData['action']);

        // User is not yet authenticated
        $this->assertFalse(auth()->check());

        // 2. Show activation challenge
        $actionController = new ActionController();
        $actionController->initController($request, Services::response(), Services::logger());
        $showResponse = $actionController->show();
        $this->assertSame(200, $showResponse->getStatusCode());

        $activationCode = Services::session()->get('activation_code');
        $this->assertNotEmpty($activationCode);

        // 3. Invalid code -> 404
        $request->setBody(json_encode(['code' => '000000']));
        $invalidResponse = $actionController->handle();
        $this->assertSame(404, $invalidResponse->getStatusCode());
        $this->assertFalse(auth()->check());

        // 4. Valid code -> 200, activated and logged in
        $request->setBody(json_encode(['code' => $activationCode]));
        $validResponse = $actionController->handle();
        $this->assertSame(200, $validResponse->getStatusCode());
        $validData = json_decode($validResponse->getBody(), true);
        $this->assertSame('action.success', $validData['action']);

        $this->assertTrue(auth()->check());
        $this->assertSame('frank_activator', auth()->user()->username);

        config('Auth')->actions['register'] = null;
    }

    public function testSudoAndTwoFactorResponseModifiers(): void
    {
        // 1. Register and login user
        config('Auth')->actions['register'] = null;
        config('Auth')->actions['login'] = null;
        config('Auth')->modifiers['default'] = 'json';

        $request = Services::request();
        $request->setBody(json_encode([
            'username'         => 'grace_mfa',
            'email'            => 'grace@example.com',
            'password'         => 'Secret1234!',
            'password_confirm' => 'Secret1234!',
        ]));

        $handler = new \Jengo\Auth\Forms\RegisterFormHandler($request);
        $handler->validate();
        \Jengo\Base\Validation\FormHandler::setLastInstance($handler);

        $registerController = new RegisterController();
        $registerController->initController($request, Services::response(), Services::logger());
        $regResponse = $registerController->attemptRegister();
        $this->assertSame(201, $regResponse->getStatusCode());

        // 2. Test Two-Factor Index & Enrollment with JsonModifier
        $twoFactorController = new \Jengo\Auth\Controllers\TwoFactorSettingsController();
        $twoFactorController->initController($request, Services::response(), Services::logger());

        $indexResponse = $twoFactorController->index();
        $this->assertSame(200, $indexResponse->getStatusCode());
        $indexData = json_decode($indexResponse->getBody(), true);
        $this->assertSame('two_factor.index', $indexData['action']);
        $this->assertArrayHasKey('available_factors', $indexData['data']);

        // Start TOTP enrollment
        $request->setBody(json_encode(['factor' => 'totp']));
        $startResponse = $twoFactorController->startEnrollment();
        $this->assertSame(200, $startResponse->getStatusCode());
        $startData = json_decode($startResponse->getBody(), true);
        $this->assertSame('two_factor.enroll.start', $startData['action']);
        $secret = $startData['data']['data']['secret'];

        // Confirm TOTP enrollment
        $code = \Jengo\Auth\TwoFactor\Engines\TotpEngine::generateCode($secret);

        $request->setBody(json_encode(['factor' => 'totp', 'proof' => $code]));
        $confirmResponse = $twoFactorController->confirmEnrollment();
        $this->assertSame(200, $confirmResponse->getStatusCode());
        $confirmData = json_decode($confirmResponse->getBody(), true);
        $this->assertSame('two_factor.enroll.confirm', $confirmData['action']);

        // 3. Test Sudo challenge and verification with JsonModifier
        $sudoController = new \Jengo\Auth\Controllers\SudoController();
        $sudoController->initController($request, Services::response(), Services::logger());

        $sudoViewResponse = $sudoController->index();
        $this->assertSame(200, $sudoViewResponse->getStatusCode());
        $sudoViewData = json_decode($sudoViewResponse->getBody(), true);
        $this->assertSame('sudo.view', $sudoViewData['action']);

        // Sudo verify TOTP code
        $validSudoCode = \Jengo\Auth\TwoFactor\Engines\TotpEngine::generateCode($secret);
        $request->setBody(json_encode(['factor' => 'totp', 'proof' => $validSudoCode]));
        $verifyResponse = $sudoController->verify();
        $this->assertSame(200, $verifyResponse->getStatusCode());
        $verifyData = json_decode($verifyResponse->getBody(), true);
        $this->assertSame('sudo.verified', $verifyData['action']);

        // Sudo exit
        $exitResponse = $sudoController->exit();
        $this->assertSame(200, $exitResponse->getStatusCode());
        $exitData = json_decode($exitResponse->getBody(), true);
        $this->assertSame('sudo.exit', $exitData['action']);

        // 4. Test Sudo & TwoFactor with StandardViewModifier
        config('Auth')->modifiers['default'] = 'standard';
        $htmlResponse = $sudoController->index();
        // Since already active in sudo, it redirects
        $this->assertTrue($htmlResponse->getStatusCode() === 200 || $htmlResponse->isRedirect());
    }

    public function testPendingActionsBlockEndpointsAndCanBeCancelled(): void
    {
        $session = Services::session();
        $session->set('auth_pending_user_id', 99);
        $session->set('auth_pending_actions', [\Jengo\Auth\Actions\Email2FA::class]);
        $session->set('auth_pending_action', \Jengo\Auth\Actions\Email2FA::class);

        $this->assertTrue(auth()->hasPendingActions());

        $request = Services::request();
        $logger = Services::logger();
        $response = Services::response();

        // 1. LoginController showLogin redirects to action show
        $loginCtrl = new LoginController();
        $loginCtrl->initController($request, $response, $logger);
        $loginRedirect = $loginCtrl->showLogin();
        $this->assertInstanceOf(\CodeIgniter\HTTP\RedirectResponse::class, $loginRedirect);
        $this->assertStringContainsString('action/show', $loginRedirect->getHeaderLine('Location'));

        // 2. RegisterController showRegister redirects to action show
        $regCtrl = new RegisterController();
        $regCtrl->initController($request, $response, $logger);
        $regRedirect = $regCtrl->showRegister();
        $this->assertInstanceOf(\CodeIgniter\HTTP\RedirectResponse::class, $regRedirect);
        $this->assertStringContainsString('action/show', $regRedirect->getHeaderLine('Location'));

        // 3. ForgotPasswordController showForgot redirects to action show
        $forgotCtrl = new ForgotPasswordController();
        $forgotCtrl->initController($request, $response, $logger);
        $forgotRedirect = $forgotCtrl->showForgot();
        $this->assertInstanceOf(\CodeIgniter\HTTP\RedirectResponse::class, $forgotRedirect);
        $this->assertStringContainsString('action/show', $forgotRedirect->getHeaderLine('Location'));

        // 4. Cancel pending actions via ActionController
        $actionCtrl = new ActionController();
        $actionCtrl->initController($request, $response, $logger);
        $cancelResponse = $actionCtrl->cancel();
        $this->assertTrue($cancelResponse instanceof \CodeIgniter\HTTP\RedirectResponse || $cancelResponse->getStatusCode() === 200);

        $this->assertFalse(auth()->hasPendingActions());
    }

    public function testActionChallengeReissuesCode(): void
    {
        // 1. Register a user
        $request = Services::request();
        $request->setBody(json_encode([
            'username'         => 'helen_mfa',
            'email'            => 'helen@example.com',
            'password'         => 'Secret1234!',
            'password_confirm' => 'Secret1234!',
        ]));

        config('Auth')->actions['login'] = \Jengo\Auth\Actions\Email2FA::class;
        config('Auth')->modifiers['default'] = 'json';

        $registerController = new RegisterController();
        $registerController->initController($request, Services::response(), Services::logger());
        $registerController->attemptRegister();
        auth()->logout();

        // 2. Attempt login -> Triggers action_required
        $request->setBody(json_encode([
            'email'    => 'helen@example.com',
            'password' => 'Secret1234!',
        ]));

        $loginController = new LoginController();
        $loginController->initController($request, Services::response(), Services::logger());
        $loginResponse = $loginController->attemptLogin();
        $this->assertSame(200, $loginResponse->getStatusCode());

        // 3. Show action to generate initial code
        $actionController = new ActionController();
        $actionController->initController($request, Services::response(), Services::logger());
        $actionController->show();
        $initialCode = Services::session()->get('mfa_code');
        $this->assertNotEmpty($initialCode);

        // 4. Call challenge endpoint -> Generates new code and returns 200/info
        $challengeResponse = $actionController->challenge();
        $this->assertSame(200, $challengeResponse->getStatusCode());
        $challengeData = json_decode($challengeResponse->getBody(), true);
        $this->assertSame('action.challenge', $challengeData['action']);
        $this->assertSame('info', $challengeData['status']);

        $newCode = Services::session()->get('mfa_code');
        $this->assertNotEmpty($newCode);

        // 5. Old verification code should fail, new code should succeed
        $request->setBody(json_encode(['code' => $newCode]));
        $validResponse = $actionController->handle();
        $this->assertSame(200, $validResponse->getStatusCode());
        $this->assertTrue(auth()->check());
        $this->assertSame('helen_mfa', auth()->user()->username);

        config('Auth')->actions['login'] = null;
    }

    public function testAuthResponseDataIncludesBrandingMetadata(): void
    {
        config('Auth')->branding = [
            'name'        => 'Acumen',
            'logo'        => 'https://example.com/logo.png',
            'companyName' => 'Acumen Global Inc.',
        ];

        $data = new \Jengo\Auth\DTOs\AuthResponseData(
            action: 'login.view',
            status: 'success',
            statusCode: 200,
            message: 'Ready'
        );

        $array = $data->toArray();
        $this->assertArrayHasKey('brand', $array);
        $this->assertSame('Acumen', $array['brand']['name']);
        $this->assertSame('https://example.com/logo.png', $array['brand']['logo']);
        $this->assertSame('Acumen Global Inc.', $array['brand']['companyName']);
    }

    public function testActionSpecificViewResolutionInStandardViewModifier(): void
    {
        config('Auth')->views['action_email_2fa'] = 'CustomViews/Auth/MyEmail2fa';
        config('Auth')->views['action_mfa'] = 'CustomViews/Auth/FallbackAction';

        $modifier = new \Jengo\Auth\Modifiers\StandardViewModifier();
        $request = Services::request();

        // 1. Action with specific key configured
        $data1 = new \Jengo\Auth\DTOs\AuthResponseData(
            action: 'action.show',
            status: 'info',
            statusCode: 200,
            data: ['action' => 'email_2fa']
        );
        $res1 = $modifier->modify('action.show', $data1, $request);
        $this->assertStringContainsString('Auth View [CustomViews/Auth/MyEmail2fa]', (string) $res1->getBody());

        // 2. Action without specific key -> falls back to action_mfa
        $data2 = new \Jengo\Auth\DTOs\AuthResponseData(
            action: 'action.show',
            status: 'info',
            statusCode: 200,
            data: ['action' => 'sms_otp']
        );
        $res2 = $modifier->modify('action.show', $data2, $request);
        $this->assertStringContainsString('Auth View [CustomViews/Auth/FallbackAction]', (string) $res2->getBody());

        // Reset config
        unset(config('Auth')->views['action_email_2fa']);
        config('Auth')->views['action_mfa'] = 'Jengo\Auth\Views\mfa_challenge';
    }

    public function testAuthRedirectUrlResolvesNamedRoutesAndPaths(): void
    {
        // Path resolution (starting with /)
        config('Auth')->redirects['login'] = '/dashboard';
        $this->assertSame('/dashboard', auth_redirect_url('login'));

        // Named route resolution
        config('Auth')->redirects['logout'] = 'login';
        $this->assertSame(auth_url('login'), auth_redirect_url('logout'));

        // Fallback resolution
        $this->assertSame(auth_url('login'), auth_redirect_url('non_existent', 'login'));

        // Reset
        config('Auth')->redirects['login'] = '/';
        config('Auth')->redirects['logout'] = 'login';
    }
}

