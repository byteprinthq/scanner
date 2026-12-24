<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One line for each server that was ever looked at, or is to be.
        Schema::create('scanner_servers', function (Blueprint $table): void {
            $table->unsignedInteger('server_id')->primary();
            $table->timestamp('due_at')->nullable()->index();
            $table->string('due_why', 10)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('whole_at')->nullable();
            // Since when it works at its limit while nobody plays.
            $table->timestamp('busy_since')->nullable();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
        Schema::create('scanner_looks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('node_id')->index();
            $table->unsignedInteger('user_id')->nullable();
            $table->string('why', 10);
            $table->boolean('whole');
            $table->string('status', 10)->index();
            $table->string('step', 10);
            $table->string('job', 40)->nullable();
            $table->unsignedSmallInteger('tries')->default(0);
            $table->unsignedInteger('files')->default(0);
            $table->unsignedInteger('done')->default(0);
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('left_out')->default(0);
            $table->unsignedInteger('fresh')->default(0);
            $table->boolean('clamav')->default(false);
            $table->boolean('early')->default(false);
            $table->string('problem', 40)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('touched_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('created_at')->index();
            $table->index(['server_id', 'id']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
        // What the files of a server were like when they were last looked at.
        Schema::create('scanner_files', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->char('mark', 32);
            $table->text('path');
            $table->unsignedBigInteger('size');
            $table->bigInteger('modified');
            $table->char('rules', 8)->default('');
            $table->char('md5', 32)->nullable();
            $table->char('sha1', 40)->nullable()->index();
            $table->char('sha256', 64)->nullable();
            // The look that has it or had it last, and whether that look still has to read it.
            $table->unsignedBigInteger('look_id')->nullable();
            $table->boolean('open')->default(false);
            $table->unique(['server_id', 'mark']);
            $table->index(['look_id', 'open']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
        Schema::create('scanner_finds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            // Path and rule. Not unique on purpose: what was put aside stays in the list when the file comes again.
            $table->char('mark', 32);
            $table->text('path')->nullable();
            $table->text('inside')->nullable();
            $table->unsignedInteger('places')->default(1);
            $table->string('rule', 48);
            $table->string('level', 8);
            $table->string('name', 200)->nullable();
            $table->string('proof', 400)->nullable();
            $table->char('sum', 40)->nullable()->index();
            $table->string('state', 10)->default('open');
            $table->string('away_id', 40)->nullable();
            $table->unsignedBigInteger('look_id')->nullable();
            $table->unsignedInteger('user_id')->nullable();
            $table->timestamp('told_at')->nullable();
            $table->timestamp('first_at');
            $table->timestamp('last_at');
            $table->timestamp('done_at')->nullable();
            $table->index(['server_id', 'state']);
            $table->index(['state', 'level']);
            $table->index(['server_id', 'mark']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
        // Marked as harmless: exactly these bytes and this rule, on one server or on all.
        Schema::create('scanner_fine', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id')->nullable();
            $table->char('sum', 40);
            $table->string('rule', 48);
            $table->text('path')->nullable();
            $table->unsignedInteger('user_id')->nullable();
            $table->timestamp('created_at');
            $table->index(['sum', 'rule']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
        Schema::create('scanner_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->boolean('on')->default(true);
            $table->string('level', 8);
            $table->json('files');
            $table->json('words');
            $table->boolean('every')->default(false);
            $table->string('pattern', 500)->nullable();
            $table->string('text', 500);
            $table->timestamps();
        });
        Schema::create('scanner_lists', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80);
            $table->string('about', 300)->nullable();
            $table->text('address')->nullable();
            $table->boolean('on')->default(true);
            $table->unsignedInteger('sums')->default(0);
            $table->string('problem', 200)->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('scanner_sums', function (Blueprint $table): void {
            $table->unsignedBigInteger('list_id');
            $table->string('sum', 64);
            $table->primary(['sum', 'list_id']);
            $table->foreign('list_id')->references('id')->on('scanner_lists')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['sums', 'lists', 'rules', 'fine', 'finds', 'files', 'looks', 'servers'] as $name) {
            Schema::dropIfExists("scanner_$name");
        }
    }
};
