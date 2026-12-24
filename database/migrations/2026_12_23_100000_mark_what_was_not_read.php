<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scanner_files', function (Blueprint $table): void {
            // Too large, broken, locked or too slow: something in it was not read.
            $table->boolean('part')->default(false);
        });
        Schema::table('scanner_fine', function (Blueprint $table): void {
            // The server, or 0 for all: an index does not see two empty places as the same.
            $table->unsignedInteger('place')->default(0);
        });
        DB::table('scanner_fine')->whereNotNull('server_id')->update(['place' => DB::raw('server_id')]);
        $first = DB::table('scanner_fine')->selectRaw('min(id) as id')->groupBy('sum', 'rule', 'place')->pluck('id');
        DB::table('scanner_fine')->whereNotIn('id', $first)->delete();
        Schema::table('scanner_fine', fn (Blueprint $table) => $table->unique(['sum', 'rule', 'place'], 'scanner_fine_once'));
    }

    public function down(): void
    {
        Schema::table('scanner_fine', function (Blueprint $table): void {
            $table->dropUnique('scanner_fine_once');
            $table->dropColumn('place');
        });
        Schema::table('scanner_files', fn (Blueprint $table) => $table->dropColumn('part'));
    }
};
