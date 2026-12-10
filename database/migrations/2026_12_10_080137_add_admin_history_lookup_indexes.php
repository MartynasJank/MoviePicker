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
        Schema::table('tmdb_request_logs', function (Blueprint $table) {
            $table->index(['visitor_hash', 'created_at'], 'tmdb_logs_visitor_created_index')->lock('none');
        });
        Schema::table('page_views', function (Blueprint $table) {
            $table->index(['user_id', 'created_at'], 'page_views_user_created_index')->lock('none');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tmdb_request_logs', function (Blueprint $table) {
            $table->dropIndex('tmdb_logs_visitor_created_index');
        });
        Schema::table('page_views', function (Blueprint $table) {
            $table->dropIndex('page_views_user_created_index');
        });
    }
};
