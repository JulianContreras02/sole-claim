<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
return new class extends Migration {
    public function up(): void
    {
        Schema::create('source', function (Blueprint $t): void { $t->id(); $t->string('unit_key', 64)->unique(); $t->string('partition_key', 64); });
        Schema::create('units', function (Blueprint $t): void {
            $t->id(); $t->string('unit_key', 64)->unique(); $t->string('partition_key', 64); $t->string('status', 20)->default('pending');
            $t->string('outcome', 80)->nullable(); $t->unsignedInteger('attempts')->default(0);
            $t->string('last_run', 64)->nullable(); $t->string('done_by', 64)->nullable(); $t->string('job_ref', 64)->nullable();
            $t->double('changed_at')->default(0); $t->index(['partition_key', 'status', 'attempts', 'id']);
        });
        Schema::create('effects', function (Blueprint $t): void { $t->id(); $t->string('unit_key', 64); $t->string('run', 64); }); // no UNIQUE on purpose: a double effect must be visible
        Schema::create('p_locks', function (Blueprint $t): void { $t->string('name', 191)->primary(); $t->string('owner', 64)->nullable(); $t->double('expires_at')->nullable(); });
        (new Symfony\Component\Lock\Store\PdoStore(DB::connection()->getPdo()))->createTable();
    }
};
