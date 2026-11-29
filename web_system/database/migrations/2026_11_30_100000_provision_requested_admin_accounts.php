<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // The owner's requested one-time batch has completed and was verified.
        // Keep its migration record; fresh installations create no default admins.
    }

    public function down(): void
    {
        // Administrator accounts and their audit history survive rollback.
    }
};
