<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            if (!Schema::hasColumn('packages', 'quota_upload')) {
                $table->string('quota_upload')->nullable()->after('speed_download');
            }
            if (!Schema::hasColumn('packages', 'quota_download')) {
                $table->string('quota_download')->nullable()->after('quota_upload');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            if (Schema::hasColumn('packages', 'quota_upload')) {
                $table->dropColumn('quota_upload');
            }
            if (Schema::hasColumn('packages', 'quota_download')) {
                $table->dropColumn('quota_download');
            }
        });
    }
};
