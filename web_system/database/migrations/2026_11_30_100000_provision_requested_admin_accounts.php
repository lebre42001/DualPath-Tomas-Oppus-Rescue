<?php

use App\Services\DeploymentAdminProvisioner;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // This manifest contains public identities, a target fingerprint and a
        // recipient PUBLIC key only. Passwords are generated on the server.
        $manifest = json_decode(
            file_get_contents(database_path('provisioning/admin-batch-20261130.json')),
            true,
            32,
            JSON_THROW_ON_ERROR,
        );

        app(DeploymentAdminProvisioner::class)->provision($manifest);
    }

    public function down(): void
    {
        // Administrator accounts and their audit history survive rollback.
    }
};
