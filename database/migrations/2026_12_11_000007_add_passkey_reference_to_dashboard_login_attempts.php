<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dashboard_login_attempts', function (Blueprint $table) {
            // Preserve the verified reference on deletion so old proof fails;
            // null-on-delete would turn passkey proof into password proof.
            $table->unsignedBigInteger('passkey_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dashboard_login_attempts', function (Blueprint $table) {
            $table->dropColumn('passkey_id');
        });
    }
};
