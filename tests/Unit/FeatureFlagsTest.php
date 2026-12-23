<?php

declare(strict_types=1);

namespace Tests\Unit;

use Jengo\Auth\Entities\User;
use Jengo\Auth\Entities\UserIdentity;
use Jengo\Auth\Support\EmailNormalizer;
use Jengo\Auth\Support\Features;
use Tests\TestCase;

class FeatureFlagsTest extends TestCase
{
    public function testCaseInsensitiveEmailsIsEnabledByDefault(): void
    {
        $this->assertTrue(auth()->features()->enabled('case_insensitive_emails'));
        $this->assertSame(['enabled' => true], auth()->features()->get('case_insensitive_emails'));
    }

    public function testFeaturesAreOptOut(): void
    {
        $features = new Features([
            'case_insensitive_emails' => [
                'enabled' => false,
            ],
        ]);

        $this->assertFalse($features->enabled('case_insensitive_emails'));
    }

    public function testUnknownFeatureIsDisabled(): void
    {
        $features = new Features([]);

        $this->assertFalse($features->enabled('unknown_feature'));
    }

    public function testAllPackageFeaturesAreEnabledByDefault(): void
    {
        $features = new Features([]);

        foreach (array_keys(Features::DEFAULTS) as $feature) {
            $this->assertTrue($features->enabled($feature), "Feature [{$feature}] should be enabled by default.");
        }
    }

    public function testFullFeatureConfigurationIsIncluded(): void
    {
        $features = auth()->features();

        $social = $features->get('social');
        $this->assertArrayHasKey('auto_link_verified_email', $social);
        $this->assertArrayHasKey('providers', $social);

        $sudo = $features->get('sudo');
        $this->assertSame(7200, $sudo['lifetime']);
        $this->assertContains('passkey', $sudo['factors']);

        $twoFactor = $features->get('two_factor');
        $this->assertSame('passkey', $twoFactor['default']);
        $this->assertArrayHasKey('drivers', $twoFactor);
    }

    public function testDeprecatedFeatureFlagsStillDisableFeatures(): void
    {
        $config = config('Auth');
        $originalRegistration = $config->allowRegistration;
        $originalSocialEnabled = $config->social['enabled'];
        $originalSudoEnabled = $config->sudo['enabled'];

        $config->allowRegistration = false;
        $config->social['enabled'] = false;
        $config->sudo['enabled'] = false;

        try {
            $features = Features::fromConfig();

            $this->assertFalse($features->enabled('registration'));
            $this->assertFalse($features->enabled('social'));
            $this->assertFalse($features->enabled('sudo'));
        } finally {
            $config->allowRegistration = $originalRegistration;
            $config->social['enabled'] = $originalSocialEnabled;
            $config->sudo['enabled'] = $originalSudoEnabled;
        }
    }

    public function testEmailNormalizationRespectsFeature(): void
    {
        $this->assertSame('user@example.com', EmailNormalizer::normalize('  User@Example.COM  ', true));
        $this->assertSame('User@Example.COM', EmailNormalizer::normalize('  User@Example.COM  ', false));
    }

    public function testEmailLookupIsCaseInsensitiveByDefault(): void
    {
        $auth = auth();

        $user = new User(['username' => 'feature_case_user', 'active' => 1, 'status' => 'active']);
        $userId = (int) $auth->getUserModel()->insert($user);

        $identityModel = $auth->getUserIdentityModel();
        $identityModel->insert(new UserIdentity([
            'user_id' => $userId,
            'type'    => 'email_password',
            'name'    => 'feature.case@example.com',
            'secret'  => 'secret',
        ]));

        $found = $identityModel->findByEmail('FEATURE.CASE@EXAMPLE.COM');
        $this->assertNotNull($found);
        $this->assertSame($userId, (int) $found->user_id);
    }

    public function testEmailLookupIsExactWhenFeatureIsDisabled(): void
    {
        $config = config('Auth');
        $original = $config->features;
        $config->features['case_insensitive_emails']['enabled'] = false;

        try {
            $auth = auth();

            $user = new User(['username' => 'feature_exact_user', 'active' => 1, 'status' => 'active']);
            $userId = (int) $auth->getUserModel()->insert($user);

            $identityModel = $auth->getUserIdentityModel();
            $identityModel->insert(new UserIdentity([
                'user_id' => $userId,
                'type'    => 'email_password',
                'name'    => 'Mixed.Case@Example.com',
                'secret'  => 'secret',
            ]));

            $this->assertNotNull($identityModel->findByEmail('Mixed.Case@Example.com'));
            $this->assertNull($identityModel->findByEmail('mixed.case@example.com'));
        } finally {
            $config->features = $original;
        }
    }
}
