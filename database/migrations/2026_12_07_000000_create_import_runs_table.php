<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Riwayat upload Excel dari website: siapa mengunggah file apa ke modul
     * mana, hasilnya, jumlah baris (bila importer menyediakannya), dan durasi.
     * Tabel ini hanya catatan; data operasional tidak bergantung padanya.
     */
    public function up(): void
    {
        Schema::create('import_runs', function (Blueprint $table) {
            $table->id();
            $table->string('module', 100);
            $table->string('file_name');
            $table->unsignedBigInteger('file_size')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name')->nullable();
            $table->string('status', 20)->default('running')->index();
            $table->unsignedInteger('rows_processed')->nullable();
            $table->unsignedInteger('rows_skipped')->nullable();
            $table->string('summary', 500)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->index();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();
            $table->index(['module', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_runs');
    }
};
