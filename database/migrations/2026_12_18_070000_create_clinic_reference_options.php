<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('clinic_reference_options', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 24);
            $table->string('slug', 64);
            $table->string('value', 180);
            $table->string('name', 180);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->unique(['kind', 'slug']);
            $table->unique(['kind', 'value']);
        });
        foreach ([
            'country' => ['th' => 'ไทย'],
            'clinic_type' => [
                'beauty' => 'คลินิกความงาม', 'dermatology' => 'คลินิกผิวหนัง',
                'surgery' => 'คลินิกศัลยกรรม', 'dental' => 'คลินิกทันตกรรม',
                'wellness' => 'สปา & เวลเนส',
            ],
        ] as $kind => $values) {
            $order = 0;
            foreach ($values as $slug => $value) {
                DB::table('clinic_reference_options')->insert([
                    'kind' => $kind, 'slug' => $slug, 'value' => $value,
                    'name' => $value, 'is_active' => true, 'sort_order' => $order++,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_reference_options');
    }
};
