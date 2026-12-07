<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Remove the SaaS licensing table. This application is an internal
     * HRIS for Indorep Internet Cafe & Gaming Spaces and does not use
     * license keys or feature gating.
     */
    public function up(): void
    {
        Schema::dropIfExists('licenses');
    }

    public function down(): void
    {
        // Intentionally not reversible: the licensing subsystem was removed.
    }
};
