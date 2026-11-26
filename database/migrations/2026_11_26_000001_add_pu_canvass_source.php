<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PU canvass lists (App\Services\PuCanvassImporter): voters onboarded from
 * the campaign's polling unit lists, not registered in the field. They carry
 * their source, and no support level (the lists don't record one). Wards and
 * polling units keep INEC's numbering from those lists ("09-01", "09-01-001").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voters', function (Blueprint $table) {
            $table->string('source', 20)->default('field')->index();
            $table->string('support_level', 20)->nullable()->change();
        });
        Schema::table('wards', function (Blueprint $table) {
            $table->string('inec_code', 5)->nullable()->index();
        });
        Schema::table('polling_units', function (Blueprint $table) {
            $table->string('inec_code', 9)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('polling_units', function (Blueprint $table) {
            $table->dropIndex(['inec_code']);
            $table->dropColumn('inec_code');
        });
        Schema::table('wards', function (Blueprint $table) {
            $table->dropIndex(['inec_code']);
            $table->dropColumn('inec_code');
        });
        Schema::table('voters', function (Blueprint $table) {
            $table->dropIndex(['source']);
            $table->dropColumn('source');
        });
    }
};
