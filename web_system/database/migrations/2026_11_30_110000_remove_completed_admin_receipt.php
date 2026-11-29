<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        $key = (string) config('app.key');
        $key = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        if (! app()->environment('production') || config('app.url') !== 'https://dualpath.bsit4bdevs.tech'
            || ! is_string($key) || ! hash_equals('825211b20ddf5689222de4dc12de29a7685f1e62686279f9574514e04fe6e0e8', hash('sha256', $key))) {
            return;
        }

        // The owner already retrieved and verified this encrypted credential file.
        // Only this exact batch artifact is removed; users and logs remain intact.
        $path = 'provisioning/admin-accounts-95591311-eb8d-40ed-b6d4-4f076105db56.json';
        $disk = Storage::disk('public');
        if ($disk->exists($path) && ! $disk->delete($path)) {
            throw new RuntimeException('Completed admin receipt cleanup failed.');
        }
    }

    public function down(): void
    {
        // Do not republish credentials or remove administrator accounts.
    }
};
