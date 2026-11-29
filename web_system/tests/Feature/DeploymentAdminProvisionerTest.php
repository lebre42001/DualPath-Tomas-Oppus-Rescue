<?php

namespace Tests\Feature;

use App\Models\AdminActivity;
use App\Models\User;
use App\Services\DeploymentAdminProvisioner;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Mockery;
use OpenSSLAsymmetricKey;
use RuntimeException;
use Tests\TestCase;

class DeploymentAdminProvisionerTest extends TestCase
{
    use RefreshDatabase;

    private const TARGET_URL = 'https://dualpath.bsit4bdevs.tech';

    private const BATCH_ID = '75fb1b56-c6c1-4acc-986c-a46f24570f09';

    /** @var array{private: OpenSSLAsymmetricKey, public: string}|null */
    private static ?array $recipient = null;

    private array $manifest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('public');

        // All keys in this test are newly generated fixtures, never deployment keys.
        $appKey = random_bytes(32);
        config(['app.key' => 'base64:'.base64_encode($appKey), 'app.url' => self::TARGET_URL]);
        $this->app->instance('env', 'production');
        $recipient = $this->recipient();
        $this->manifest = [
            'protocol' => 'aksyres-admin-batch-v1', 'batch_id' => self::BATCH_ID,
            'target_url' => self::TARGET_URL, 'target_key_fingerprint' => hash('sha256', $appKey),
            'recipient_public_key' => $recipient['public'],
            'accounts' => array_map(static fn (int $number): array => [
                'name' => 'Deployment test administrator '.$number,
                'email' => 'admin'.$number.'@aksyres.local',
            ], range(1, 5)),
        ];
        User::factory()->create(['name' => 'Existing owner', 'email' => 'owner@aksyres.local',
            'role' => 'admin', 'is_admin' => true]);
    }

    public function test_other_environments_hosts_and_application_keys_cannot_create_accounts(): void
    {
        $expectedKey = config('app.key');
        $cases = [
            ['environment' => 'testing'],
            ['url' => 'http://localhost'],
            ['manifest_url' => 'https://another-host.example'],
            ['key' => 'base64:'.base64_encode(random_bytes(32))],
            ['key' => 'base64:not-valid-base64'],
        ];

        foreach ($cases as $case) {
            $this->app->instance('env', $case['environment'] ?? 'production');
            config(['app.url' => $case['url'] ?? self::TARGET_URL, 'app.key' => $case['key'] ?? $expectedKey]);
            $manifest = $this->manifest;
            $manifest['target_url'] = $case['manifest_url'] ?? self::TARGET_URL;

            $this->assertSame(['status' => 'skipped', 'count' => 0, 'receipt_path' => null],
                app(DeploymentAdminProvisioner::class)->provision($manifest));
            $this->assertDatabaseCount('users', 1);
            $this->assertDatabaseCount('responder_profiles', 0);
            $this->assertDatabaseCount('admin_activities', 0);
            $this->assertSame([], Storage::disk('public')->allFiles());
        }
    }

    public function test_five_administrators_receive_profiles_encrypted_credentials_and_normal_admin_access(): void
    {
        $result = app(DeploymentAdminProvisioner::class)->provision($this->manifest);
        $this->assertSame('created', $result['status']);
        $this->assertSame(5, $result['count']);
        $this->assertDatabaseCount('users', 6);
        $this->assertDatabaseCount('responder_profiles', 5);
        $this->assertDatabaseCount('admin_activities', 1);

        $ciphertext = Storage::disk('public')->get($result['receipt_path']);
        $envelope = json_decode($ciphertext, true, 512, JSON_THROW_ON_ERROR);
        $receipt = $this->decryptReceipt($envelope);
        $this->assertSame('aksyres-admin-batch-v1', $receipt['protocol']);
        $this->assertSame(self::BATCH_ID, $receipt['batch_id']);
        $this->assertSame(self::TARGET_URL, $receipt['target_url']);
        $this->assertCount(5, $receipt['accounts']);
        $this->assertCount(5, array_unique(array_column($receipt['accounts'], 'password')));
        $marker = AdminActivity::query()->sole();
        $this->assertSame('deployment-admin-batch:'.self::BATCH_ID, $marker->entry_key);
        $this->assertSame('deployment_admin_accounts_created', $marker->action);
        $this->assertSame($envelope, $marker->context['encrypted_receipt']);

        foreach ($receipt['accounts'] as $account) {
            $user = User::query()->where('email', $account['email'])->sole();
            $this->assertTrue($user->is_admin);
            $this->assertSame('admin', $user->role);
            $this->assertSame('MDRRMO office', $user->responderProfile->assigned_station);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $account['password']);
            $this->assertTrue(Hash::check($account['password'], $user->getRawOriginal('password')));
            $this->assertStringNotContainsString($account['password'], $ciphertext);
            $this->assertStringNotContainsString($user->getRawOriginal('password'), $ciphertext);
        }

        // Exercise the real authorization flow using one of the new credentials.
        $this->app->instance('env', 'testing');
        $account = $receipt['accounts'][0];
        $this->post('/admin/login', ['identity' => $account['email'], 'password' => $account['password']])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs(User::query()->where('email', $account['email'])->sole());
        $this->get('/admin/dashboard')->assertOk();
    }

    public function test_a_colliding_existing_email_rolls_back_the_whole_batch_without_promoting_or_resetting_it(): void
    {
        $civilian = User::factory()->create(['email' => 'admin3@aksyres.local', 'role' => 'civilian', 'is_admin' => false]);
        $passwordHash = $civilian->getRawOriginal('password');

        try {
            app(DeploymentAdminProvisioner::class)->provision($this->manifest);
            $this->fail('An existing unrelated account must block provisioning.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Deployment admin provisioning failed.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('responder_profiles', 0);
        $this->assertDatabaseCount('admin_activities', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertFalse($civilian->fresh()->is_admin);
        $this->assertSame('civilian', $civilian->fresh()->role);
        $this->assertSame($passwordHash, $civilian->fresh()->getRawOriginal('password'));
    }

    public function test_repeated_batch_keeps_changed_passwords_and_republishes_the_identical_encrypted_receipt(): void
    {
        $provisioner = app(DeploymentAdminProvisioner::class);
        $first = $provisioner->provision($this->manifest);
        $ciphertext = Storage::disk('public')->get($first['receipt_path']);
        $user = User::query()->where('email', 'admin1@aksyres.local')->sole();
        $newPassword = bin2hex(random_bytes(24));
        $user->update(['password' => $newPassword, 'name' => 'Officer renamed after deployment']);
        $newHash = $user->fresh()->getRawOriginal('password');
        Storage::disk('public')->delete($first['receipt_path']);

        $again = $provisioner->provision($this->manifest);

        $this->assertSame('already_created', $again['status']);
        $this->assertSame($first['receipt_path'], $again['receipt_path']);
        $this->assertSame($ciphertext, Storage::disk('public')->get($again['receipt_path']));
        $this->assertSame($newHash, $user->fresh()->getRawOriginal('password'));
        $this->assertTrue(Hash::check($newPassword, $user->fresh()->getRawOriginal('password')));
        $this->assertSame('Officer renamed after deployment', $user->fresh()->name);
        $this->assertDatabaseCount('users', 6);
        $this->assertDatabaseCount('responder_profiles', 5);
        $this->assertDatabaseCount('admin_activities', 1);
    }

    public function test_receipt_publication_failure_can_retry_without_resetting_the_committed_accounts(): void
    {
        $manager = Storage::getFacadeRoot();
        $publicDisk = Storage::disk('public');
        $failedDisk = Mockery::mock(FilesystemAdapter::class);
        $failedDisk->shouldReceive('put')->once()->andReturn(false);
        Storage::shouldReceive('disk')->once()->with('public')->andReturn($failedDisk);

        try {
            app(DeploymentAdminProvisioner::class)->provision($this->manifest);
            $this->fail('The failed publication must be reported.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Deployment admin receipt publication failed.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        } finally {
            Storage::swap($manager);
        }

        $this->assertDatabaseCount('users', 6);
        $this->assertDatabaseCount('admin_activities', 1);
        $this->assertSame([], $publicDisk->allFiles());
        $hashes = User::query()->orderBy('id')->pluck('password', 'id')->all();
        $envelope = AdminActivity::query()->sole()->context['encrypted_receipt'];

        $retry = app(DeploymentAdminProvisioner::class)->provision($this->manifest);

        $this->assertSame('already_created', $retry['status']);
        $this->assertSame($hashes, User::query()->orderBy('id')->pluck('password', 'id')->all());
        $this->assertSame($envelope, json_decode(Storage::disk('public')->get($retry['receipt_path']), true, 512, JSON_THROW_ON_ERROR));
        $this->assertCount(5, $this->decryptReceipt($envelope)['accounts']);
        $this->assertDatabaseCount('responder_profiles', 5);
        $this->assertDatabaseCount('admin_activities', 1);
    }

    /** @return array{private: OpenSSLAsymmetricKey, public: string} */
    private function recipient(): array
    {
        if (self::$recipient !== null) {
            return self::$recipient;
        }

        // Windows OpenSSL may lack a default config; this contains no key material.
        $configuration = tempnam(sys_get_temp_dir(), 'aksyres-test-openssl-');
        $this->assertIsString($configuration);
        file_put_contents($configuration, "[req]\ndistinguished_name = req_dn\n[req_dn]\n");
        try {
            $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA,
                'private_key_bits' => 3072, 'config' => $configuration]);
        } finally {
            unlink($configuration);
        }
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $private);
        $details = openssl_pkey_get_details($private);
        $this->assertIsArray($details);

        return self::$recipient = ['private' => $private, 'public' => $details['key']];
    }

    private function decryptReceipt(array $envelope): array
    {
        $this->assertSame('RSA-OAEP+AES-256-GCM', $envelope['algorithm']);
        $key = '';
        $this->assertTrue(openssl_private_decrypt(base64_decode($envelope['wrapped_key'], true), $key,
            $this->recipient()['private'], OPENSSL_PKCS1_OAEP_PADDING));
        $this->assertSame(32, strlen($key));
        $aad = implode("\n", [$envelope['protocol'], $envelope['batch_id'], $envelope['target_url']]);
        $plaintext = openssl_decrypt(base64_decode($envelope['ciphertext'], true), 'aes-256-gcm', $key,
            OPENSSL_RAW_DATA, base64_decode($envelope['nonce'], true), base64_decode($envelope['tag'], true), $aad);
        $this->assertIsString($plaintext);

        return json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
    }
}
