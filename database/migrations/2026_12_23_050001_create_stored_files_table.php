<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Secure files (program expansion, shared by Library and Group messaging): one row per uploaded file. The bytes
 * live on the private disk (quarantine first, then the clean area once the virus scan passes); the row keeps what
 * was sniffed from them and the scan's verdict. Additive: down() drops only this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stored_files', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->string('module', 40);
            $table->string('original_name', 255);
            $table->string('mime', 150);
            $table->string('extension', 20);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->string('status', 20)->default('pending_scan'); // pending_scan | clean | infected | failed
            $table->timestamp('scanned_at')->nullable();
            $table->string('scan_result', 190)->nullable(); // the scanner's short verdict, never the file's content
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->string('disk', 40);
            $table->string('path', 500);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'module']);
            $table->index(['status', 'created_at']);
            $table->index('sha256');
            $table->index('uploaded_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stored_files');
    }
};
