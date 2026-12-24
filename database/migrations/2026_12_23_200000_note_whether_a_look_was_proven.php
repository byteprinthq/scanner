<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The program on the node recognised our test archive and read everything it was given.
        Schema::table('scanner_looks', fn (Blueprint $table) => $table->boolean('proven')->default(false));
    }

    public function down(): void
    {
        Schema::table('scanner_looks', fn (Blueprint $table) => $table->dropColumn('proven'));
    }
};
