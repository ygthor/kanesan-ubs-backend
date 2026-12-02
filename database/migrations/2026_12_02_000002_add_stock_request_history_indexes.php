<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_requests', function (Blueprint $table) {
            $table->index(['user_id', 'created_at', 'id'], 'stock_requests_user_history_idx');
            $table->index(['user_id', 'status'], 'stock_requests_user_status_idx');
        });
    }

    public function down(): void
    {
        // InnoDB may replace the implicit foreign-key index with a new composite index.
        if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
            && !Schema::hasIndex('stock_requests', ['user_id'])) {
            Schema::table('stock_requests', function (Blueprint $table) {
                $table->index('user_id', 'stock_requests_user_id_foreign');
            });
        }

        Schema::table('stock_requests', function (Blueprint $table) {
            $table->dropIndex('stock_requests_user_history_idx');
            $table->dropIndex('stock_requests_user_status_idx');
        });
    }
};
