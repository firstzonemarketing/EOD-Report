<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_records', function (Blueprint $table) {
            $table->id();
            $table->string('module', 20);
            $table->string('external_id', 36);
            $table->string('owner', 36)->nullable();
            $table->string('parent_id', 36)->nullable();
            $table->string('project_id', 36)->nullable();
            $table->date('record_date')->nullable();
            $table->string('status', 40)->nullable();
            $table->string('unique_key')->nullable();
            $table->json('payload');
            $table->timestamps();
            $table->unique(['module', 'external_id']);
            $table->unique(['module', 'unique_key']);
            $table->index(['module', 'owner', 'record_date']);
            $table->index(['module', 'parent_id']);
            $table->index(['module', 'project_id']);
        });
        Schema::create('project_assignments', function (Blueprint $table) {
            $table->foreignId('project_record_id')->constrained('portal_records')->cascadeOnDelete();
            $table->string('employee_id', 36);
            $table->primary(['project_record_id', 'employee_id']);
            $table->index('employee_id');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('employee_id', 36)->nullable()->unique();
        });
        Schema::create('portal_write_lock', fn (Blueprint $table) => $table->id());
        DB::table('portal_write_lock')->insert(['id' => 1]);
        Schema::create('portal_files', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('portal_record_id')->constrained()->restrictOnDelete();
            $table->string('path');
            $table->string('name');
            $table->string('mime');
            $table->unsignedBigInteger('size');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_files');
        Schema::dropIfExists('portal_write_lock');
        Schema::table('users', fn (Blueprint $table) => $table->dropUnique(['employee_id']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('employee_id'));
        Schema::dropIfExists('project_assignments');
        Schema::dropIfExists('portal_records');
    }
};
