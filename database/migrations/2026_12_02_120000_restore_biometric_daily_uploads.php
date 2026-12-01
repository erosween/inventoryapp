<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('surya_transaction_staging', function (Blueprint $table) {
            $table->string('row_key')->after('id_outlet');
            $table->dropUnique(['upload_id', 'id_outlet']);
            $table->unique(['upload_id', 'row_key']);
        });

        Schema::table('surya_biometrik', fn (Blueprint $table) => $table->dropUnique('surya_biometrik_id_outlet_unique'));
        Schema::table('surya_trx_cvm', fn (Blueprint $table) => $table->dropUnique('surya_trx_cvm_id_outlet_unique'));
    }

    public function down(): void
    {
        throw new RuntimeException('Rollback disabled to protect uploaded transaction history.');
    }
};
