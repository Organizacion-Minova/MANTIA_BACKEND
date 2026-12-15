<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            RoleAndAdminSeeder::class,
            UsuariosPruebaSeeder::class,
            CategoryLocationSeeder::class,
            LocationSeeder::class,
            CategoryGroupToolsSeeder::class,
            CategoryMachineSeeder::class,
            CategoryToolsSeeder::class,
            ToolsSeeder::class,
            ToolStockConditionSeeder::class,
            MachinesSeeder::class,
            ToolsMachineSeeder::class,
            EquipmentsSeeder::class,
            GasMeasurementSeeder::class,
            GasMeasurementDetailSeeder::class,
            DailyUseSeeder::class,
            InspectionFormatEquipmentSeeder::class,
            InspectionFormatMachineSeeder::class,
            InspectionEquipmentRecordSeeder::class,
            InspectionMachineRecordSeeder::class,
            MachineRecordSeeder::class,
        ]);
    }
}
