<?php

namespace App\Services;

use App\Models\AdminActivity;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class DeploymentAdminProvisioner
{
    private const PROTOCOL = 'aksyres-admin-batch-v1';

    private const TARGET_URL = 'https://dualpath.bsit4bdevs.tech';

    private const ALGORITHM = 'RSA-OAEP+AES-256-GCM';

    public function provision(array $manifest): array
    {
        $key = (string) config('app.key');
        $key = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        $fingerprint = $manifest['target_key_fingerprint'] ?? null;
        if (! app()->environment('production') || config('app.url') !== self::TARGET_URL
            || ($manifest['target_url'] ?? null) !== self::TARGET_URL || ! is_string($key)
            || strlen($key) !== 32 || ! is_string($fingerprint)
            || ! hash_equals(hash('sha256', $key), $fingerprint)) {
            return ['status' => 'skipped', 'count' => 0, 'receipt_path' => null];
        }

        try {
            [$batchId, $accounts, $recipient, $identity] = $this->validateManifest($manifest);
            foreach (['users', 'responder_profiles', 'admin_activities'] as $table) {
                if (! Schema::hasTable($table)) {
                    throw new RuntimeException;
                }
            }
            $emails = array_column($accounts, 'email');
            $entryKey = 'deployment-admin-batch:'.$batchId;
            $result = DB::transaction(function () use ($batchId, $accounts, $recipient, $identity, $emails, $entryKey): array {
                $marker = AdminActivity::query()->where('entry_key', $entryKey)->lockForUpdate()->first();
                $existing = User::query()->whereIn('email', $emails)->lockForUpdate()->get()
                    ->keyBy(static fn (User $user): string => strtolower($user->email));
                if ($marker !== null) {
                    $context = $marker->context ?? [];
                    $ids = $context['user_ids'] ?? null;
                    if ($marker->action !== 'deployment_admin_accounts_created'
                        || ($context['protocol'] ?? null) !== self::PROTOCOL
                        || ($context['batch_id'] ?? null) !== $batchId
                        || ($context['target_url'] ?? null) !== self::TARGET_URL
                        || ($context['identity_fingerprint'] ?? null) !== $identity
                        || ! is_array($ids) || ! array_is_list($ids) || count($ids) !== 5
                        || count(array_unique($ids, SORT_REGULAR)) !== 5 || $existing->count() !== 5) {
                        throw new RuntimeException;
                    }
                    foreach ($accounts as $index => $account) {
                        $user = $existing->get($account['email']);
                        if (! is_int($ids[$index]) || $ids[$index] < 1 || ! $user || $user->id !== $ids[$index]) {
                            throw new RuntimeException;
                        }
                    }
                    $envelope = $context['encrypted_receipt'] ?? null;
                    $this->validateEnvelope($envelope, $batchId);

                    return ['status' => 'already_created', 'envelope' => $envelope];
                }

                if ($existing->isNotEmpty() || ! User::query()->where('is_admin', true)->where('role', 'admin')
                    ->whereNull('blocked_at')->lockForUpdate()->first()) {
                    throw new RuntimeException;
                }
                $credentials = [];
                $ids = [];
                foreach ($accounts as $account) {
                    $password = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                    $user = User::query()->create([
                        ...$account, 'password' => Hash::make($password), 'is_admin' => true, 'role' => 'admin',
                    ]);
                    $user->responderProfile()->create([
                        'phone' => null, 'assigned_station' => 'MDRRMO office',
                        'emergency_contact_name' => null, 'emergency_contact_phone' => null,
                        'connectivity_mode' => 'auto_select',
                        'notification_profile' => 'critical_alerts,push_notifications,sms_backup',
                    ]);
                    $credentials[] = [...$account, 'password' => $password];
                    $ids[] = (int) $user->id;
                }
                $envelope = $this->encryptReceipt($batchId, $credentials, $recipient);
                AdminActivity::query()->create([
                    'entry_key' => $entryKey, 'actor_reference' => null, 'actor_name' => 'Deployment automation',
                    'category' => 'system', 'action' => 'deployment_admin_accounts_created',
                    'label' => 'Created five admin accounts',
                    'summary' => 'Created five administrator accounts through the authorized deployment batch. Credentials are stored only in a receipt encrypted for the owner.',
                    'target_label' => 'Admin accounts', 'source' => 'system', 'occurred_at' => now(),
                    'context' => [
                        'protocol' => self::PROTOCOL, 'batch_id' => $batchId, 'target_url' => self::TARGET_URL,
                        'identity_fingerprint' => $identity, 'user_ids' => $ids, 'encrypted_receipt' => $envelope,
                    ],
                ]);

                return ['status' => 'created', 'envelope' => $envelope];
            }, 3);
        } catch (Throwable) {
            // SQL/framework exceptions may include private values: no chaining.
            throw new RuntimeException('Deployment admin provisioning failed.');
        }

        $path = 'provisioning/admin-accounts-'.$batchId.'.json';
        try {
            if (! Storage::disk('public')->put($path, json_encode($result['envelope'], JSON_THROW_ON_ERROR))) {
                throw new RuntimeException;
            }
        } catch (Throwable) {
            // The committed marker retains the same encrypted receipt for retry.
            throw new RuntimeException('Deployment admin receipt publication failed.');
        }

        return ['status' => $result['status'], 'count' => 5, 'receipt_path' => $path];
    }

    private function validateManifest(array $manifest): array
    {
        $batchId = $manifest['batch_id'] ?? null;
        $raw = $manifest['accounts'] ?? null;
        $pem = $manifest['recipient_public_key'] ?? null;
        if (($manifest['protocol'] ?? null) !== self::PROTOCOL || ! is_string($batchId)
            || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $batchId)
            || ! is_array($raw) || ! array_is_list($raw) || count($raw) !== 5 || ! is_string($pem)) {
            throw new RuntimeException;
        }
        $recipient = @openssl_pkey_get_public($pem);
        $details = $recipient ? @openssl_pkey_get_details($recipient) : false;
        if (! is_array($details) || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 3072) {
            throw new RuntimeException;
        }
        $expected = array_map(static fn (int $number): string => 'admin'.$number.'@aksyres.local', range(1, 5));
        $byEmail = [];
        $names = [];
        foreach ($raw as $account) {
            if (! is_array($account) || ! is_string($account['name'] ?? null) || ! is_string($account['email'] ?? null)
                || array_diff(array_keys($account), ['name', 'email']) !== []) {
                throw new RuntimeException;
            }
            $name = trim($account['name']);
            $email = strtolower(trim($account['email']));
            $normalizedName = mb_strtolower($name);
            if ($name === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name)
                || ! in_array($email, $expected, true) || isset($byEmail[$email]) || isset($names[$normalizedName])) {
                throw new RuntimeException;
            }
            $names[$normalizedName] = true;
            $byEmail[$email] = compact('name', 'email');
        }
        $accounts = array_map(static fn (string $email): array => $byEmail[$email], $expected);
        $identity = hash('sha256', json_encode([
            'protocol' => self::PROTOCOL, 'batch_id' => $batchId, 'target_url' => self::TARGET_URL,
            'recipient_fingerprint' => hash('sha256', $details['key']), 'accounts' => $accounts,
        ], JSON_THROW_ON_ERROR));

        return [$batchId, $accounts, $recipient, $identity];
    }

    private function encryptReceipt(string $batchId, array $accounts, \OpenSSLAsymmetricKey $recipient): array
    {
        $plaintext = json_encode([
            'protocol' => self::PROTOCOL, 'batch_id' => $batchId, 'target_url' => self::TARGET_URL, 'accounts' => $accounts,
        ], JSON_THROW_ON_ERROR);
        $aesKey = random_bytes(32);
        $nonce = random_bytes(12);
        $tag = '';
        $aad = implode("\n", [self::PROTOCOL, $batchId, self::TARGET_URL]);
        $ciphertext = @openssl_encrypt($plaintext, 'aes-256-gcm', $aesKey, OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16);
        $wrapped = '';
        if (! is_string($ciphertext) || strlen($tag) !== 16
            || ! @openssl_public_encrypt($aesKey, $wrapped, $recipient, OPENSSL_PKCS1_OAEP_PADDING)) {
            throw new RuntimeException;
        }

        return [
            'protocol' => self::PROTOCOL, 'batch_id' => $batchId, 'target_url' => self::TARGET_URL,
            'algorithm' => self::ALGORITHM, 'wrapped_key' => base64_encode($wrapped),
            'nonce' => base64_encode($nonce), 'tag' => base64_encode($tag), 'ciphertext' => base64_encode($ciphertext),
        ];
    }

    private function validateEnvelope(mixed $envelope, string $batchId): void
    {
        if (! is_array($envelope) || ($envelope['protocol'] ?? null) !== self::PROTOCOL
            || ($envelope['batch_id'] ?? null) !== $batchId || ($envelope['target_url'] ?? null) !== self::TARGET_URL
            || ($envelope['algorithm'] ?? null) !== self::ALGORITHM
            || array_diff(array_keys($envelope), ['protocol', 'batch_id', 'target_url', 'algorithm', 'wrapped_key', 'nonce', 'tag', 'ciphertext']) !== []) {
            throw new RuntimeException;
        }
        foreach (['wrapped_key' => null, 'nonce' => 12, 'tag' => 16, 'ciphertext' => null] as $field => $length) {
            $value = $envelope[$field] ?? null;
            $decoded = is_string($value) ? base64_decode($value, true) : false;
            if (! is_string($decoded) || $decoded === '' || ($length !== null && strlen($decoded) !== $length)) {
                throw new RuntimeException;
            }
        }
    }
}
