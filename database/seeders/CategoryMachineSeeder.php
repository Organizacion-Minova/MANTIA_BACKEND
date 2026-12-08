<?php

namespace Database\Seeders;

use App\Models\MachineCategory;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class CategoryMachineSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        MachineCategory::firstOrCreate(
            ['name' => 'Electrobombas'],
            [
                'description' => 'Máquinas impulsadas por un motor eléctrico que transforman energía para mover fluidos.',
                'status' => 'active'
            ]
        );

        MachineCategory::firstOrCreate(
            ['name' => 'Compresores'],
            [
                'description' => 'Máquinas que toman el aire del ambiente, reducen su volumen y aumentan su presión.',
                'status' => 'active'
            ]
        );

        MachineCategory::firstOrCreate(
            ['name' => 'Ventiladores'],
            [
                'description' => 'Máquinas que impulsan grandes volúmenes de aire a baja presión.',
                'status' => 'active'
            ]
        );

        MachineCategory::firstOrCreate(
            ['name'=>'Malacates'],
            [
                'description'=>'Máquinas utilizadas para levantar o arrastrar cargas pesadas mediante un cable enrollado en un tambor.',
                'status'=>'active'
            ]
        );
    }
}