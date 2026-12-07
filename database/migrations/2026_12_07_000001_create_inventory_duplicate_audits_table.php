<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateInventoryDuplicateAuditsTable extends Migration
{
    public function up()
    {
        Schema::create('inventory_duplicate_audits', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('actor_id', 191);
            $table->unsignedBigInteger('main_id');
            $table->unsignedBigInteger('source_id');
            $table->string('action', 64);
            $table->longText('before_snapshot');
            $table->timestamp('created_at');
        });
    }

    public function down()
    {
        Schema::dropIfExists('inventory_duplicate_audits');
    }
}
