<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('branches')->count() > 0) {
            return;
        }

        DB::table('branches')->insert([
            [
                'name' => 'Cleveland',
                'code' => 'CSB-CLV',
                'routing_number' => '084301768',
                'swift_code' => '',
                'phone' => '662-843-9461',
                'fax' => '662-846-5824',
                'address' => '110 Commerce Ave., Cleveland, MS 38732',
                'status' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'name' => 'Grenada',
                'code' => 'CSB-GRN',
                'routing_number' => '084301768',
                'swift_code' => '',
                'phone' => '662-227-5521',
                'fax' => '662-227-5524',
                'address' => '229 Sunset Drive, Grenada, MS 38901',
                'status' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function down(): void
    {
        DB::table('branches')->whereIn('code', ['CSB-CLV', 'CSB-GRN'])->delete();
    }
};