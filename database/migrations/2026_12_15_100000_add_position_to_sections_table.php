<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each station now belongs to one position's training content (Crew
     * Member, Crew Leader or Assistant Manager). Its categories, items,
     * media and quiz follow it, so they need no column of their own.
     *
     * Everything built before this existed becomes Crew Member content — the
     * value is hard-coded (not read from the Position enum) so this migration
     * never changes meaning. The checks make it safe to run again if a
     * previous attempt stopped partway (MySQL can't roll schema changes back).
     */
    public function up(): void
    {
        if (! Schema::hasColumn('sections', 'position')) {
            Schema::table('sections', function (Blueprint $table): void {
                $table->string('position')->default('Crew Member')->after('title');
            });
        }

        if (! Schema::hasIndex('sections', ['position', 'order'])) {
            Schema::table('sections', function (Blueprint $table): void {
                $table->index(['position', 'order']);
            });
        }
    }

    public function down(): void
    {
        Schema::table('sections', function (Blueprint $table): void {
            $table->dropIndex(['position', 'order']);
        });

        Schema::table('sections', function (Blueprint $table): void {
            $table->dropColumn('position');
        });
    }
};
