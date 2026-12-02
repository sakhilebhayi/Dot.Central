<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** EA-4 (E-04): each person's own choice of alert email: critical (default), warning or off. */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('alert_email', 12)->default('critical')->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('alert_email');
        });
    }
};
